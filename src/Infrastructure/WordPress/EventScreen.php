<?php
/**
 * The page of the administration on which an event gets its registration period, form and dates.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\Event\EventPosts;
use UOP\Application\Event\EventService;
use UOP\Application\Policy\Actor;
use UOP\Application\Query\EventReadService;
use UOP\Application\Query\FormReadService;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Domain\Events\EventZone;
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\DatabaseException;
use UOP\Infrastructure\Database\EventDirectory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The text of an event is edited where WordPress edits posts. How the event is run is set here, on a page
 * of its own under "Events": plain forms without scripts, one signed form per step, and after every step
 * a fresh page that says what happened. An entry that was refused stays in its form (ADR 322 no. 5).
 *
 * The page decides nothing about rights. It hands every step to the services, which ask the permission
 * check of the plugin for exactly this event and this account; the signature of the form only shows that
 * the request comes from this page.
 */
final class EventScreen {
	/**
	 * Name of the page in the address.
	 */
	public const PAGE = 'uop-event';

	/**
	 * Name in the signature of a form.
	 */
	public const ACTION = 'uop_event_save';

	/**
	 * What the services say when they refuse, and the notice shown for it.
	 */
	private const REFUSALS = array(
		'Stale event settings version.'                    => 'stale',
		'The time zone cannot change while the event has dates.' => 'zone_fixed',
		'Unknown time zone.'                               => 'zone',
		'Form unavailable.'                                => 'form',
		'The registration has to close after it opens.'    => 'window',
		'A date has to end after it begins.'               => 'order',
		'This local time does not exist in the time zone.' => 'time',
		'A local time with its offset is required.'        => 'time',
		'The date is outside the years 2000 to 2199.'      => 'range',
		'The event has as many dates as it may have.'      => 'limit',
		'A registration names this date.'                  => 'in_use',
		'Date unavailable.'                                => 'date_gone',
		'Event unavailable.'                               => 'unavailable',
		'Event post unavailable.'                          => 'unavailable',
		'The event is set up already.'                     => 'set_up',
	);

	/**
	 * Notices that report a change; every other notice reports that nothing changed.
	 */
	private const DONE = array( 'saved', 'set_up', 'date_added', 'date_changed', 'date_removed' );

	/**
	 * Fields a form of this page can send, each a single text.
	 */
	private const FIELDS = array( 'event', 'step', 'version', 'timezone', 'open', 'open_shown', 'close', 'close_shown', 'form', 'start', 'start_shown', 'end', 'end_shown', 'date' );

	/**
	 * Notices after which a refused entry does not come back: there is nothing to correct, or the page has to
	 * show what is stored now, so that nothing is saved over a change nobody has seen.
	 */
	private const LEAD_ON = array( 'unavailable', 'stale', 'date_gone' );

	/**
	 * Notice for an entry that was refused in this request, or nothing; the page shows it with what was entered.
	 *
	 * @var string
	 */
	private string $refused = '';

	/**
	 * What the refused form sent.
	 *
	 * @var array<string, string>
	 */
	private array $entered = array();

	/**
	 * Bind what the page shows and changes.
	 *
	 * @param EventDirectory   $directory Organization of an event.
	 * @param EventService     $events    Changes events.
	 * @param EventReadService $reading   Reads events.
	 * @param FormReadService  $forms     Reads forms.
	 * @param EventPosts       $posts     Posts of events.
	 * @param Clock            $clock     Time.
	 */
	public function __construct( private EventDirectory $directory, private EventService $events, private EventReadService $reading, private FormReadService $forms, private EventPosts $posts, private Clock $clock ) {}

	/** Attach the page to WordPress. */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), AdminMenu::AT_EVENT );
		add_action( 'add_meta_boxes_' . EventPostType::TYPE, array( $this, 'add_box' ) );
		add_filter( 'post_row_actions', array( $this, 'row_action' ), 10, 2 );
		add_filter( 'removable_query_args', array( $this, 'forget_notice' ) );
	}

	/**
	 * Have WordPress take the name of a notice out of the address once the page is shown, so that
	 * loading the page again does not repeat a notice about something that happened once.
	 *
	 * @param mixed $names Names WordPress removes from the address.
	 * @return mixed
	 */
	public function forget_notice( $names ) {
		return StepNotice::forget( $names );
	}

	/** Put the page below the menu of the plugin, after the list of events. Every event is decided when it is opened. */
	public function add_page(): void {
		$hook = add_submenu_page( AdminMenu::PAGE, __( 'Registration and dates', 'uop-core' ), __( 'Registration and dates', 'uop-core' ), 'uop_manage_events', self::PAGE, array( $this, 'render' ) );
		// The page receives its own forms before WordPress prints anything: a step that worked leads on, a refused entry is shown with what was entered.
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( $this, 'receive' ) );
		}
	}

	/** Point from the editor of the text to this page. */
	public function add_box(): void {
		add_meta_box( 'uop-event-setup', __( 'Registration and dates', 'uop-core' ), array( $this, 'render_box' ), EventPostType::TYPE, 'side' );
	}

	/**
	 * Address of the page for one event, or of the list of events.
	 *
	 * @param int $post_id Post of the event; 0 for the list.
	 * @return string
	 */
	public static function url( int $post_id = 0 ): string {
		$query = array( 'page' => self::PAGE );
		if ( $post_id > 0 ) {
			$query['event'] = $post_id;
		}
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/**
	 * Add the link to this page to the row of an event in the list of events.
	 *
	 * @param mixed $actions Links so far.
	 * @param mixed $post    Post of the row.
	 * @return mixed
	 */
	public function row_action( $actions, $post = null ) {
		if ( is_array( $actions ) && $post instanceof \WP_Post && EventPostType::TYPE === $post->post_type && 'trash' !== $post->post_status && current_user_can( 'edit_post', $post->ID ) ) {
			$actions['uop_event'] = '<a href="' . esc_url( self::url( $post->ID ) ) . '">' . esc_html__( 'Registration and dates', 'uop-core' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Print the box in the editor of the text.
	 *
	 * @param mixed $post Post being edited.
	 */
	public function render_box( $post = null ): void {
		echo '<p>' . esc_html__( 'Registration period, form and dates of this event are set on a page of their own.', 'uop-core' ) . '</p>';
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( 'auto-draft' === $post->post_status ) {
			// The editor does not print this box again after saving. The way to the page is therefore offered from the
			// start, and the sentence stays true after the event was saved.
			echo '<p>' . esc_html__( 'Save the event before you open that page.', 'uop-core' ) . '</p>';
		}
		echo '<p><a class="button" href="' . esc_url( self::url( $post->ID ) ) . '">' . esc_html__( 'Registration and dates', 'uop-core' ) . '</a></p>';
	}

	/** Receive a form of this page, hand the step to the services, and lead on or keep a refused entry for the page. */
	public function receive(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		$post_id = isset( $_POST['event'] ) && is_scalar( $_POST['event'] ) ? absint( wp_unslash( $_POST['event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the next line, with the event in the name.
		check_admin_referer( self::ACTION . '_' . $post_id );
		$input     = array();
		$malformed = false;
		foreach ( self::FIELDS as $name ) {
			// A field sent as a group or in another encoding is not read as empty: an empty end of the registration means "no limit".
			$malformed      = $malformed || ( isset( $_POST[ $name ] ) && ( ! is_scalar( $_POST[ $name ] ) || ! mb_check_encoding( (string) $_POST[ $name ], 'UTF-8' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only looked at; read in the next line.
			$input[ $name ] = isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $name ] ) ) : '';
		}
		// The step is about the event the signature was checked for, and no other reading of the field.
		$input['event'] = (string) $post_id;
		$notice         = $malformed ? 'invalid' : $this->process( get_current_user_id(), $input );
		if ( ! $malformed && in_array( $input['step'], array( 'settings', 'add', 'change' ), true ) && ! in_array( $notice, array_merge( self::DONE, self::LEAD_ON ), true ) ) {
			$this->refused = $notice;
			$this->entered = FormText::kept( $input );
			return;
		}
		wp_safe_redirect( StepNotice::to( self::url( $post_id ), self::PAGE, $notice ) );
		exit;
	}

	/**
	 * What a refused form sent for one step, or nothing.
	 *
	 * @param string $step Step of the form about to be printed.
	 * @return array<string, string>|null
	 */
	private function kept( string $step ): ?array {
		return '' !== $this->refused && ( $this->entered['step'] ?? '' ) === $step ? $this->entered : null;
	}

	/**
	 * Carry out one step for one account and name the notice to show.
	 *
	 * Who may do what is decided by the services alone. Whatever they refuse changes nothing. An account that
	 * may not manage the event gets one answer, "unavailable": for every step, for an event of somebody else,
	 * for a post without settings and for a number behind which there is nothing.
	 *
	 * @param int   $account Account of WordPress that sent the form.
	 * @param array $input   Fields of the form, as text.
	 * @phpstan-param array<string, string> $input
	 * @return string Name of the notice.
	 */
	public function process( int $account, array $input ): string {
		$actor   = new Actor( $account );
		$post_id = absint( $input['event'] ?? 0 );
		$step    = (string) ( $input['step'] ?? '' );
		$now     = SqlTime::now( $this->clock );
		try {
			$organization = $this->directory->organization_of( $post_id );
			if ( null === $organization ) {
				return $this->set_up( $actor, $post_id, $step, $now );
			}
			$scope = new OrgScope( $organization );
			// Read first, as this account. The answer to this decides whether the account learns anything at all.
			try {
				$settings = $this->reading->settings( $actor, $scope, $post_id );
			} catch ( AccessDeniedException ) {
				return 'unavailable';
			}
			if ( ! $settings || ! $this->posts->is_event( $post_id ) ) {
				// Gone in the meantime, or in the trash.
				return 'unavailable';
			}
			if ( 'set_up' === $step ) {
				// Sent twice, or set up by somebody else in the meantime: it is set up.
				return 'set_up';
			}
			if ( 'settings' === $step ) {
				if ( absint( $input['version'] ?? 0 ) !== (int) $settings['version'] ) {
					// Before anything is said about the content. The service checks it again inside its transaction.
					return 'stale';
				}
				return $this->save_settings( $actor, $scope, $post_id, $input, (string) $settings['timezone'], $now );
			}
			if ( 'remove' === $step ) {
				$this->events->remove_occurrence( $actor, $scope, $post_id, PublicId::from_string( (string) ( $input['date'] ?? '' ) ), CorrelationId::generate() );
				return 'date_removed';
			}
			if ( 'add' !== $step && 'change' !== $step ) {
				return 'invalid';
			}
			// A date is entered in the time zone of the event.
			$zone  = (string) $settings['timezone'];
			$start = self::entered( $input, 'start', $zone, true );
			$end   = self::entered( $input, 'end', $zone, true );
			if ( null === $start || null === $end ) {
				return 'time';
			}
			$window = new OccurrenceWindow( $start, $end, $zone );
			if ( 'add' === $step ) {
				$this->events->add_occurrence( $actor, $scope, $post_id, $window, $now, CorrelationId::generate() );
				return 'date_added';
			}
			$this->events->reschedule_occurrence( $actor, $scope, $post_id, PublicId::from_string( (string) ( $input['date'] ?? '' ) ), $window, $now, CorrelationId::generate() );
			return 'date_changed';
		} catch ( AccessDeniedException ) {
			// The account manages the event and asked for something beyond that, such as another form.
			return 'denied';
		} catch ( DatabaseException ) {
			return 'failed';
		} catch ( InvalidArgumentException $refusal ) {
			return self::REFUSALS[ $refusal->getMessage() ] ?? 'invalid';
		} catch ( RuntimeException $refusal ) {
			return self::REFUSALS[ $refusal->getMessage() ] ?? 'unavailable';
		}
	}

	/**
	 * Set up a post that has no settings yet, in the organization of the website and with its time zone.
	 *
	 * @param Actor  $actor   Account.
	 * @param int    $post_id Post.
	 * @param string $step    Step the form asks for; nothing else is possible for such a post.
	 * @param string $now     Time of the change in UTC.
	 * @return string Name of the notice.
	 */
	private function set_up( Actor $actor, int $post_id, string $step, string $now ): string {
		$home = (int) get_option( 'uop_default_organization_id', 0 );
		if ( 'set_up' !== $step || $home < 1 ) {
			return 'unavailable';
		}
		$zone = wp_timezone_string();
		try {
			$this->events->configure( $actor, new OrgScope( $home ), $post_id, EventZone::is_current( $zone ) ? $zone : 'UTC', $now, CorrelationId::generate() );
		} catch ( AccessDeniedException ) {
			return 'unavailable';
		}
		return 'set_up';
	}

	/**
	 * Read a time of a form: local time of the zone, without offset.
	 *
	 * The form also carries the moment the page showed in the field, with its offset. A field sent back as it was
	 * shown keeps that moment: otherwise saving again would move a time in the hour that occurs twice when the
	 * clocks are set back. The services check the moment against the zone either way.
	 *
	 * @param array  $input  Fields of the form, as text.
	 * @param string $name   Name of the field.
	 * @param string $zone   Time zone the time belongs to.
	 * @param bool   $as_was Whether what the page showed still belongs to this zone.
	 * @phpstan-param array<string, string> $input
	 * @return string|null Local time with offset; null when the field cannot be read.
	 */
	private static function entered( array $input, string $name, string $zone, bool $as_was ): ?string {
		$entered = (string) ( $input[ $name ] ?? '' );
		$shown   = (string) ( $input[ $name . '_shown' ] ?? '' );
		if ( $as_was && '' !== $entered && self::field_time( $shown ) === $entered ) {
			return $shown;
		}
		return OccurrenceWindow::with_offset( $entered, $zone );
	}

	/**
	 * Hand the settings of the form to the service.
	 *
	 * Times are entered without an offset and belong to the time zone chosen in the same form.
	 *
	 * @param Actor    $actor   Account.
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @param array    $input   Fields of the form, as text.
	 * @param string   $stored  Time zone of the event as stored.
	 * @param string   $now     Time of the change in UTC.
	 * @phpstan-param array<string, string> $input
	 * @return string Name of the notice.
	 */
	private function save_settings( Actor $actor, OrgScope $scope, int $post_id, array $input, string $stored, string $now ): string {
		$zone  = (string) ( $input['timezone'] ?? '' );
		$times = array();
		foreach ( array( 'open', 'close' ) as $name ) {
			$entered        = (string) ( $input[ $name ] ?? '' );
			$times[ $name ] = '' === $entered ? null : self::entered( $input, $name, $zone, $zone === $stored );
			if ( '' !== $entered && null === $times[ $name ] ) {
				return EventZone::is_known( $zone ) ? 'time' : 'zone';
			}
		}
		$form = (string) ( $input['form'] ?? '' );
		$this->events->save_settings(
			$actor,
			$scope,
			$post_id,
			absint( $input['version'] ?? 0 ),
			array(
				'timezone'              => $zone,
				'registration_open_at'  => $times['open'],
				'registration_close_at' => $times['close'],
				'form'                  => '' === $form ? null : $form,
			),
			$now,
			CorrelationId::generate()
		);
		return 'saved';
	}

	/** Print the page. */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The address only says what to show; every change is a signed form.
		$post_id = isset( $_GET['event'] ) && is_scalar( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0;
		$notice  = StepNotice::shown( self::PAGE );
		$after   = isset( $_GET['after'] ) && is_scalar( $_GET['after'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['after'] ) ) : '';
		$editing = isset( $_GET['date'] ) && is_scalar( $_GET['date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['date'] ) ) : '';
		$page    = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$asked   = isset( $_GET['remove'] ) && is_scalar( $_GET['remove'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['remove'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== $this->refused ) {
			// A refused entry is shown on the page it was sent from, whatever the address says.
			$post_id = absint( $this->entered['event'] );
			$notice  = $this->refused;
			$editing = 'change' === $this->entered['step'] ? $this->entered['date'] : '';
			$asked   = '';
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Registration and dates', 'uop-core' ) . '</h1>';
		$texts = self::notices();
		if ( isset( $texts[ $notice ] ) ) {
			$done = in_array( $notice, self::DONE, true );
			// Announced by a screen reader when the page has loaded: a refusal at once, everything else when it is the reader's turn.
			wp_admin_notice(
				$texts[ $notice ],
				array(
					'type'       => $done ? 'success' : 'error',
					'attributes' => array( 'role' => $done ? 'status' : 'alert' ),
				)
			);
		}
		if ( 0 === $post_id ) {
			$this->render_list( $page );
		} else {
			$this->render_event( $post_id, $after, $editing, $asked );
		}
		echo '</div>';
	}

	/**
	 * Print the events the account manages, newest change first.
	 *
	 * The query asks for exactly these: EventPostType::limit() reads "uop_manageable" and leaves out what the
	 * account may only read because it is public.
	 *
	 * @param int $page Page of the list, from 1.
	 */
	private function render_list( int $page ): void {
		$query = new \WP_Query(
			array(
				'post_type'           => EventPostType::TYPE,
				'post_status'         => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page'      => 50,
				'paged'               => $page,
				'orderby'             => 'modified',
				'order'               => 'DESC',
				'ignore_sticky_posts' => true,
				'uop_manageable'      => true,
			)
		);
		if ( ! $query->posts ) {
			echo '<p>' . esc_html( current_user_can( 'create_uop_events' ) && 1 === $page ? __( 'There is no event yet. Add one under “Events”.', 'uop-core' ) : __( 'There is no event here for this account to manage.', 'uop-core' ) ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Choose an event to set its registration period, its form and its dates.', 'uop-core' ) . '</p><ul class="ul-disc">';
		foreach ( $query->posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				echo '<li><a href="' . esc_url( self::url( $post->ID ) ) . '">' . esc_html( self::title( $post ) ) . '</a></li>';
			}
		}
		echo '</ul><p>';
		if ( $page > 1 ) {
			echo '<a href="' . esc_url( add_query_arg( 'paged', $page - 1, self::url() ) ) . '">' . esc_html__( 'Previous events', 'uop-core' ) . '</a> ';
		}
		if ( $page < (int) $query->max_num_pages ) {
			echo '<a href="' . esc_url( add_query_arg( 'paged', $page + 1, self::url() ) ) . '">' . esc_html__( 'More events', 'uop-core' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * Print one event: its settings and its dates.
	 *
	 * @param int    $post_id Post of the event.
	 * @param string $after   Date after which the list of dates continues, or nothing.
	 * @param string $editing Date to change, or nothing.
	 * @param string $asked   Date the address asks to remove, or nothing.
	 */
	private function render_event( int $post_id, string $after, string $editing, string $asked = '' ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || EventPostType::TYPE !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! current_user_can( 'edit_post', $post_id ) ) {
			// One answer for an event that does not exist and for one of somebody else.
			wp_admin_notice( __( 'This event is not available.', 'uop-core' ), array( 'type' => 'error' ) );
			return;
		}
		echo '<h2>' . esc_html( self::title( $post ) ) . '</h2>';
		echo '<p><a href="' . esc_url( (string) get_edit_post_link( $post_id, 'url' ) ) . '">' . esc_html__( 'Edit the text of the event', 'uop-core' ) . '</a> | <a href="' . esc_url( admin_url( 'edit.php?post_type=' . EventPostType::TYPE ) ) . '">' . esc_html__( 'All events', 'uop-core' ) . '</a></p>';
		$organization = $this->directory->organization_of( $post_id );
		if ( null === $organization ) {
			echo '<p>' . esc_html__( 'This event is not set up yet.', 'uop-core' ) . '</p>';
			$this->open_form( $post_id, 'set_up' );
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Set up the event', 'uop-core' ) . '</button></p></form>';
			return;
		}
		$actor = new Actor( get_current_user_id() );
		$scope = new OrgScope( $organization );
		try {
			$settings = $this->reading->settings( $actor, $scope, $post_id );
			try {
				$dates = $this->reading->occurrences( $actor, $scope, $post_id, '' === $after ? null : PublicId::from_string( $after ) );
			} catch ( InvalidArgumentException ) {
				$dates = null;
			}
			if ( '' !== $after && ( ! $dates || ! $dates['items'] ) ) {
				// The date the list was to continue after is gone, or the address was changed by hand: from the beginning.
				$after = '';
				$dates = $this->reading->occurrences( $actor, $scope, $post_id );
			}
		} catch ( AccessDeniedException ) {
			$settings = null;
			$dates    = null;
		}
		if ( ! $settings || ! $dates ) {
			wp_admin_notice( __( 'This event is not available.', 'uop-core' ), array( 'type' => 'error' ) );
			return;
		}
		$this->render_settings( $actor, $scope, $post_id, $settings, (bool) $dates['items'] || '' !== $after );
		$this->render_dates( $post_id, (string) $settings['timezone'], $dates, $after, $editing, $asked );
	}

	/**
	 * Print the form for the settings.
	 *
	 * @param Actor    $actor     Account.
	 * @param OrgScope $scope     Organization.
	 * @param int      $post_id   Post of the event.
	 * @param array    $settings  Settings as read.
	 * @param bool     $has_dates Whether the event has dates; the time zone is fixed then.
	 * @phpstan-param array<string, mixed> $settings
	 */
	private function render_settings( Actor $actor, OrgScope $scope, int $post_id, array $settings, bool $has_dates ): void {
		$zone    = (string) $settings['timezone'];
		$current = is_array( $settings['form'] ) ? $settings['form'] : null;
		$kept    = $this->kept( 'settings' );
		echo '<h2>' . esc_html__( 'Settings', 'uop-core' ) . '</h2>';
		$this->open_form( $post_id, 'settings' );
		echo '<input type="hidden" name="version" value="' . esc_attr( $kept['version'] ?? (string) $settings['version'] ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="uop-timezone">' . esc_html__( 'Time zone', 'uop-core' ) . '</label></th><td>';
		if ( $has_dates ) {
			echo '<input type="hidden" name="timezone" value="' . esc_attr( $zone ) . '"><input type="text" id="uop-timezone" class="regular-text" value="' . esc_attr( $zone ) . '" readonly aria-describedby="uop-timezone-help">';
		} else {
			echo '<select id="uop-timezone" name="timezone" aria-describedby="uop-timezone-help">';
			$chosen = $kept && in_array( $kept['timezone'], timezone_identifiers_list(), true ) ? $kept['timezone'] : $zone;
			foreach ( timezone_identifiers_list() as $name ) {
				echo '<option value="' . esc_attr( $name ) . '"' . selected( $name, $chosen, false ) . '>' . esc_html( $name ) . '</option>';
			}
			if ( ! EventZone::is_current( $zone ) ) {
				echo '<option value="' . esc_attr( $zone ) . '"' . selected( $zone, $chosen, false ) . '>' . esc_html( $zone ) . '</option>';
			}
			echo '</select>';
		}
		echo '<p class="description" id="uop-timezone-help">' . esc_html__( 'All times of this event are entered and shown in this time zone. It can only change while the event has no dates.', 'uop-core' ) . '</p></td></tr>';
		foreach ( array(
			'open'  => array( __( 'Registration opens', 'uop-core' ), $settings['registration_open_local'] ),
			'close' => array( __( 'Registration closes', 'uop-core' ), $settings['registration_close_local'] ),
		) as $name => list( $label, $value ) ) {
			echo '<tr><th scope="row"><label for="uop-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input type="hidden" name="' . esc_attr( $name ) . '_shown" value="' . esc_attr( is_string( $value ) ? $value : '' ) . '">';
			$time = $kept[ $name ] ?? self::field_time( $value );
			echo '<input type="datetime-local" id="uop-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $time ) . '"' . ( self::has_seconds( $time ) ? ' step="1"' : '' ) . ' aria-describedby="uop-' . esc_attr( $name ) . '-help">';
			echo '<p class="description" id="uop-' . esc_attr( $name ) . '-help">' . esc_html__( 'Leave empty for no limit.', 'uop-core' ) . '</p></td></tr>';
		}
		echo '<tr><th scope="row"><label for="uop-form">' . esc_html__( 'Registration form', 'uop-core' ) . '</label></th><td>';
		try {
			$forms = $this->forms->page( $actor, $scope )['items'];
		} catch ( AccessDeniedException ) {
			$forms = null;
		}
		if ( null === $forms ) {
			// Forms belong to the organization as a whole. Who is responsible for this one event keeps its form as it is.
			echo '<input type="hidden" name="form" value="' . esc_attr( $current ? (string) $current['public_id'] : '' ) . '"><input type="text" id="uop-form" class="regular-text" value="' . esc_attr( $current ? FormText::literal( (string) $current['title'] ) : __( 'No form', 'uop-core' ) ) . '" readonly aria-describedby="uop-form-help">';
			echo '<p class="description" id="uop-form-help">' . esc_html__( 'Only who manages the forms of the organization can choose another form.', 'uop-core' ) . '</p>';
		} else {
			$stored = $current ? (string) $current['public_id'] : '';
			$chosen = $kept['form'] ?? $stored;
			if ( ! in_array( $chosen, array_merge( array( '', $stored ), array_column( $forms, 'public_id' ) ), true ) ) {
				// The form that was chosen is not offered any more: the stored one stays, not "No form".
				$chosen = $stored;
			}
			$listed = false;
			echo '<select id="uop-form" name="form"><option value="">' . esc_html__( 'No form', 'uop-core' ) . '</option>';
			foreach ( $forms as $form ) {
				if ( 'event' !== $form['context'] ) {
					continue;
				}
				$listed = $listed || $form['public_id'] === $stored;
				echo '<option value="' . esc_attr( $form['public_id'] ) . '"' . selected( $form['public_id'], $chosen, false ) . '>' . esc_html( FormText::literal( (string) $form['title'] ) ) . '</option>';
			}
			if ( $current && ! $listed ) {
				// Archived since, or beyond the first forms of the list: it stays chosen until another one is.
				echo '<option value="' . esc_attr( $stored ) . '"' . selected( $stored, $chosen, false ) . '>' . esc_html( FormText::literal( (string) $current['title'] ) ) . '</option>';
			}
			echo '</select>';
		}
		echo '</td></tr></tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'uop-core' ) . '</button></p></form>';
	}

	/**
	 * Print the dates and the form that adds or changes one.
	 *
	 * @param int    $post_id Post of the event.
	 * @param string $zone    Time zone of the event.
	 * @param array  $dates   Page of dates as read.
	 * @param string $after   Date after which this page of the list begins, or nothing.
	 * @param string $editing Date to change, or nothing.
	 * @param string $asked   Date the address asks to remove, or nothing.
	 * @phpstan-param array{items: list<array<string, string>>, next_cursor: ?string} $dates
	 */
	private function render_dates( int $post_id, string $zone, array $dates, string $after, string $editing, string $asked = '' ): void {
		$here = self::url( $post_id );
		if ( '' !== $after ) {
			$here = add_query_arg( 'after', $after, $here );
		}
		$changing = null;
		echo '<h2>' . esc_html__( 'Dates', 'uop-core' ) . '</h2>';
		if ( '' !== $asked ) {
			// Removing is never one click away: the button in the list leads here, and only this form removes (ADR 322 no. 4).
			$found = array_values( array_filter( $dates['items'], static fn ( array $date ): bool => $date['public_id'] === $asked ) );
			if ( ! $found ) {
				wp_admin_notice(
					__( 'This date does not exist any more. Nothing was changed.', 'uop-core' ),
					array(
						'type'               => 'error',
						'additional_classes' => array( 'inline' ),
						'attributes'         => array( 'role' => 'alert' ),
					)
				);
			} else {
				/* translators: 1: date and time at which a date of an event begins, 2: date and time at which it ends. */
				echo '<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h3 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">' . esc_html( sprintf( __( 'Remove the date from %1$s to %2$s?', 'uop-core' ), self::shown_time( $found[0]['start_at'], $zone ), self::shown_time( $found[0]['end_at'], $zone ) ) ) . '</h3>';
				echo '<p>' . esc_html__( 'A date somebody registered for cannot be removed. Nothing has been changed yet.', 'uop-core' ) . '</p>';
				$this->open_form( $post_id, 'remove' );
				echo '<input type="hidden" name="date" value="' . esc_attr( $found[0]['public_id'] ) . '"><p><button type="submit" class="button button-primary">' . esc_html__( 'Yes, remove the date', 'uop-core' ) . '</button> <a class="button" href="' . esc_url( $here ) . '">' . esc_html__( 'Cancel', 'uop-core' ) . '</a></p></form></div>';
			}
		}
		if ( ! $dates['items'] ) {
			echo '<p>' . esc_html__( 'This event has no dates yet.', 'uop-core' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Begins', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Ends', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $dates['items'] as $date ) {
				$begins = self::shown_time( $date['start_at'], $zone );
				if ( $date['public_id'] === $editing ) {
					$changing = $date;
				}
				echo '<tr><td>' . esc_html( $begins ) . '</td><td>' . esc_html( self::shown_time( $date['end_at'], $zone ) ) . '</td><td>';
				/* translators: %s: date and time at which a date of an event begins. */
				echo '<a class="button" href="' . esc_url( add_query_arg( 'date', $date['public_id'], $here ) . '#uop-date' ) . '" aria-label="' . esc_attr( sprintf( __( 'Change the date beginning %s', 'uop-core' ), $begins ) ) . '">' . esc_html__( 'Change', 'uop-core' ) . '</a> ';
				/* translators: %s: date and time at which a date of an event begins. */
				echo '<a class="button" href="' . esc_url( add_query_arg( 'remove', $date['public_id'], $here ) . '#uop-ask' ) . '" aria-label="' . esc_attr( sprintf( __( 'Remove the date beginning %s', 'uop-core' ), $begins ) ) . '">' . esc_html__( 'Remove', 'uop-core' ) . '</a>';
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( null !== $dates['next_cursor'] ) {
			echo '<p><a href="' . esc_url( add_query_arg( 'after', $dates['next_cursor'], self::url( $post_id ) ) ) . '">' . esc_html__( 'More dates', 'uop-core' ) . '</a></p>';
		}
		echo '<h3 id="uop-date">' . esc_html( $changing ? __( 'Change the date', 'uop-core' ) : __( 'Add a date', 'uop-core' ) ) . '</h3>';
		// The address of the form names the page of the list: a refused entry comes back next to the date it is about.
		$this->open_form( $post_id, $changing ? 'change' : 'add', $here );
		$kept = $this->kept( $changing ? 'change' : 'add' );
		if ( $changing ) {
			echo '<input type="hidden" name="date" value="' . esc_attr( $changing['public_id'] ) . '">';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( array(
			'start' => array( __( 'Begins', 'uop-core' ), $changing['start_local'] ?? null ),
			'end'   => array( __( 'Ends', 'uop-core' ), $changing['end_local'] ?? null ),
		) as $name => list( $label, $value ) ) {
			echo '<tr><th scope="row"><label for="uop-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input type="hidden" name="' . esc_attr( $name ) . '_shown" value="' . esc_attr( is_string( $value ) ? $value : '' ) . '">';
			$time = $kept[ $name ] ?? self::field_time( $value );
			echo '<input type="datetime-local" id="uop-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $time ) . '"' . ( self::has_seconds( $time ) ? ' step="1"' : '' ) . ' required aria-describedby="uop-date-help"></td></tr>';
		}
		/* translators: %s: name of a time zone, such as Europe/Berlin. */
		echo '</tbody></table><p class="description" id="uop-date-help">' . esc_html( sprintf( __( 'Times are in the time zone %s.', 'uop-core' ), $zone ) ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html( $changing ? __( 'Save date', 'uop-core' ) : __( 'Add a date', 'uop-core' ) ) . '</button>';
		if ( $changing ) {
			echo ' <a class="button" href="' . esc_url( $here ) . '">' . esc_html__( 'Cancel', 'uop-core' ) . '</a>';
		}
		echo '</p></form>';
	}

	/**
	 * Open a signed form for one step. It is sent to this page itself, which receives it in receive().
	 *
	 * @param int    $post_id Post of the event.
	 * @param string $step    Step the form asks for.
	 * @param string $address Address of the page the form is sent to; nothing for the page of the event.
	 */
	private function open_form( int $post_id, string $step, string $address = '' ): void {
		echo '<form method="post" action="' . esc_url( '' === $address ? self::url( $post_id ) : $address ) . '">';
		echo '<input type="hidden" name="event" value="' . esc_attr( (string) $post_id ) . '"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
		// Written here instead of by wp_nonce_field(): the page has several forms, and that function gives every field the same id.
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $post_id ) ) . '">';
	}

	/**
	 * Title of an event for a list or heading.
	 *
	 * @param \WP_Post $post Post of the event.
	 * @return string
	 */
	private static function title( \WP_Post $post ): string {
		// The title as stored: no filter of a theme or another plugin adds to it here.
		$title = trim( wp_strip_all_tags( $post->post_title ) );
		return '' === $title ? __( '(no title)', 'uop-core' ) : $title;
	}

	/**
	 * Bring a local time with offset into the form a field for date and time takes.
	 *
	 * @param mixed $local Local time such as "2026-05-01T08:00:00+02:00", or null.
	 * @return string
	 */
	private static function field_time( $local ): string {
		if ( ! is_string( $local ) || strlen( $local ) < 19 ) {
			return '';
		}
		return ':00' === substr( $local, 16, 3 ) ? substr( $local, 0, 16 ) : substr( $local, 0, 19 );
	}

	/**
	 * Tell whether the time in a field has seconds. The field needs to be told then; a browser refuses the value otherwise.
	 *
	 * @param string $time Time as the field takes it, such as "2026-05-01T08:00".
	 * @return bool
	 */
	private static function has_seconds( string $time ): bool {
		return 19 === strlen( $time );
	}

	/**
	 * Write a stored time the way the website writes dates, in the time zone of the event.
	 *
	 * @param string $utc  Stored time in UTC.
	 * @param string $zone Time zone of the event.
	 * @return string
	 */
	private static function shown_time( string $utc, string $zone ): string {
		$moment = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );
		if ( ! $moment || ! EventZone::is_known( $zone ) ) {
			return $utc . ' UTC';
		}
		$shown = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $moment->getTimestamp(), new \DateTimeZone( $zone ) );
		return false === $shown ? $utc . ' UTC' : $shown;
	}

	/**
	 * Texts of the notices.
	 *
	 * @return array<string, string>
	 */
	private static function notices(): array {
		return array(
			'saved'        => __( 'The settings were saved.', 'uop-core' ),
			'set_up'       => __( 'The event was set up.', 'uop-core' ),
			'date_added'   => __( 'The date was added.', 'uop-core' ),
			'date_changed' => __( 'The date was changed.', 'uop-core' ),
			'date_removed' => __( 'The date was removed.', 'uop-core' ),
			'denied'       => __( 'You are not allowed to change this. Nothing was changed.', 'uop-core' ),
			'unavailable'  => __( 'This event is not available.', 'uop-core' ),
			'stale'        => __( 'Somebody else changed the settings in the meantime. The page shows them as they are now. Check them and save again.', 'uop-core' ),
			'zone_fixed'   => __( 'The time zone cannot change while the event has dates. Nothing was changed.', 'uop-core' ),
			'zone'         => __( 'This time zone is not known. Nothing was changed.', 'uop-core' ),
			'form'         => __( 'This form is not available for events. Nothing was changed.', 'uop-core' ),
			'window'       => __( 'The registration has to close after it opens. Nothing was changed.', 'uop-core' ),
			'order'        => __( 'A date has to end after it begins. Nothing was changed.', 'uop-core' ),
			'time'         => __( 'Enter date and time completely. A time the clocks skip in this time zone is not possible. Nothing was changed.', 'uop-core' ),
			'range'        => __( 'Times have to lie between the years 2000 and 2199. Nothing was changed.', 'uop-core' ),
			'limit'        => __( 'The event has as many dates as it may have. Nothing was changed.', 'uop-core' ),
			'in_use'       => __( 'A registration names this date. It cannot be removed. Nothing was changed.', 'uop-core' ),
			'date_gone'    => __( 'This date does not exist any more. Nothing was changed.', 'uop-core' ),
			'invalid'      => __( 'The entry could not be read. Nothing was changed.', 'uop-core' ),
			'failed'       => __( 'Saving failed. Nothing was changed. Try again later.', 'uop-core' ),
		);
	}
}
