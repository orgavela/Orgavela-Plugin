<?php
/**
 * Keeps the roles of WordPress in step with the responsibilities of an account.
 *
 * @package UOP
 */

namespace UOP\Application\Identity;

use RuntimeException;
use UOP\Core\Clock;
use UOP\Core\SqlTime;
use UOP\Infrastructure\Database\AccountRoles;
use UOP\Infrastructure\Database\AssignmentRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A responsibility works only together with the rights of WordPress its role carries (ADR 315 no. 3).
 * Since the decision of 15 December 2026 the plugin gives and takes the role itself (ADR 322 no. 3):
 *
 * - While a responsibility of an account holds, the account has the role of the same name in WordPress,
 *   in addition to the roles it has.
 * - When the last responsibility for a role is withdrawn or has run out, the role goes. A role is only
 *   ever taken from an account that was given a responsibility for it at some time; a role an
 *   administrator gave by hand without a responsibility is none of this class's business.
 * - A responsibility that ends by its last day is noticed when the account comes back: the moment is
 *   noted with the account, and the first thing a request of that account does after it is this check.
 *   Nothing here waits for a background run.
 *
 * The roles decide nothing by themselves. Whether an account may do something is still decided by the
 * permission check, which reads the responsibilities and not the roles.
 */
final class RoleMirror {
	/**
	 * Stored with an account: the next moment (UTC) at which one of its responsibilities begins or ends.
	 */
	public const DUE = 'uop_roles_due';

	/**
	 * Set while the roles of an account are being changed, so that a change made here starts no second one.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Accounts with a responsibility for an event that is being deleted, by the post of the event.
	 *
	 * @var array<int, list<int>>
	 */
	private array $leaving = array();

	/**
	 * Roles an account held before every role was taken from it in this request, by account. WordPress and
	 * other code give an account a new set of roles in two steps: no role first, then each role by itself.
	 *
	 * @var array<int, list<string>>
	 */
	private array $before = array();

	/**
	 * Bind what the roles are read from.
	 *
	 * @param AccountRoles $roles Roles the responsibilities of an account call for.
	 * @param Clock        $clock Time.
	 */
	public function __construct( private AccountRoles $roles, private Clock $clock ) {}

	/** Attach to WordPress. */
	public function register_hooks(): void {
		// Whenever WordPress learns who is asking, and once more for an account that was known before this ran.
		add_action( 'set_current_user', array( $this, 'watch' ), 1, 0 );
		add_action( 'init', array( $this, 'watch' ), 1, 0 );
		// "Change role" on the user screens of WordPress replaces every role of an account with one.
		add_action( 'set_user_role', array( $this, 'restore' ), 10, 3 );
		// Code that gives or takes one role writes every role its object knows, and so can write over a role given here.
		add_action( 'add_user_role', array( $this, 'restore' ), 10, 2 );
		add_action( 'remove_user_role', array( $this, 'restore' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'remember' ), 5, 1 );
		add_action( 'after_delete_post', array( $this, 'follow' ), 10, 1 );
	}

	/**
	 * Bring the roles of the account that is asking up to date when one of its responsibilities has begun
	 * or ended since they were last looked at. Without such a moment nothing is read.
	 */
	public function watch(): void {
		if ( $this->busy ) {
			return;
		}
		$user_id = get_current_user_id();
		$due     = $user_id > 0 ? get_user_option( self::DUE, $user_id ) : false;
		if ( ! is_string( $due ) || '' === $due ) {
			return;
		}
		$now = SqlTime::now( $this->clock );
		if ( $due <= $now ) {
			$this->sync( $user_id, $now );
		}
	}

	/**
	 * Give an account back the roles its responsibilities call for after its roles were changed in WordPress.
	 *
	 * A role of the plugin that is taken away by itself stays away until the roles of the account are next
	 * brought up to date: who does that means it.
	 *
	 * When a role of the plugin is set or given that the account holds no responsibility for, and the account
	 * once held one, that role goes again at once. The step would leave the account without any role, and so
	 * without the right to sign in to the administration. It gets back the roles it held before the step and
	 * nothing else: never a role it did not have (second review of 0.3-G, T-08; its re-check, U-01 and U-03).
	 * An account that had no role before has none afterwards.
	 *
	 * @param mixed $user_id Account.
	 * @param mixed $role    Role that was set as the only one, given or taken away, depending on the hook.
	 * @param mixed $old     Roles the account held before, when a role was set as the only one.
	 */
	public function restore( $user_id, $role = '', $old = array() ): void {
		if ( ! is_numeric( $user_id ) ) {
			return;
		}
		$user_id = (int) $user_id;
		$role    = is_string( $role ) ? $role : '';
		$hook    = current_action();
		if ( 'remove_user_role' === $hook && str_starts_with( $role, 'uop_' ) ) {
			return;
		}
		$held = array();
		if ( 'set_user_role' === $hook ) {
			$held = array_values( array_filter( is_array( $old ) ? $old : array(), 'is_string' ) );
			if ( '' === $role ) {
				// Every role was taken. Whoever gives a role of the plugin next in this request chose it instead of these.
				$this->before[ $user_id ] = $held;
			}
		} elseif ( 'add_user_role' === $hook ) {
			$held = $this->before[ $user_id ] ?? array();
		}
		$given = 'remove_user_role' === $hook ? '' : $role;
		$this->bring( $user_id, SqlTime::now( $this->clock ), $given, $held );
		if ( '' !== $given ) {
			unset( $this->before[ $user_id ] );
		}
	}

	/**
	 * Bring the roles of every account that holds or held a responsibility up to date.
	 *
	 * Run once when a website moves to a newer set of rights: responsibilities given before the plugin kept the
	 * roles itself have no moment noted with their account, and nothing else would look at them (second review
	 * of 0.3-G, T-02). When the responsibilities cannot be read, nothing happens.
	 */
	public function catch_up(): void {
		try {
			$accounts = $this->roles->accounts();
		} catch ( RuntimeException ) {
			return;
		}
		$now = SqlTime::now( $this->clock );
		foreach ( $accounts as $account ) {
			$this->sync( $account, $now );
		}
	}

	/**
	 * Note who holds a responsibility for a post that is about to be deleted for good.
	 *
	 * @param mixed $post_id Post.
	 */
	public function remember( $post_id ): void {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		if ( ! $post instanceof \WP_Post || 'revision' === $post->post_type ) {
			return;
		}
		try {
			$accounts = $this->roles->accounts_for_event( $post->ID );
		} catch ( RuntimeException ) {
			return;
		}
		if ( $accounts ) {
			$this->leaving[ $post->ID ] = $accounts;
		}
	}

	/**
	 * Bring the roles of those accounts up to date once the post is gone: what was given for an event ends with it.
	 *
	 * @param mixed $post_id Post.
	 */
	public function follow( $post_id ): void {
		$post_id  = is_numeric( $post_id ) ? (int) $post_id : 0;
		$accounts = $this->leaving[ $post_id ] ?? array();
		unset( $this->leaving[ $post_id ] );
		foreach ( $accounts as $account ) {
			$this->sync( $account, SqlTime::now( $this->clock ) );
		}
	}

	/**
	 * Bring the roles of one account in WordPress in step with its responsibilities.
	 *
	 * Never refuses and never fails: what was decided before this runs stays decided. When the responsibilities
	 * cannot be read, the roles stay as they are; the page of the person says when a role is missing.
	 *
	 * @param int    $user_id Account.
	 * @param string $utc_now Current time in UTC.
	 */
	public function sync( int $user_id, string $utc_now ): void {
		$this->bring( $user_id, $utc_now, '', array() );
	}

	/**
	 * Do what sync() says.
	 *
	 * The roles are compared and written as they are stored, on an object read for this purpose: the object of
	 * the account that is asking may be older than what another object of the same account has just written
	 * (second review of 0.3-G, T-03). That object is read again afterwards, because the rights of the request
	 * are answered from it.
	 *
	 * @param int    $user_id Account.
	 * @param string $utc_now Current time in UTC.
	 * @param string $given   Role WordPress has just set as the only role of the account or given to it, or nothing.
	 * @param array  $held    Roles the account held before that step.
	 * @phpstan-param list<string> $held
	 */
	private function bring( int $user_id, string $utc_now, string $given, array $held ): void {
		if ( $this->busy || $user_id < 1 ) {
			return;
		}
		$this->busy = true;
		try {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User || ! $user->exists() ) {
				return;
			}
			$state   = $this->roles->of( $user_id, $utc_now );
			$changed = false;
			foreach ( AssignmentRepository::ROLES as $key ) {
				$role = 'uop_' . $key;
				$has  = in_array( $role, $user->roles, true );
				if ( in_array( $key, $state['in_force'], true ) ) {
					if ( ! $has && get_role( $role ) ) {
						$user->add_role( $role );
						$changed = true;
					}
				} elseif ( $has && in_array( $key, $state['known'], true ) ) {
					$user->remove_role( $role );
					$changed = true;
				}
			}
			if ( '' !== $given && ! $user->roles ) {
				// The role that was just set or given went again and left nothing. What the account had comes back.
				foreach ( $held as $role ) {
					if ( ! str_starts_with( $role, 'uop_' ) && get_role( $role ) ) {
						$user->add_role( $role );
						$changed = true;
					}
				}
			}
			if ( $changed && get_current_user_id() === $user_id ) {
				wp_get_current_user()->for_site();
			}
			$noted = get_user_option( self::DUE, $user_id );
			if ( null === $state['next'] ) {
				if ( false !== $noted ) {
					delete_user_option( $user_id, self::DUE );
				}
			} elseif ( $noted !== $state['next'] ) {
				update_user_option( $user_id, self::DUE, $state['next'] );
			}
		} catch ( RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- See the comment of sync(): the roles stay as they are.
			// Nothing to add.
		} finally {
			$this->busy = false;
		}
	}
}
