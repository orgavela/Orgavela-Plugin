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
		add_action( 'set_user_role', array( $this, 'restore' ), 10, 1 );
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
	 * Give an account back the roles its responsibilities call for after WordPress replaced its roles.
	 *
	 * @param mixed $user_id Account.
	 */
	public function restore( $user_id ): void {
		if ( is_numeric( $user_id ) ) {
			$this->sync( (int) $user_id, SqlTime::now( $this->clock ) );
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
		if ( $this->busy || $user_id < 1 ) {
			return;
		}
		$this->busy = true;
		try {
			// The account that is asking is changed in place: its rights were read when the request began.
			$user = get_current_user_id() === $user_id ? wp_get_current_user() : get_userdata( $user_id );
			if ( ! $user instanceof \WP_User || ! $user->exists() ) {
				return;
			}
			$state = $this->roles->of( $user_id, $utc_now );
			foreach ( AssignmentRepository::ROLES as $key ) {
				$role = 'uop_' . $key;
				$has  = in_array( $role, $user->roles, true );
				if ( in_array( $key, $state['in_force'], true ) ) {
					if ( ! $has && get_role( $role ) ) {
						$user->add_role( $role );
					}
				} elseif ( $has && in_array( $key, $state['known'], true ) ) {
					$user->remove_role( $role );
				}
			}
			$noted = get_user_option( self::DUE, $user_id );
			if ( null === $state['next'] ) {
				if ( false !== $noted ) {
					delete_user_option( $user_id, self::DUE );
				}
			} elseif ( $noted !== $state['next'] ) {
				update_user_option( $user_id, self::DUE, $state['next'] );
			}
		} catch ( RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- See the comment of this method: the roles stay as they are.
			// Nothing to add.
		} finally {
			$this->busy = false;
		}
	}
}
