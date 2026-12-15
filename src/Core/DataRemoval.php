<?php
/**
 * What deleting the plugin does with its data.
 *
 * @package UOP
 */

namespace UOP\Core;

use UOP\Application\Identity\RoleMirror;
use UOP\Application\Policy\CapabilityRegistry;
use UOP\Infrastructure\Database\Connection;
use UOP\Infrastructure\Database\SchemaManifest;
use UOP\Infrastructure\Database\WpdbConnection;
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\EventPostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deleting the plugin keeps everything it stored, so it can be installed again and go on.
 *
 * Only while a full removal is prepared, the data goes with the plugin (ADR 316): its tables,
 * its settings, its roles and rights and its background jobs. A person with the right to delete
 * plugins prepares the removal on the Plugins page; the preparation ends by itself after
 * WINDOW seconds. User accounts are never deleted.
 */
final class DataRemoval {
	/**
	 * Unix time until which deleting the plugin removes its data.
	 */
	public const OPTION = 'uop_remove_data_until';
	/**
	 * Seconds a prepared removal stays valid.
	 */
	public const WINDOW = 1800;
	/**
	 * Every setting the plugin stores under a fixed name. A test compares this list with the code.
	 */
	public const OPTIONS = array(
		'uop_db_version',
		'uop_data_version',
		'uop_migration_status',
		'uop_environment_verified',
		'uop_post_commit_error',
		'uop_caps_version',
		'uop_default_organization_id',
		'uop_rewrite_version',
		self::OPTION,
	);
	/**
	 * Settings that tell the plugin its tables, roles and rights are complete. A removal deletes them first.
	 */
	public const COMPLETION_MARKS = array( 'uop_db_version', 'uop_data_version', 'uop_migration_status', 'uop_caps_version' );
	/**
	 * Beginnings of the settings whose name ends in a number.
	 */
	public const OPTION_PREFIXES = array( 'uop_migration_progress_' );
	/**
	 * What the queue library stores for itself. It goes only when nothing else uses the library.
	 */
	public const LIBRARY_GROUPS     = array( 'ActionScheduler', 'action-scheduler-migration' );
	public const LIBRARY_TABLES     = array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs' );
	public const LIBRARY_OPTIONS    = array(
		'schema-ActionScheduler_StoreSchema',
		'schema-ActionScheduler_LoggerSchema',
		'action_scheduler_hybrid_store_demarkation',
		'action_scheduler_migration_status',
		'action_scheduler_lock_async-request-runner',
		'as_has_wp_comment_logs',
	);
	public const LIBRARY_TRANSIENTS = array(
		'action_scheduler_last_pastdue_actions_check',
		'action_scheduler_admin_notice',
		'as_is_ensure_recurring_actions_scheduled',
		'as_comment_count',
	);

	/**
	 * Bind the site whose data is concerned.
	 *
	 * @param Connection $db       Database of the site.
	 * @param string     $prefix   Table prefix of the site.
	 * @param string     $options  Options table of the site.
	 * @param string     $manifest Path of the table list shipped with the plugin.
	 * @param Clock      $clock    Time source.
	 */
	public function __construct( private Connection $db, private string $prefix, private string $options, private string $manifest, private Clock $clock ) {}

	/**
	 * Build the removal for the current site.
	 *
	 * @param Clock|null $clock Time source; the system clock by default.
	 * @return self
	 */
	public static function for_site( ?Clock $clock = null ): self {
		global $wpdb;
		return new self( new WpdbConnection( $wpdb ), $wpdb->prefix, $wpdb->options, dirname( __DIR__, 2 ) . '/schema/manifest.json', $clock ?? new SystemClock() );
	}

	/**
	 * Run when WordPress deletes the plugin. In a network every site decides for itself.
	 *
	 * @param bool $library_in_use Whether a copy of the queue library is loaded in this request.
	 */
	public static function on_plugin_deletion( bool $library_in_use ): void {
		if ( ! is_multisite() ) {
			self::for_site()->uninstall( $library_in_use );
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				self::for_site()->uninstall( $library_in_use );
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Tell until when deleting the plugin removes its data.
	 *
	 * A stored time further ahead than WINDOW seconds was not set by the switch and counts as none.
	 *
	 * @return int Unix time; 0 when no removal is prepared or the preparation has run out.
	 */
	public function prepared_until(): int {
		$until = (int) get_option( self::OPTION, 0 );
		$now   = $this->clock->now()->getTimestamp();
		return $until > $now && $until <= $now + self::WINDOW ? $until : 0;
	}

	/**
	 * Prepare the full removal for a limited time.
	 *
	 * @return int Unix time at which the preparation ends.
	 */
	public function prepare(): int {
		$until = $this->clock->now()->getTimestamp() + self::WINDOW;
		update_option( self::OPTION, $until, false );
		return $until;
	}

	/** Take the preparation back. */
	public function take_back(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Do what deleting the plugin means for this site.
	 *
	 * Every step can be repeated. The preparation itself goes last, so that a removal that was
	 * interrupted can be started again. What marks the installation as complete goes first: after
	 * an interruption the next activation then builds what is missing instead of trusting stored
	 * versions without their tables.
	 *
	 * @param bool $library_in_use Whether a copy of the queue library is loaded in this request.
	 * @return bool Whether the data was removed.
	 */
	public function uninstall( bool $library_in_use ): bool {
		if ( 0 === $this->prepared_until() ) {
			// The rule: nothing the plugin stored is touched. Only a preparation that has run out goes.
			delete_option( self::OPTION );
			return false;
		}
		foreach ( self::COMPLETION_MARKS as $name ) {
			delete_option( $name );
		}
		$this->remove_progress();
		$this->remove_jobs( $library_in_use );
		$this->remove_posts();
		foreach ( array_keys( ( new SchemaManifest( $this->manifest ) )->tables() ) as $table ) {
			$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $this->prefix . 'uop_' . $table ) );
		}
		CapabilityRegistry::remove();
		// What the plugin noted with accounts about the moment their roles change next.
		global $wpdb;
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . RoleMirror::DUE, '', true );
		foreach ( self::OPTIONS as $name ) {
			delete_option( $name );
		}
		return true;
	}

	/**
	 * Delete the posts of events for good, in every status, with their revisions and their own fields.
	 *
	 * Without the plugin nothing on the website shows or edits these posts. Pictures uploaded for an event
	 * stay in the media library: they are files of the website and may be used elsewhere. Every post is tried
	 * exactly once; one that something else on the website keeps is passed over.
	 */
	private function remove_posts(): void {
		// When the plugin was switched off in this same request its own rules are still attached. They step aside.
		EventPostType::stand_aside();
		try {
			$last = 0;
			do {
				$rows = $this->db->rows( 'SELECT ID FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT 100', array( $this->prefix . 'posts', EventPostType::TYPE, $last ) );
				foreach ( $rows as $row ) {
					$last = (int) $row['ID'];
					wp_delete_post( $last, true );
				}
			} while ( $rows );
		} finally {
			EventPostType::stand_aside( false );
		}
		// What accounts remember about the screens of events: closed and hidden boxes, their order.
		foreach ( array( 'closedpostboxes_', 'metaboxhidden_', 'meta-box-order_' ) as $beginning ) {
			delete_metadata( 'user', 0, $beginning . EventPostType::TYPE, '', true );
		}
		// The address rules still name the events; WordPress builds its rules anew at the next request.
		delete_option( 'rewrite_rules' );
	}

	/** Delete the checkpoints of migrations, whose names end in the number of the version. */
	private function remove_progress(): void {
		foreach ( self::OPTION_PREFIXES as $beginning ) {
			foreach ( $this->db->rows( 'SELECT option_name FROM %i WHERE option_name LIKE %s', array( $this->options, addcslashes( $beginning, '_%\\' ) . '%' ) ) as $row ) {
				delete_option( (string) $row['option_name'] );
			}
		}
	}

	/**
	 * Delete the plugin's background jobs with their log entries, and the queue library's own
	 * storage when nothing else can be using it.
	 *
	 * @param bool $library_in_use Whether a copy of the queue library is loaded in this request.
	 */
	private function remove_jobs( bool $library_in_use ): void {
		list( $actions, $claims, $groups, $logs ) = array_map( fn ( string $table ): string => $this->prefix . $table, self::LIBRARY_TABLES );
		if ( ! $this->table_exists( $actions ) || ! $this->table_exists( $groups ) ) {
			return;
		}
		foreach ( $this->db->rows( 'SELECT group_id FROM %i WHERE slug = %s', array( $groups, ActionSchedulerQueue::GROUP ) ) as $group ) {
			if ( $this->table_exists( $logs ) ) {
				$this->db->execute( 'DELETE l FROM %i l INNER JOIN %i a ON a.action_id = l.action_id WHERE a.group_id = %d', array( $logs, $actions, (int) $group['group_id'] ) );
			}
			$this->db->execute( 'DELETE FROM %i WHERE group_id = %d', array( $actions, (int) $group['group_id'] ) );
			$this->db->execute( 'DELETE FROM %i WHERE group_id = %d', array( $groups, (int) $group['group_id'] ) );
		}
		// The library remembers the number of a group for ten minutes. A plugin installed again within that time
		// would file its jobs under the number just deleted, where no search by group finds them.
		wp_cache_delete( ActionSchedulerQueue::GROUP, 'action_scheduler_groups' );
		// Jobs of anything else, also of a plugin that is switched off for the moment, keep the library's storage.
		// What the library plans for its own housekeeping does not count.
		$left = $this->db->rows(
			'SELECT COUNT(a.action_id) AS total FROM %i a LEFT JOIN %i g ON g.group_id = a.group_id WHERE g.slug IS NULL OR g.slug NOT IN ( %s, %s )',
			array( $actions, $groups, self::LIBRARY_GROUPS[0], self::LIBRARY_GROUPS[1] )
		);
		if ( $library_in_use || (int) $left[0]['total'] > 0 ) {
			return;
		}
		foreach ( array( $actions, $claims, $groups, $logs ) as $table ) {
			$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $table ) );
		}
		// Without its stored versions the library creates its tables again, should a plugin bring it back.
		foreach ( self::LIBRARY_OPTIONS as $name ) {
			delete_option( $name );
		}
		foreach ( self::LIBRARY_TRANSIENTS as $name ) {
			delete_transient( $name );
			// With an object cache WordPress keeps such values there. Rows from the time before one was switched on stay otherwise.
			delete_option( '_transient_' . $name );
			delete_option( '_transient_timeout_' . $name );
		}
		foreach ( array_merge( self::LIBRARY_GROUPS, array( 'group:default' ) ) as $remembered ) {
			wp_cache_delete( $remembered, 'action_scheduler_groups' );
		}
		wp_unschedule_hook( ActionSchedulerQueue::LIBRARY_TIMER );
	}

	/**
	 * Tell whether a table exists on this site.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private function table_exists( string $table ): bool {
		return array() !== $this->db->rows( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', array( $table ) );
	}
}
