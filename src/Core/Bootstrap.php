<?php
/**
 * WordPress lifecycle adapter and composition root.
 *
 * @package UOP
 */

namespace UOP\Core;

use Closure;
use UOP\Application\Identity\AccountDeletionListener;
use UOP\Application\Policy\CapabilityRegistry;
use UOP\Extension\ModuleRegistry;
use UOP\Infrastructure\Database\Installer;
use UOP\Infrastructure\Database\MigrationState;
use UOP\Infrastructure\Database\SchemaNewerThanCodeException;
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\Queue\DailyMaintenance;
use UOP\Infrastructure\Queue\OutboxDispatcher;
use UOP\Infrastructure\Queue\QueueHealth;
use UOP\Infrastructure\Rest\RestApi;
use UOP\Infrastructure\Rest\RestError;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Runs no domain construction at global scope. */
final class Bootstrap {
	/**
	 * Internal state.
	 *
	 * @var Kernel|null Booted kernel.
	 */
	private static ?Kernel $kernel = null;
	/**
	 * Internal state.
	 *
	 * @var bool Whether the hooks that need no started plugin are registered.
	 */
	private static bool $hooks_registered = false;

	/**
	 * Capture current compatibility failures with live read-only queries.
	 *
	 * Activation, the migration runner and Site Health always use this live check.
	 *
	 * @return list<string>
	 */
	public static function errors(): array {
		global $wpdb, $wp_version;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Live read-only environment checks must not use stale cache.
		$engine         = $wpdb->get_var( "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'" );
		$utf8           = $wpdb->get_var( "SELECT CHARACTER_SET_NAME FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = 'utf8mb4'" );
		$db             = $wpdb->get_var( 'SELECT VERSION()' );
		$comment        = $wpdb->get_var( 'SELECT @@version_comment' );
		$options_engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->options ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return ( new EnvironmentChecker() )->errors(
			PHP_VERSION,
			$wp_version,
			(string) $db,
			in_array( $engine, array( 'YES', 'DEFAULT' ), true ) && 'InnoDB' === $options_engine,
			'utf8mb4' === $utf8 && 'utf8mb4' === $wpdb->charset,
			$wpdb->__get( 'dbh' ) instanceof \mysqli,
			(string) $comment
		);
	}

	/**
	 * Validate before activation. An explicit activation always retries a failed migration at once.
	 *
	 * @param bool $network_wide True when WordPress activates the plugin for a whole multisite network.
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			// Every site of a network would need its own tables, roles and background jobs; that is not supported.
			wp_die( esc_html__( 'UOP Core cannot be activated for a whole network. Activate it on a single site instead.', 'uop-core' ) );
		}
		MigrationState::register_option_reads();
		$errors = self::errors();
		if ( $errors ) {
			wp_die( esc_html( self::message( $errors ) ) );
		}
		try {
			Installer::runner()->run();
		} catch ( SchemaNewerThanCodeException ) {
			wp_die( esc_html( self::newer_message() ) );
		} catch ( \Throwable ) {
			wp_die( esc_html__( 'UOP Core migration failed. Check the environment and migration state in Site Health before retrying.', 'uop-core' ) );
		}
		self::remember_environment();
		self::boot();
		// Plan the recurring check for undelivered events now, whichever way the plugin was activated.
		self::$kernel?->get( OutboxDispatcher::class )->ensure_scheduled();
		self::$kernel?->get( DailyMaintenance::class )->ensure_scheduled();
		try {
			// Accounts deleted while the plugin was inactive must not keep links or grants.
			self::$kernel?->get( AccountDeletionListener::class )->reconcile();
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The daily maintenance run repeats this; activation itself has succeeded.
			// The permission check refuses an account that no longer exists in any case.
		}
	}

	/**
	 * Preserve all data on deactivation; only what the plugin has planned for later is cancelled.
	 *
	 * Undelivered events stay in the database and are queued again after the next activation.
	 */
	public static function deactivate(): void {
		try {
			( new ActionSchedulerQueue() )->clear();
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Deactivation must succeed even when the queue tables are unavailable.
			// Leftover jobs find no receiver and end without effect.
		}
		// The address rules of the website name the events. Without the plugin they lead nowhere and catch addresses
		// that begin the same way: WordPress builds its rules anew at the next request, and the plugin its own when it comes back.
		delete_option( 'uop_rewrite_version' );
		delete_option( 'rewrite_rules' );
		self::$kernel = null;
	}

	/**
	 * Hand out the booted kernel to the plugin's own entry points and tests.
	 *
	 * @internal
	 * @return Kernel|null Null while the plugin is inert.
	 */
	public static function kernel(): ?Kernel {
		return self::$kernel;
	}

	/**
	 * Report the background queue in WordPress Site Health.
	 *
	 * @return array<string, mixed>
	 */
	public static function queue_health(): array {
		$kernel  = self::$kernel;
		$backlog = null;
		$clock   = new SystemClock();
		if ( null !== $kernel ) {
			$dispatcher = $kernel->get( OutboxDispatcher::class );
			$backlog    = $dispatcher->backlog( ... );
			$clock      = $kernel->get( Clock::class );
		}
		return ( new QueueHealth( new ActionSchedulerQueue(), $backlog, $clock, get_option( 'uop_post_commit_error' ), defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' ) ) )->test();
	}

	/**
	 * Boot only on a supported environment with a current schema.
	 *
	 * A visitor request never creates or changes tables. A pending migration runs in
	 * WP-CLI, in a background run, or for an administrator in the administration;
	 * until it has succeeded the plugin stays inert for the request.
	 *
	 * @param string $context One of cli, cron, admin or visitor; detected when empty.
	 */
	public static function boot( string $context = '' ): void {
		MigrationState::register_option_reads();
		if ( null !== self::$kernel ) {
			return;
		}
		self::register_hooks();
		$context = in_array( $context, array( 'cli', 'cron', 'admin', 'visitor' ), true ) ? $context : self::request_context();
		$errors  = self::environment_errors( 'visitor' !== $context );
		if ( $errors ) {
			self::notice( static fn (): string => self::message( $errors ) );
			return;
		}
		try {
			$schema = Installer::schema_state();
			if ( Installer::STATE_NEWER === $schema['state'] ) {
				self::notice( self::newer_message( ... ) );
				return;
			}
			if ( Installer::STATE_PENDING === $schema['state'] ) {
				if ( 'admin' === $context ) {
					// The user is not known yet; decide once WordPress has authenticated the request.
					add_action( 'admin_init', array( self::class, 'migrate_from_admin' ) );
					return;
				}
				if ( 'visitor' === $context || ! Installer::migrate_if_due() ) {
					self::notice( self::incomplete_message( ... ) );
					return;
				}
			}
		} catch ( \Throwable ) {
			self::notice( self::incomplete_message( ... ) );
			return;
		}
		$container = new ServiceContainer();
		$modules   = new ModuleRegistry();
		$modules->add( new FoundationModule() );
		$modules->add( new IdentityModule() );
		$modules->add( new ProfileFormModule() );
		$modules->add( new EventModule() );
		$modules->add( new RestModule() );
		self::$kernel = new Kernel( $container, $modules );
		self::$kernel->boot();
	}

	/** Run a pending migration for an administrator; the plugin starts with the next request. */
	public static function migrate_from_admin(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		if ( Installer::migrate_if_due() ) {
			self::notice( static fn (): string => __( 'UOP Core has brought its database tables up to date. The plugin is available from the next page view on.', 'uop-core' ), 'success' );
			return;
		}
		self::notice( self::incomplete_message( ... ) );
	}

	/**
	 * Tell where this request comes from, without resolving the current user.
	 *
	 * @return string
	 */
	private static function request_context(): string {
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ) {
			return 'cli';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		// admin-ajax.php counts as administration in WordPress, but serves anonymous visitors too.
		return is_admin() && ! wp_doing_ajax() ? 'admin' : 'visitor';
	}

	/**
	 * Check the environment, skipping the live queries while nothing relevant has changed.
	 *
	 * @param bool $may_store Whether a passed check may be remembered; never for a visitor request.
	 * @return list<string>
	 */
	private static function environment_errors( bool $may_store ): array {
		$fingerprint = self::environment_fingerprint();
		if ( '' !== $fingerprint && get_option( 'uop_environment_verified' ) === $fingerprint ) {
			return array();
		}
		$errors = self::errors();
		if ( ! $errors && $may_store ) {
			self::remember_environment();
		}
		return $errors;
	}

	/** Remember a passed live check for the current PHP, WordPress, database and plugin versions. */
	private static function remember_environment(): void {
		$fingerprint = self::environment_fingerprint();
		if ( '' !== $fingerprint && get_option( 'uop_environment_verified' ) !== $fingerprint ) {
			update_option( 'uop_environment_verified', $fingerprint, true );
		}
	}

	/**
	 * Identify everything the environment check depends on, without a database query.
	 *
	 * @return string Empty when the database connection is not the expected driver.
	 */
	private static function environment_fingerprint(): string {
		global $wpdb, $wp_version;
		$handle = $wpdb->__get( 'dbh' );
		if ( ! $handle instanceof \mysqli ) {
			return '';
		}
		return hash( 'sha256', implode( '|', array( PHP_VERSION, (string) $wp_version, $handle->server_info, (string) $wpdb->charset, (string) $wpdb->options, defined( 'UOP_CORE_VERSION' ) ? (string) constant( 'UOP_CORE_VERSION' ) : '' ) ) );
	}

	/**
	 * Register once per request what has to work without a started plugin: the Site Health tests,
	 * the names of the roles in the reader's language, and the switch for a full removal.
	 */
	private static function register_hooks(): void {
		if ( self::$hooks_registered ) {
			return;
		}
		self::$hooks_registered = true;
		add_filter(
			'site_status_tests',
			static function ( array $tests ): array {
				$tests['direct']['uop_schema'] = array(
					'label' => 'UOP Core',
					'test'  => array( Installer::class, 'health' ),
				);
				$tests['direct']['uop_queue']  = array(
					'label' => 'UOP Core',
					'test'  => array( self::class, 'queue_health' ),
				);
				return $tests;
			}
		);
		// While the plugin rests, its addresses say so. Without this WordPress would answer that there is no such address.
		add_filter( 'rest_pre_dispatch', array( self::class, 'rest_while_inert' ), 10, 3 );
		// WordPress translates role names in its own text domain; the names of the UOP roles come from this plugin.
		add_filter( 'gettext_with_context_default', array( CapabilityRegistry::class, 'translate_role_name' ), 10, 3 );
		if ( is_admin() && defined( 'UOP_CORE_FILE' ) ) {
			RemovalSwitch::register( plugin_basename( (string) constant( 'UOP_CORE_FILE' ) ) );
		}
	}

	/**
	 * Answer a REST request for an address of the plugin while the plugin is not started: 503, for everybody.
	 *
	 * The plugin rests on an environment it does not support and while its tables are older or newer than
	 * its code. Nothing is read or decided then; a program that asks learns that asking later may help.
	 *
	 * @param mixed $result  Answer somebody gave already, or null.
	 * @param mixed $server  Server of WordPress; not used.
	 * @param mixed $request Request.
	 * @return mixed The answer so far, or the error.
	 */
	public static function rest_while_inert( $result, $server = null, $request = null ) {
		if ( null !== self::$kernel || null !== $result || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		$route = $request->get_route();
		$root  = '/' . RestApi::ROOT;
		return 0 === strcasecmp( $route, $root ) || 0 === stripos( $route, $root . '/' ) ? RestError::of( 'unavailable' ) : $result;
	}

	/**
	 * Show a diagnostic to administrators only.
	 *
	 * The text is built when it is shown. At the start of a request WordPress does not know the
	 * language of the reader yet, and a translation asked for that early is reported as a fault.
	 *
	 * @param Closure $message Builds the plain text.
	 * @param string  $type    Notice type: error or success.
	 * @phpstan-param Closure(): string $message
	 */
	private static function notice( Closure $message, string $type = 'error' ): void {
		add_action(
			'admin_notices',
			static function () use ( $message, $type ): void {
				if ( current_user_can( 'activate_plugins' ) ) {
					echo '<div class="notice notice-' . esc_attr( 'success' === $type ? 'success' : 'error' ) . '"><p>' . esc_html( $message() ) . '</p></div>';
				}
			}
		);
	}

	/**
	 * Render an administrative diagnostic.
	 *
	 * @param array $errors Codes only.
	 * @phpstan-param list<string> $errors
	 * @return string
	 */
	private static function message( array $errors ): string {
		return __( 'UOP Core requires WordPress 6.9+, PHP 8.3+, MySQL 8.0+ or MariaDB 10.11+ through the standard database driver, InnoDB and utf8mb4. Failed checks: ', 'uop-core' ) . implode( ', ', $errors );
	}

	/**
	 * Explain a pending or failed migration.
	 *
	 * @return string
	 */
	private static function incomplete_message(): string {
		return __( 'UOP Core migration is incomplete. Check Site Health and retry after resolving the failure.', 'uop-core' );
	}

	/**
	 * Explain that the database was written by a newer plugin version.
	 *
	 * @return string
	 */
	private static function newer_message(): string {
		return __( 'UOP Core is not running: the database was written by a newer version of UOP Core than the one installed. Install the newer version of the plugin. Nothing was changed.', 'uop-core' );
	}
}
