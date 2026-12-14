<?php
/**
 * Persistence composition root.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use UOP\Core\Bootstrap;
use UOP\Core\Clock;
use UOP\Core\SystemClock;
use UOP\Core\TransactionManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Only infrastructure is wired here; no business repositories or features. */
final class Installer {
	public const STATE_CURRENT = 'current';
	public const STATE_PENDING = 'pending';
	public const STATE_NEWER   = 'newer';

	/**
	 * Ordered migration classes. The position in this list is the schema version,
	 * so the latest version is never written down a second time.
	 *
	 * @var list<class-string<Migration>>
	 */
	private const MIGRATIONS = array( InitialMigration::class );

	/**
	 * Get the schema version this code installs.
	 *
	 * @return int
	 */
	public static function latest_version(): int {
		return count( self::MIGRATIONS );
	}

	/**
	 * Construct the site-specific runner.
	 *
	 * @param Clock|null $clock Time source; the system clock by default.
	 * @return MigrationRunner
	 */
	public static function runner( ?Clock $clock = null ): MigrationRunner {
		global $wpdb;
		$clock      ??= new SystemClock();
		$db           = new WpdbConnection( $wpdb );
		$state        = new MigrationState( $db, $wpdb->options );
		$transactions = new TransactionManager(
			$db,
			static function ( int $microseconds ): void {
				usleep( $microseconds ); },
			static function ( \Throwable $error ): void {
				// Only stable diagnostic metadata; no exception message, SQL or values.
				update_option(
					'uop_post_commit_error',
					array(
						'type' => get_class( $error ),
						'code' => $error->getCode(),
					),
					false
				);
			}
		);
		$manifest     = self::manifest();
		$prefix       = $wpdb->prefix . 'uop_';
		$inspector    = new SchemaInspector( $db, $manifest, $prefix, $wpdb->collate );
		$migrations   = array();
		foreach ( self::MIGRATIONS as $class ) {
			$migrations[] = match ( $class ) {
				InitialMigration::class => new InitialMigration( $db, $state, $manifest, $inspector, $clock, $prefix, $wpdb->get_charset_collate() ),
			};
		}
		return new MigrationRunner( $db, $state, new MigrationRegistry( $migrations ), $transactions, Bootstrap::errors( ... ), self::lock_name(), $clock );
	}

	/**
	 * Get a lock unique to this database and site.
	 *
	 * @return string
	 */
	public static function lock_name(): string {
		global $wpdb;
		$database = ( new WpdbConnection( $wpdb ) )->rows( 'SELECT DATABASE() AS name' );
		return 'uop_migrate_' . substr( hash( 'sha256', (string) $database[0]['name'] . ':' . $wpdb->prefix ), 0, 48 );
	}

	/**
	 * Compare the stored versions with this code, using one statement and changing nothing.
	 *
	 * @return array{state: string, installed: int, latest: int, status: array<string, mixed>}
	 */
	public static function schema_state(): array {
		global $wpdb;
		$values = ( new MigrationState( new WpdbConnection( $wpdb ), $wpdb->options ) )->read_many( array( 'uop_db_version', 'uop_data_version', 'uop_migration_status' ) );
		$schema = (int) ( $values['uop_db_version'] ?? 0 );
		$data   = (int) ( $values['uop_data_version'] ?? 0 );
		$latest = self::latest_version();
		$state  = self::STATE_PENDING;
		if ( $schema > $latest || $data > $latest ) {
			$state = self::STATE_NEWER;
		} elseif ( $schema === $latest && $data === $latest ) {
			$state = self::STATE_CURRENT;
		}
		return array(
			'state'     => $state,
			'installed' => $schema,
			'latest'    => $latest,
			'status'    => is_array( $values['uop_migration_status'] ?? null ) ? $values['uop_migration_status'] : array(),
		);
	}

	/**
	 * Tell when the next automatic attempt is allowed after a failed or unfinished one.
	 *
	 * The delay doubles from 30 seconds to at most one hour.
	 *
	 * @param array $status Stored migration status.
	 * @phpstan-param array<string, mixed> $status
	 * @return int Unix time, or 0 when no waiting period applies.
	 */
	public static function retry_at( array $status ): int {
		$attempts = (int) ( $status['attempts'] ?? 0 );
		$stamp    = (string) ( $status['failed_at'] ?? $status['started_at'] ?? '' );
		if ( $attempts < 1 || ! in_array( $status['status'] ?? '', array( 'failed', 'running' ), true ) ) {
			return 0;
		}
		$time = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $stamp, new DateTimeZone( 'UTC' ) );
		return $time ? $time->getTimestamp() + min( 3600, 30 * 2 ** min( $attempts - 1, 7 ) ) : 0;
	}

	/**
	 * Apply pending migrations, unless an earlier attempt is still in its waiting period.
	 *
	 * Callers decide whether the request may migrate at all; a visitor request never does.
	 *
	 * @param bool       $ignore_wait Whether an explicit operator action overrides the waiting period.
	 * @param Clock|null $clock Time source; the system clock by default.
	 * @return bool Whether the schema is current afterwards.
	 */
	public static function migrate_if_due( bool $ignore_wait = false, ?Clock $clock = null ): bool {
		$clock ??= new SystemClock();
		try {
			$schema = self::schema_state();
			if ( self::STATE_CURRENT === $schema['state'] ) {
				return true;
			}
			if ( self::STATE_NEWER === $schema['state'] || ( ! $ignore_wait && self::retry_at( $schema['status'] ) > $clock->now()->getTimestamp() ) ) {
				return false;
			}
			self::runner( $clock )->run();
		} catch ( Throwable ) {
			// The runner has recorded what failed; the caller only needs to know the plugin must stay inert.
			return false;
		}
		return true;
	}

	/**
	 * Report stored migration state in WordPress Site Health.
	 *
	 * @return array<string, mixed>
	 */
	public static function health(): array {
		MigrationState::register_option_reads();
		$state  = array();
		$good   = false;
		$tables = 0;
		$latest = self::latest_version();
		$found  = 0;
		try {
			$manifest = self::manifest();
			$tables   = count( $manifest->tables() );
			$schema   = self::schema_state();
			$state    = $schema['status'];
			$found    = $schema['installed'];
			$good     = self::STATE_CURRENT === $schema['state'] && 'complete' === ( $state['status'] ?? '' );
			if ( Bootstrap::errors() ) {
				$good  = false;
				$state = array( 'status' => 'unsupported_environment' );
			} elseif ( self::STATE_NEWER === $schema['state'] ) {
				$good  = false;
				$state = array( 'status' => 'database_newer_than_plugin' );
			} else {
				global $wpdb;
				$inspector = new SchemaInspector( new WpdbConnection( $wpdb ), $manifest, $wpdb->prefix . 'uop_', $wpdb->collate );
				$inspector->verify_all();
			}
		} catch ( Throwable $error ) {
			$good = false;
			// A recorded failed migration already names step, cause and attempts; keep it.
			if ( 'failed' !== ( $state['status'] ?? '' ) ) {
				$state = array(
					'status'     => 'verification_failed',
					'reason'     => $error instanceof SchemaDriftException ? $error->reason() : 'exception',
					'table'      => $error instanceof SchemaDriftException ? $error->table() : '',
					'error_type' => get_class( $error ),
					'error_code' => $error->getCode(),
				);
			}
		}
		$retry      = self::retry_at( $state );
		$diagnostic = sprintf(
			/* translators: 1: migration status, 2: migration step, 3: table key, 4: reason code, 5: safe exception class, 6: numeric error code, 7: number of attempts, 8: UTC time of the last failure, 9: UTC time of the next automatic attempt. */
			__( 'Migration state: %1$s. Step: %2$s. Table: %3$s. Reason: %4$s. Error type: %5$s. Error code: %6$d. Attempts: %7$d. Last failure (UTC): %8$s. Next automatic attempt (UTC): %9$s.', 'uop-core' ),
			(string) ( $state['status'] ?? 'not_started' ),
			(string) ( $state['step'] ?? 'none' ),
			'' !== (string) ( $state['table'] ?? '' ) ? (string) $state['table'] : 'none',
			(string) ( $state['reason'] ?? 'none' ),
			(string) ( $state['error_type'] ?? 'none' ),
			(int) ( $state['error_code'] ?? 0 ),
			(int) ( $state['attempts'] ?? 0 ),
			(string) ( $state['failed_at'] ?? 'none' ),
			$retry > 0 ? ( new DateTimeImmutable( '@' . $retry ) )->format( 'Y-m-d H:i:s' ) : 'none'
		);
		$summary = sprintf(
			/* translators: 1: required schema version, 2: number of tables, 3: installed schema version. */
			__( 'UOP Core requires schema and data version %1$d with all %2$d tables. Installed schema version: %3$d. A failed migration is retried automatically with a growing delay, and only in the administration, by WP-CLI or in a background run. To retry at once after resolving the cause, deactivate and activate the plugin.', 'uop-core' ),
			$latest,
			$tables,
			$found
		);
		return array(
			'label'       => $good ? __( 'UOP Core schema is current', 'uop-core' ) : __( 'UOP Core migration requires attention', 'uop-core' ),
			'status'      => $good ? 'good' : 'critical',
			'badge'       => array(
				'label' => 'UOP Core',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $summary ) . '</p><p>' . esc_html( $diagnostic ) . '</p>',
			'actions'     => '',
			'test'        => 'uop_schema',
		);
	}

	/**
	 * Load the reviewed schema artifact shipped with the plugin.
	 *
	 * @return SchemaManifest
	 */
	private static function manifest(): SchemaManifest {
		return new SchemaManifest( dirname( __DIR__, 3 ) . '/schema/manifest.json' );
	}
}
