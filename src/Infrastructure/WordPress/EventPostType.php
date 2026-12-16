<?php
/**
 * The WordPress post type of events and who may do what with its posts.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

use Closure;
use UOP\Application\Event\EventPosts;
use UOP\Application\Event\EventService;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\SqlTime;
use UOP\Domain\Events\EventZone;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\EventDirectory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The post of an event holds what visitors read: title, text, picture. WordPress shows it and decides
 * with its status whether it is public. Everything else about the event is stored by the plugin.
 *
 * The rights for these posts are the plugin's own (roadmap 0.3-B, findings F3-01 and Z4-01):
 *
 * - WordPress asks about a post through names of its own ("edit_others_uop_events"). No role holds these
 *   names. Every such question is answered here: with the WordPress right "uop_manage_events" and, when
 *   the question is about one post, with the permission check of the plugin for exactly this event.
 * - So an editor or author of the website without that right does nothing with events, and a manager of
 *   the organization who is no administrator of the website works with them.
 * - An event somebody registered for is neither moved to the trash nor deleted.
 * - An event that is not published appears in no list and no search of WordPress for an account that may
 *   not manage it, and its post is read by nobody else, whoever is named as its author.
 */
final class EventPostType implements EventPosts {
	/**
	 * Name of the post type.
	 */
	public const TYPE = 'uop_event';

	/**
	 * Stored as "uop_rewrite_version" once the address rules of the website know the post type;
	 * raised whenever the address of events changes, and whenever a note of an earlier release
	 * has to be looked at again (2: a note written before the start of WordPress had ended).
	 */
	private const REWRITE_VERSION = '2';

	/**
	 * Questions WordPress asks about one post.
	 */
	private const ABOUT_ONE = array( 'edit_post', 'delete_post', 'read_post', 'publish_post', 'edit_uop_event', 'delete_uop_event', 'read_uop_event' );

	/**
	 * Set while the full removal of the plugin deletes the posts: nothing is kept back and nothing is logged then.
	 *
	 * @var bool
	 */
	private static bool $aside = false;

	/**
	 * Builds the event service when it is first needed; the service needs this class in turn.
	 *
	 * @var Closure(): EventService
	 */
	private Closure $service;

	/**
	 * Bind what the answers are built from.
	 *
	 * @param EventDirectory $directory Organization of an event.
	 * @param PolicyService  $policy    Permission check.
	 * @param callable       $service   Returns the event service; called when it is first needed.
	 * @param Clock          $clock     Time.
	 */
	public function __construct( private EventDirectory $directory, private PolicyService $policy, callable $service, private Clock $clock ) {
		$this->service = Closure::fromCallable( $service );
	}

	/** Attach everything to WordPress. */
	public function register_hooks(): void {
		if ( did_action( 'init' ) ) {
			$this->register_type();
		} else {
			add_action( 'init', array( $this, 'register_type' ) );
		}
		add_filter( 'map_meta_cap', array( $this, 'decide' ), 10, 4 );
		add_filter( 'pre_trash_post', array( $this, 'keep' ), 10, 2 );
		add_filter( 'pre_delete_post', array( $this, 'keep' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( $this, 'hold' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'forget' ), 10, 1 );
		add_action( 'save_post_' . self::TYPE, array( $this, 'set_up' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'watch' ), 10, 1 );
		add_filter( 'wp_count_posts', array( $this, 'count' ), 10, 2 );
		add_filter( 'views_edit-' . self::TYPE, array( $this, 'views' ), 10, 1 );
		add_filter( 'posts_where', array( $this, 'limit' ), 10, 2 );
		add_filter( 'get_previous_post_where', array( $this, 'limit_neighbour' ), 10, 1 );
		add_filter( 'get_next_post_where', array( $this, 'limit_neighbour' ), 10, 1 );
	}

	/**
	 * Step aside for the full removal of the plugin: while it deletes the posts, none is kept back and no
	 * deletion is written to the log, whose table is about to go.
	 *
	 * @param bool $aside Whether to step aside; false ends it.
	 */
	public static function stand_aside( bool $aside = true ): void {
		self::$aside = $aside;
	}

	/** Make the post type known. Operational settings are never stored as post meta. */
	public function register_type(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'          => array(
					'name'               => __( 'Events', 'uop-core' ),
					'singular_name'      => __( 'Event', 'uop-core' ),
					'add_new_item'       => __( 'Add event', 'uop-core' ),
					'edit_item'          => __( 'Edit event', 'uop-core' ),
					'new_item'           => __( 'New event', 'uop-core' ),
					'view_item'          => __( 'View event', 'uop-core' ),
					'search_items'       => __( 'Search events', 'uop-core' ),
					'not_found'          => __( 'No events found.', 'uop-core' ),
					'not_found_in_trash' => __( 'No events found in the trash.', 'uop-core' ),
					// Shown as the entry of the list below the menu of the plugin.
					'all_items'          => __( 'Events', 'uop-core' ),
				),
				'public'          => true,
				'show_in_rest'    => true,
				'has_archive'     => false,
				// The list stands below the one menu of the plugin (ADR 322 no. 1).
				'show_in_menu'    => AdminMenu::PAGE,
				'supports'        => array( 'title', 'editor', 'thumbnail', 'excerpt', 'revisions' ),
				'rewrite'         => array(
					'slug'       => 'event',
					'with_front' => false,
				),
				// Names of their own: nothing a role holds for posts or pages reaches an event.
				'capability_type' => array( 'uop_event', 'uop_events' ),
				'capabilities'    => array( 'create_posts' => 'create_uop_events' ),
				'map_meta_cap'    => true,
			)
		);
		$this->make_addresses_known();
	}

	/**
	 * Renew the address rules of the website when they do not know the post type.
	 *
	 * Without this the address of an event leads nowhere until somebody saves the permalink settings. The note
	 * "uop_rewrite_version" is deleted when the plugin is switched off, so switching it on renews the rules. In
	 * the administration the stored rules themselves are looked at as well: something else may have renewed them
	 * at a moment at which the post type was not registered. If the rules lack the type even after a renewal,
	 * that is noted and not tried again on every request.
	 *
	 * WordPress puts a renewal off to the end of its start ("wp_loaded") when it is asked for earlier, and the
	 * post type is set up earlier, at "init". The note is therefore written only once the renewal has happened:
	 * looking at once would see the rules from before and note "unknown" on every website.
	 */
	private function make_addresses_known(): void {
		$note = get_option( 'uop_rewrite_version' );
		if ( self::REWRITE_VERSION . ':unknown' === $note || ( self::REWRITE_VERSION === $note && ( ! is_admin() || self::addresses_known() ) ) ) {
			return;
		}
		flush_rewrite_rules( false );
		if ( did_action( 'wp_loaded' ) ) {
			self::note_addresses();
		} elseif ( ! has_action( 'wp_loaded', array( self::class, 'note_addresses' ) ) ) {
			add_action( 'wp_loaded', array( self::class, 'note_addresses' ), PHP_INT_MAX );
		}
	}

	/**
	 * Note whether the address rules of the website know the post type now.
	 */
	public static function note_addresses(): void {
		update_option( 'uop_rewrite_version', self::addresses_known() ? self::REWRITE_VERSION : self::REWRITE_VERSION . ':unknown', true );
	}

	/**
	 * Tell whether the stored address rules lead to events. A website without address rules needs none.
	 *
	 * @return bool
	 */
	private static function addresses_known(): bool {
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || ! $rules ) {
			return true;
		}
		foreach ( $rules as $target ) {
			if ( is_string( $target ) && str_contains( $target, self::TYPE . '=' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tell whether the post exists and is an event that is not on its way to deletion.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public function is_event( int $post_id ): bool {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		return $post instanceof \WP_Post && self::TYPE === $post->post_type && 'trash' !== $post->post_status;
	}

	/**
	 * Answer a question of WordPress about the rights for events.
	 *
	 * A question about one post is recognized by the post, not by the names WordPress has translated it to:
	 * for the author of a post WordPress asks for nothing but "read", and the author of an event is whoever
	 * created it once or was handed the content of a deleted account. Reading a published event stays what
	 * WordPress made of it. A question about no post in particular is recognized by the names of the post type.
	 * Everything else passes unchanged.
	 *
	 * @param mixed $caps    Rights WordPress requires so far.
	 * @param mixed $cap     The question as asked.
	 * @param mixed $user_id Account.
	 * @param mixed $args    What the question is about; for a post its number or the post itself comes first.
	 * @return mixed Rights to require.
	 */
	public function decide( $caps, $cap = '', $user_id = 0, $args = array() ) {
		if ( ! is_array( $caps ) ) {
			return $caps;
		}
		$about_one = in_array( $cap, self::ABOUT_ONE, true );
		$post      = null;
		if ( $about_one && is_array( $args ) && isset( $args[0] ) && ( is_numeric( $args[0] ) || $args[0] instanceof \WP_Post ) ) {
			$post = get_post( $args[0] instanceof \WP_Post ? $args[0] : (int) $args[0] );
			if ( $post instanceof \WP_Post && 'revision' === $post->post_type ) {
				$post = get_post( $post->post_parent );
			}
		}
		$actor = new Actor( (int) $user_id );
		if ( $post instanceof \WP_Post && self::TYPE === $post->post_type ) {
			if ( in_array( $cap, array( 'read_post', 'read_uop_event' ), true ) && self::is_public( $post->post_status ) ) {
				return $caps;
			}
			$deleting = in_array( $cap, array( 'delete_post', 'delete_uop_event' ), true );
			return $this->may( $actor, $post->ID, $deleting ) ? array( 'uop_manage_events' ) : array( 'do_not_allow' );
		}
		$own = false;
		foreach ( $caps as $required ) {
			$own = $own || ( is_string( $required ) && str_ends_with( $required, '_uop_events' ) );
		}
		if ( ! $own ) {
			return $caps;
		}
		if ( $about_one ) {
			// About one post, and the post is no event after all: WordPress was misled or the post is gone.
			return array( 'do_not_allow' );
		}
		if ( 'create_uop_events' === $cap ) {
			$scope = $this->home();
			return $scope && $this->manages( $actor, new PolicyObject( $scope->id, 'organization', $scope->id ) ) ? array( 'uop_manage_events' ) : array( 'do_not_allow' );
		}
		// A general question, such as whether the menu is shown. Each event is decided when it is asked about,
		// and a list shows only the events limit() lets through.
		return array( 'uop_manage_events' );
	}

	/**
	 * Tell whether posts of a status are shown to everybody.
	 *
	 * @param string $status Status of a post.
	 * @return bool
	 */
	private static function is_public( string $status ): bool {
		return in_array( $status, get_post_stati( array( 'public' => true ) ), true );
	}

	/**
	 * Make sure the filters of WordPress run for a query that can find events, so that limit() is asked.
	 *
	 * Some lists of WordPress switch the filters off, such as the dialog that attaches a picture to a post.
	 *
	 * @param mixed $query Query about to run.
	 */
	public function watch( $query ): void {
		if ( $query instanceof \WP_Query && self::names_events( $query->get( 'post_type' ) ) ) {
			$query->set( 'suppress_filters', false );
		}
	}

	/**
	 * Limit a query of WordPress: an event that is not public is found only for an account that may manage it.
	 *
	 * This is what keeps drafts and private events out of lists, searches, feeds and counts, for every account
	 * and through every way that asks WordPress for posts.
	 *
	 * @param mixed $where Conditions of the query so far.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public function limit( $where, $query = null ) {
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query ) {
			return $where;
		}
		$type = $query->get( 'post_type' );
		// A query that names its post types and not this one finds no event. One that names none may.
		if ( ! self::names_events( $type ) && ! in_array( $type, array( '', null, array() ), true ) ) {
			return $where;
		}
		global $wpdb;
		return $where . $this->condition( $wpdb->posts, (bool) $query->get( 'uop_manageable' ) );
	}

	/**
	 * Count for the account that is asking: the numbers above the list of events name what the list shows.
	 *
	 * WordPress counts every post of the type. An account that manages one event would read from "Drafts (7)"
	 * how many events of others are being prepared (second review of 0.3-B, open point of P-01).
	 *
	 * @param mixed $counts Numbers of WordPress by status.
	 * @param mixed $type   Post type that was counted.
	 * @return mixed
	 */
	public function count( $counts, $type = '' ) {
		if ( self::TYPE !== $type || ! is_object( $counts ) ) {
			return $counts;
		}
		global $wpdb;
		$condition = $this->condition( $wpdb->posts, false );
		if ( '' === $condition ) {
			return $counts;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The condition is built by condition() from numbers and from names of statuses that went through esc_sql(). Not cached: the answer depends on the account.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT post_status, COUNT( * ) AS found FROM %i WHERE post_type = %s', $wpdb->posts, self::TYPE ) . $condition . ' GROUP BY post_status', ARRAY_A );
		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[ (string) $row['post_status'] ] = (int) $row['found'];
		}
		$own = clone $counts;
		foreach ( array_keys( get_object_vars( $own ) ) as $status ) {
			$own->$status = $found[ $status ] ?? 0;
		}
		return $own;
	}

	/**
	 * Take the view "Mine" from the views above the list of events.
	 *
	 * WordPress counts it with a query of its own that passes neither count() nor limit(): an account read
	 * "Mine (2)" and the list behind it showed one event (second review of 0.3-G, T-06). The list of an
	 * account already holds the events it manages and nothing else, so the view said nothing the list does not.
	 *
	 * @param mixed $views Views of the list, by name.
	 * @return mixed
	 */
	public function views( $views ) {
		if ( is_array( $views ) ) {
			unset( $views['mine'] );
		}
		return $views;
	}

	/**
	 * Limit the search of WordPress for the post before or after another one in the same way.
	 *
	 * @param mixed $where Conditions so far; the table of posts is called "p" there.
	 * @return mixed
	 */
	public function limit_neighbour( $where ) {
		return is_string( $where ) ? $where . $this->condition( 'p', false ) : $where;
	}

	/**
	 * Tell whether the post types a query names include events.
	 *
	 * @param mixed $type Post type or types as given to the query.
	 * @return bool
	 */
	private static function names_events( $type ): bool {
		return 'any' === $type || self::TYPE === $type || ( is_array( $type ) && ( in_array( self::TYPE, $type, true ) || in_array( 'any', $type, true ) ) );
	}

	/**
	 * Write the condition that hides the events the current account may not manage unless they are public.
	 *
	 * @param string $posts  Name of the table of posts in the query.
	 * @param bool   $strict Whether to hide public events the account may not manage as well.
	 * @return string Empty when nothing is hidden from the account.
	 */
	private function condition( string $posts, bool $strict ): string {
		$user_id = get_current_user_id();
		$every   = array();
		$mine    = array();
		$single  = array();
		$home    = false;
		// Without the right of WordPress the permission check allows nothing; nothing is looked up then.
		if ( $user_id > 0 && user_can( $user_id, 'uop_manage_events' ) ) {
			$actor = new Actor( $user_id );
			$scope = $this->home();
			$home  = $scope && $this->manages( $actor, new PolicyObject( $scope->id, 'organization', $scope->id ) );
			$every = $this->directory->organizations();
			foreach ( $every as $organization ) {
				if ( $this->manages( $actor, new PolicyObject( $organization, 'organization', $organization ) ) ) {
					$mine[] = $organization;
				}
			}
			foreach ( $this->directory->assigned_to( $user_id ) as $post_id ) {
				$organization = $this->directory->organization_of( $post_id );
				if ( null !== $organization && ! in_array( $organization, $mine, true ) && $this->manages( $actor, new PolicyObject( $organization, 'event', $post_id, null, $post_id ) ) ) {
					$single[] = $post_id;
				}
			}
		}
		$others = array_values( array_diff( $every, $mine ) );
		if ( $home && ! $others ) {
			return '';
		}
		$statuses = $strict ? array() : array_values( get_post_stati( array( 'public' => true ) ) );
		// The table is named by WordPress, the type by this class, the numbers are numbers: only the names of statuses come from elsewhere.
		$open = $posts . ".post_type <> '" . self::TYPE . "'";
		if ( $statuses ) {
			$open .= ' OR ' . $posts . ".post_status IN ( '" . implode( "', '", array_map( 'esc_sql', $statuses ) ) . "' )";
		}
		if ( $home ) {
			// Everything but the events of the organizations the account does not manage. A post without settings belongs to nobody yet.
			$hidden = array_values( array_diff( $this->directory->events_of( $others ), $single ) );
			if ( ! $hidden ) {
				return '';
			}
			$open .= ' OR ' . $posts . '.ID NOT IN ( ' . implode( ', ', array_map( 'intval', $hidden ) ) . ' )';
		} else {
			$shown = array_values( array_unique( array_merge( $this->directory->events_of( $mine ), $single ) ) );
			if ( $shown ) {
				$open .= ' OR ' . $posts . '.ID IN ( ' . implode( ', ', array_map( 'intval', $shown ) ) . ' )';
			}
		}
		return ' AND ( ' . $open . ' )';
	}

	/**
	 * Keep an event somebody registered for out of the trash and from deletion.
	 *
	 * What counts is whether the plugin has settings for the post, not what type the post says it is: a post
	 * whose type something changed behind the back of the plugin is still the event people registered for.
	 *
	 * @param mixed $decision What an earlier filter decided; null means go on.
	 * @param mixed $post     Post.
	 * @return mixed False to refuse, otherwise the decision so far.
	 */
	public function keep( $decision, $post = null ) {
		if ( self::$aside || ! $post instanceof \WP_Post || 'revision' === $post->post_type ) {
			return $decision;
		}
		$organization = $this->organization_behind( $post );
		if ( null !== $organization && ! ( $this->service )()->may_be_deleted( new OrgScope( $organization ), $post->ID ) ) {
			return false;
		}
		return $decision;
	}

	/**
	 * Find the organization the plugin stored settings for under the number of a post.
	 *
	 * For an event a failure of the database is a failure of the request: nothing is deleted unchecked. For any
	 * other post of the website it is not; such a post is none of the plugin's business then.
	 *
	 * @param \WP_Post $post Post.
	 * @return int|null
	 */
	private function organization_behind( \WP_Post $post ): ?int {
		if ( self::TYPE === $post->post_type ) {
			return $this->directory->organization_of( $post->ID );
		}
		try {
			return $this->directory->organization_of( $post->ID );
		} catch ( \RuntimeException ) {
			return null;
		}
	}

	/**
	 * Keep an event an event, and keep it out of the trash on the ways that do not ask keep().
	 *
	 * WordPress accepts "trash" as a status like any other when a post is saved: from the form of the classic
	 * editor, from bulk edit, over XML-RPC, from any call that updates a post. All of them pass here. The status
	 * the post had is kept then; everything else of the change is saved.
	 *
	 * @param mixed $data    The post as it is about to be stored.
	 * @param mixed $postarr The post as it was given; holds the number of an existing post.
	 * @return mixed
	 */
	public function hold( $data, $postarr = array() ) {
		$post_id = is_array( $postarr ) && isset( $postarr['ID'] ) && is_numeric( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		$stored  = $post_id > 0 ? get_post( $post_id ) : null;
		if ( self::$aside || ! is_array( $data ) || ! $stored instanceof \WP_Post || self::TYPE !== $stored->post_type ) {
			return $data;
		}
		$organization = $this->directory->organization_of( $post_id );
		if ( null === $organization ) {
			return $data;
		}
		// What the plugin stored for the post names it as an event; as a post of another type it would be out of reach of every rule.
		if ( isset( $data['post_type'] ) && self::TYPE !== $data['post_type'] ) {
			$data['post_type'] = self::TYPE;
		}
		if ( isset( $data['post_status'] ) && 'trash' === $data['post_status'] && 'trash' !== $stored->post_status
			&& ! ( $this->service )()->may_be_deleted( new OrgScope( $organization ), $post_id ) ) {
			$data['post_status'] = $stored->post_status;
			// On the way here WordPress has given the post the address of a post in the trash and noted the one it had.
			if ( metadata_exists( 'post', $post_id, '_wp_desired_post_slug' ) ) {
				$data['post_name'] = (string) get_post_meta( $post_id, '_wp_desired_post_slug', true );
				delete_post_meta( $post_id, '_wp_desired_post_slug' );
			}
		}
		return $data;
	}

	/**
	 * Take away what the plugin stored for an event WordPress is deleting for good.
	 *
	 * @param mixed $post_id Post.
	 */
	public function forget( $post_id ): void {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		if ( self::$aside || ! $post instanceof \WP_Post || 'revision' === $post->post_type ) {
			return;
		}
		$organization = $this->organization_behind( $post );
		if ( null !== $organization ) {
			( $this->service )()->forget( new OrgScope( $organization ), $post->ID, get_current_user_id(), SqlTime::now( $this->clock ), CorrelationId::generate() );
		}
	}

	/**
	 * Make a newly saved event post an event of the organization of this website.
	 *
	 * The time zone is the one of the website when it has a current name, otherwise UTC; the event can change
	 * it while it has no dates. An account that may not set up events is refused by the service; the post
	 * then stays what it was. The hook runs for posts of this type only, never for a revision or an autosave.
	 *
	 * @param mixed $post_id Post.
	 * @param mixed $post    Post as saved.
	 */
	public function set_up( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || self::TYPE !== $post->post_type || in_array( $post->post_status, array( 'auto-draft', 'trash' ), true )
			|| null !== $this->directory->organization_of( $post->ID ) ) {
			return;
		}
		$scope = $this->home();
		if ( ! $scope ) {
			return;
		}
		$zone = wp_timezone_string();
		try {
			( $this->service )()->configure( new Actor( get_current_user_id() ), $scope, $post->ID, EventZone::is_current( $zone ) ? $zone : 'UTC', SqlTime::now( $this->clock ), CorrelationId::generate() );
		} catch ( \RuntimeException | \InvalidArgumentException | \LogicException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Refused or set up by another request in the same moment; either way the post is saved and stays without settings or has them.
			// Nothing to add: the post is shown as "not set up" until an account that may sets it up.
		}
	}

	/**
	 * Decide about one event post for one account.
	 *
	 * @param Actor $actor    Account.
	 * @param int   $post_id  Post of the event.
	 * @param bool  $deleting Whether the question is about the trash or deletion.
	 * @return bool
	 */
	private function may( Actor $actor, int $post_id, bool $deleting ): bool {
		$organization = $this->directory->organization_of( $post_id );
		if ( null === $organization ) {
			// Not set up yet: it belongs to nobody in particular. Who may set up events may finish or discard it.
			$scope = $this->home();
			return $scope && $this->manages( $actor, new PolicyObject( $scope->id, 'organization', $scope->id ) );
		}
		$scope = new OrgScope( $organization );
		if ( ! $this->manages( $actor, new PolicyObject( $scope->id, 'event', $post_id, null, $post_id ) ) ) {
			return false;
		}
		return ! $deleting || ( $this->service )()->may_be_deleted( $scope, $post_id );
	}

	/**
	 * Ask the permission check of the plugin.
	 *
	 * @param Actor        $actor         Account.
	 * @param PolicyObject $domain_object Event or organization.
	 * @return bool
	 */
	private function manages( Actor $actor, PolicyObject $domain_object ): bool {
		return $actor->user_id > 0 && $this->policy->can( $actor, 'event.manage', $domain_object )->allowed;
	}

	/**
	 * The organization of this website (decision D1-2: one organization per installation).
	 *
	 * @return OrgScope|null Null while the website has none.
	 */
	private function home(): ?OrgScope {
		$id = (int) get_option( 'uop_default_organization_id', 0 );
		return $id > 0 ? new OrgScope( $id ) : null;
	}
}
