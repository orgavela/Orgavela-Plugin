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
 */
final class EventPostType implements EventPosts {
	/**
	 * Name of the post type.
	 */
	public const TYPE = 'uop_event';

	/**
	 * Stored as "uop_rewrite_version" once the address rules of the website know the post type;
	 * raised whenever the address of events changes.
	 */
	private const REWRITE_VERSION = '1';

	/**
	 * Questions WordPress asks about one post.
	 */
	private const ABOUT_ONE = array( 'edit_post', 'delete_post', 'read_post', 'publish_post', 'edit_uop_event', 'delete_uop_event', 'read_uop_event' );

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
		add_action( 'before_delete_post', array( $this, 'forget' ), 10, 1 );
		add_action( 'save_post_' . self::TYPE, array( $this, 'set_up' ), 10, 2 );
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
					'all_items'          => __( 'All events', 'uop-core' ),
				),
				'public'          => true,
				'show_in_rest'    => true,
				'has_archive'     => false,
				'menu_icon'       => 'dashicons-calendar-alt',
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
		if ( self::REWRITE_VERSION !== get_option( 'uop_rewrite_version' ) ) {
			// Once per website: without this the address of an event leads nowhere until somebody saves the permalink settings.
			flush_rewrite_rules( false );
			update_option( 'uop_rewrite_version', self::REWRITE_VERSION, true );
		}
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
	 * WordPress has already translated the question into the names of the post type. Only these names are
	 * replaced here; a question about anything else passes unchanged, and so does one WordPress has
	 * answered itself, such as reading a published event.
	 *
	 * @param mixed $caps    Rights WordPress requires so far.
	 * @param mixed $cap     The question as asked.
	 * @param mixed $user_id Account.
	 * @param mixed $args    What the question is about; for a post its number comes first.
	 * @return mixed Rights to require.
	 */
	public function decide( $caps, $cap = '', $user_id = 0, $args = array() ) {
		if ( ! is_array( $caps ) ) {
			return $caps;
		}
		$own = false;
		foreach ( $caps as $required ) {
			$own = $own || ( is_string( $required ) && str_ends_with( $required, '_uop_events' ) );
		}
		if ( ! $own ) {
			return $caps;
		}
		$actor = new Actor( (int) $user_id );
		$post  = null;
		if ( in_array( $cap, self::ABOUT_ONE, true ) && is_array( $args ) && isset( $args[0] ) && is_numeric( $args[0] ) ) {
			$post = get_post( (int) $args[0] );
			if ( $post instanceof \WP_Post && 'revision' === $post->post_type ) {
				$post = get_post( $post->post_parent );
			}
		}
		if ( $post instanceof \WP_Post && self::TYPE === $post->post_type ) {
			$deleting = in_array( $cap, array( 'delete_post', 'delete_uop_event' ), true );
			return $this->may( $actor, $post->ID, $deleting ) ? array( 'uop_manage_events' ) : array( 'do_not_allow' );
		}
		if ( in_array( $cap, self::ABOUT_ONE, true ) ) {
			// About one post, and the post is no event after all: WordPress was misled or the post is gone.
			return array( 'do_not_allow' );
		}
		if ( 'create_uop_events' === $cap ) {
			$scope = $this->home();
			return $scope && $this->manages( $actor, new PolicyObject( $scope->id, 'organization', $scope->id ) ) ? array( 'uop_manage_events' ) : array( 'do_not_allow' );
		}
		// A general question, such as whether the menu is shown. Each event is decided when it is asked about.
		return array( 'uop_manage_events' );
	}

	/**
	 * Keep an event somebody registered for out of the trash and from deletion.
	 *
	 * @param mixed $decision What an earlier filter decided; null means go on.
	 * @param mixed $post     Post.
	 * @return mixed False to refuse, otherwise the decision so far.
	 */
	public function keep( $decision, $post = null ) {
		if ( ! $post instanceof \WP_Post || self::TYPE !== $post->post_type ) {
			return $decision;
		}
		$organization = $this->directory->organization_of( $post->ID );
		if ( null !== $organization && ! ( $this->service )()->may_be_deleted( new OrgScope( $organization ), $post->ID ) ) {
			return false;
		}
		return $decision;
	}

	/**
	 * Take away what the plugin stored for an event WordPress is deleting for good.
	 *
	 * @param mixed $post_id Post.
	 */
	public function forget( $post_id ): void {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		if ( ! $post instanceof \WP_Post || self::TYPE !== $post->post_type ) {
			return;
		}
		$organization = $this->directory->organization_of( $post->ID );
		if ( null !== $organization ) {
			( $this->service )()->forget( new Actor( get_current_user_id() ), new OrgScope( $organization ), $post->ID, CorrelationId::generate() );
		}
	}

	/**
	 * Make a newly saved event post an event of the organization of this website.
	 *
	 * The time zone is the one of the website when it has a name, otherwise UTC; the event can change it
	 * while it has no dates. An account that may not set up events is refused by the service; the post
	 * then stays what it was.
	 *
	 * @param mixed $post_id Post.
	 * @param mixed $post    Post as saved.
	 */
	public function set_up( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || self::TYPE !== $post->post_type || in_array( $post->post_status, array( 'auto-draft', 'trash' ), true )
			|| wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || null !== $this->directory->organization_of( $post->ID ) ) {
			return;
		}
		$scope = $this->home();
		if ( ! $scope ) {
			return;
		}
		$zone = wp_timezone_string();
		try {
			( $this->service )()->configure( new Actor( get_current_user_id() ), $scope, $post->ID, EventZone::is_current( $zone ) ? $zone : 'UTC', SqlTime::now( $this->clock ), CorrelationId::generate() );
		} catch ( \RuntimeException | \InvalidArgumentException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Refused or set up by another request in the same moment; either way the post is saved and stays without settings or has them.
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
