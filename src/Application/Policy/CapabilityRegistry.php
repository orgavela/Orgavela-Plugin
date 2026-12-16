<?php
/**
 * WordPress primitive capabilities and default role bundles.
 *
 * @package UOP
 */

namespace UOP\Application\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Role names are provisioning conveniences, never authorization predicates. */
final class CapabilityRegistry {
	/**
	 * Raised whenever capabilities or role bundles change, so that existing sites receive them.
	 * 2: uop_edit_registrations and uop_record_consents (ADR 315).
	 * 3: the two manager roles may upload files (ADR 322 no. 2).
	 */
	public const VERSION = 3;

	/**
	 * Rights of WordPress itself that a role of the plugin carries, by role.
	 *
	 * Kept apart from roles(): the permission check of the plugin reads the bundles there and knows
	 * nothing of these. "upload_files" lets the managers of an organization and of an event add a
	 * picture to an event without an administrator of the website having to do anything.
	 */
	public const WORDPRESS_RIGHTS = array(
		'org_manager'   => array( 'upload_files' ),
		'event_manager' => array( 'upload_files' ),
	);

	/**
	 * List primitive WordPress capabilities supported by UOP.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			'uop_manage_settings',
			'uop_manage_organization',
			'uop_view_people',
			'uop_edit_people',
			'uop_manage_delegations',
			'uop_manage_events',
			'uop_manage_forms',
			'uop_view_registrations',
			'uop_edit_registrations',
			'uop_review_registrations',
			'uop_manage_capacity',
			'uop_send_communications',
			'uop_export_data',
			'uop_view_sensitive_data',
			'uop_edit_sensitive_data',
			'uop_record_consents',
			'uop_manage_privacy',
			'uop_view_audit',
		);
	}

	/**
	 * Define default capability bundles for provisioning.
	 *
	 * @return array<string, list<string>>
	 */
	public static function roles(): array {
		return array(
			'org_manager'   => array_values( array_diff( self::all(), array( 'uop_manage_settings' ) ) ),
			'event_manager' => array( 'uop_view_people', 'uop_edit_people', 'uop_manage_events', 'uop_manage_forms', 'uop_view_registrations', 'uop_edit_registrations', 'uop_review_registrations', 'uop_manage_capacity', 'uop_send_communications', 'uop_export_data' ),
			'staff'         => array( 'uop_view_people', 'uop_edit_people', 'uop_view_registrations', 'uop_edit_registrations' ),
			'viewer'        => array( 'uop_view_people', 'uop_view_registrations' ),
			'participant'   => array(),
		);
	}

	/**
	 * Install WordPress capability bundles once per site and bring an older set up to date.
	 * Capabilities are only ever added here; nothing a site owner removed by hand comes back
	 * unless the version changes.
	 *
	 * @return bool Whether the set was brought up to date by this call.
	 */
	public static function install(): bool {
		if ( self::VERSION === (int) get_option( 'uop_caps_version', 0 ) ) {
			return false;
		}
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::all() as $capability ) {
				$admin->add_cap( $capability );
			}
		}
		foreach ( self::roles() as $role_key => $capabilities ) {
			$slug = 'uop_' . $role_key;
			add_role( $slug, 'UOP ' . ucwords( str_replace( '_', ' ', $role_key ) ), array( 'read' => true ) );
			$role = get_role( $slug );
			if ( $role ) {
				foreach ( array_merge( $capabilities, self::WORDPRESS_RIGHTS[ $role_key ] ?? array() ) as $capability ) {
					$role->add_cap( $capability );
				}
			}
		}
		update_option( 'uop_caps_version', self::VERSION, false );
		return true;
	}

	/**
	 * Show the name of a UOP role in the language of the reader.
	 *
	 * WordPress stores the name together with the role and translates it when it is shown.
	 *
	 * @param mixed $translation What WordPress would show.
	 * @param mixed $text        Stored name.
	 * @param mixed $context     Translation context.
	 * @return mixed
	 */
	public static function translate_role_name( $translation, $text = '', $context = '' ) {
		if ( 'User role' !== $context ) {
			return $translation;
		}
		return match ( $text ) {
			'UOP Org Manager'   => __( 'UOP Org Manager', 'uop-core' ),
			'UOP Event Manager' => __( 'UOP Event Manager', 'uop-core' ),
			'UOP Staff'         => __( 'UOP Staff', 'uop-core' ),
			'UOP Viewer'        => __( 'UOP Viewer', 'uop-core' ),
			'UOP Participant'   => __( 'UOP Participant', 'uop-core' ),
			default             => $translation,
		};
	}

	/**
	 * Take back everything install() gave: the rights from every role and every account, and the five roles.
	 * The rights of WordPress itself that two of the roles carry go with those roles.
	 *
	 * Part of the full removal of the plugin (ADR 316) and of nothing else. No account is deleted; an account
	 * whose only role was a UOP role stays without a role on the site.
	 */
	public static function remove(): void {
		global $wpdb;
		$rights = self::all();
		$roles  = array_map( static fn ( string $key ): string => 'uop_' . $key, array_keys( self::roles() ) );
		// Accounts first: WordPress takes a role from an account only while the role itself still exists.
		// An account that is done no longer matches the search, so each round starts at the front again;
		// only an account that keeps a foreign entry with the same prefix has to be stepped over.
		$skip = 0;
		do {
			$accounts = get_users(
				array(
					'fields'     => 'ID',
					'number'     => 200,
					'offset'     => $skip,
					'orderby'    => 'ID',
					'order'      => 'ASC',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs once, when the plugin is removed for good.
					'meta_query' => array(
						array(
							'key'     => $wpdb->get_blog_prefix() . 'capabilities',
							'value'   => '"uop_',
							'compare' => 'LIKE',
						),
					),
				)
			);
			foreach ( $accounts as $account_id ) {
				$account = get_userdata( (int) $account_id );
				foreach ( $account ? $roles : array() as $role ) {
					$account->remove_role( $role );
				}
				foreach ( $account ? array_merge( $roles, $rights ) : array() as $name ) {
					if ( isset( $account->caps[ $name ] ) ) {
						$account->remove_cap( $name );
					}
				}
				$left  = $account ? array_filter( array_keys( $account->caps ), static fn ( $name ): bool => str_starts_with( (string) $name, 'uop_' ) ) : array( 'unreadable' );
				$skip += $left ? 1 : 0;
			}
		} while ( $accounts );
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( $rights as $right ) {
				if ( isset( $role->capabilities[ $right ] ) ) {
					$role->remove_cap( $right );
				}
			}
		}
		foreach ( $roles as $role ) {
			remove_role( $role );
		}
		delete_option( 'uop_caps_version' );
	}
}
