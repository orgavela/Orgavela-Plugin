<?php
/**
 * Setting up events: organization, time zone, registration window, form and dates.
 *
 * @package UOP
 */

namespace UOP\Application\Event;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\ConflictException;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\TransactionManager;
use UOP\Domain\Events\EventZone;
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\EventRepository;
use UOP\Infrastructure\Database\FormRepository;
use UOP\Infrastructure\Database\OccurrenceRepository;
use UOP\Infrastructure\Database\OutboxRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The text of an event is a WordPress post; how the event is run is stored by this service.
 *
 * A new event is set up by who manages events for the whole organization. After that the event is
 * managed by the same accounts and by who is responsible for this one event (ADR 315 no. 7).
 * Who may not gets one and the same refusal, whatever the request names (ADR 315 no. 13).
 *
 * There are no repeating dates, and nobody registers here; registrations come with version 0.4.0.
 */
final class EventService {
	/**
	 * Bind persistence, the permission check and the transaction.
	 *
	 * @param EventRepository      $events      Settings of events.
	 * @param OccurrenceRepository $occurrences Dates of events.
	 * @param FormRepository       $forms       Forms, for the form of an event.
	 * @param EventPosts           $posts       WordPress posts of events.
	 * @param PolicyService        $policy      Permission check.
	 * @param TransactionManager   $tx          Transaction boundary.
	 * @param AuditWriter          $audit       Audit log.
	 * @param OutboxRepository     $outbox      Events stored with the change.
	 */
	public function __construct(
		private EventRepository $events,
		private OccurrenceRepository $occurrences,
		private FormRepository $forms,
		private EventPosts $posts,
		private PolicyService $policy,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox
	) {}

	/**
	 * Make an existing event post an event of the organization.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param int           $post_id     Post of the event.
	 * @param string        $zone        Current name of the time zone, such as "Europe/Berlin".
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return PublicId Public id of the event.
	 * @throws AccessDeniedException    When the account may not manage the events of the organization.
	 * @throws ConflictException        When the post is set up already.
	 * @throws InvalidArgumentException For an unknown time zone.
	 * @throws RuntimeException         When the post is no event.
	 */
	public function configure( Actor $actor, OrgScope $scope, int $post_id, string $zone, string $utc_now, CorrelationId $correlation ): PublicId {
		$this->authorize_organization( $actor, $scope );
		$this->require_post_and_zone( $post_id, $zone );
		$uuid = PublicId::generate();
		$this->tx->run(
			function () use ( $actor, $scope, $post_id, $zone, $utc_now, $correlation, $uuid ): void {
				$this->authorize_organization( $actor, $scope );
				if ( ! $this->events->create( $scope, $uuid, $post_id, $zone, $utc_now ) ) {
					throw new ConflictException( 'The event is set up already.' );
				}
				$domain_object = new PolicyObject( $scope->id, 'event', $post_id, null, $post_id );
				$event         = PublicId::generate();
				$this->audit->append( $scope, $actor, 'event.configured', $domain_object, 'success', $correlation, $event );
				$this->outbox->append( $scope, $event, 'event', $post_id, 'event.configured', $correlation, array( 'public_id' => $uuid->to_string() ) );
			}
		);
		return $uuid;
	}

	/**
	 * Replace time zone, registration window and form of an event.
	 *
	 * The settings are given as a whole. A time is a moment with its offset ("2026-05-01T08:00:00+02:00")
	 * or null; the form is named by its public id or null.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param int           $post_id     Post of the event.
	 * @param int           $expected    Version of the settings the author last saw.
	 * @param array         $settings    Settings.
	 * @phpstan-param array{timezone: string, registration_open_at: ?string, registration_close_at: ?string, form: ?string} $settings
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @throws AccessDeniedException    When the account may not manage the event.
	 * @throws ConflictException        When the settings were changed in the meantime.
	 * @throws InvalidArgumentException For invalid settings.
	 * @return bool False when the settings are as given already: then nothing is saved and the version stays.
	 * @throws RuntimeException         When the event is not available.
	 */
	public function save_settings( Actor $actor, OrgScope $scope, int $post_id, int $expected, array $settings, string $utc_now, CorrelationId $correlation ): bool {
		$this->authorize_event( $actor, $scope, $this->events->find( $scope, $post_id ) );
		list( $zone, $open_at, $close_at, $form_id ) = self::read_settings( $settings );
		return $this->tx->run(
			function () use ( $actor, $scope, $post_id, $expected, $zone, $open_at, $close_at, $form_id, $utc_now, $correlation ): bool {
				$row           = $this->events->lock( $scope, $post_id );
				$domain_object = $this->authorize_event( $actor, $scope, $row );
				if ( (int) $row['version'] !== $expected ) {
					// Before anything is said about the content: who worked from an old state reads the new one first.
					throw new ConflictException( 'Stale event settings version.' );
				}
				if ( $zone !== $row['timezone'] ) {
					// A date carries the time zone it was entered in. Changing the zone under existing dates would move none of them and mislead about all.
					if ( ! EventZone::is_current( $zone ) ) {
						throw new InvalidArgumentException( 'Unknown time zone.' );
					}
					if ( $this->occurrences->count( $scope, $post_id ) > 0 ) {
						throw new ConflictException( 'The time zone cannot change while the event has dates.' );
					}
				}
				$form = null === $form_id ? null : $this->forms->find( $scope, $form_id );
				if ( ( $form ? (int) $form['id'] : 0 ) !== (int) $row['default_form_id'] || ( null !== $form_id && ! $form ) ) {
					// Forms belong to the organization as a whole (ADR 315 no. 14). Who is responsible for this one
					// event keeps its form as it is; choosing another one takes the right to manage forms.
					if ( ! $this->policy->can( $actor, 'form.manage', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed ) {
						throw new AccessDeniedException( 'Event access denied.' );
					}
					if ( null !== $form_id && ( ! $form || null !== $form['archived_at'] || 'event' !== $form['context'] ) ) {
						throw new RuntimeException( 'Form unavailable.' );
					}
				}
				if ( $zone === $row['timezone'] && $open_at === $row['registration_open_at'] && $close_at === $row['registration_close_at'] && ( $form ? (int) $form['id'] : 0 ) === (int) $row['default_form_id'] ) {
					// Nothing changes: no new version, and no entry that says something was saved.
					return false;
				}
				if ( ! $this->events->save( $scope, $post_id, $expected, $zone, $open_at, $close_at, $form ? (int) $form['id'] : null, $utc_now ) ) {
					throw new ConflictException( 'Stale event settings version.' );
				}
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'event.settings_saved', $domain_object, 'success', $correlation, $event, array( 'version' => $expected + 1 ) );
				$this->outbox->append( $scope, $event, 'event', $post_id, 'event.settings_saved', $correlation, array( 'public_id' => PublicId::from_binary( (string) $row['public_id'] )->to_string() ) );
				return true;
			}
		);
	}

	/**
	 * Add a date to an event.
	 *
	 * @param Actor            $actor       Acting account.
	 * @param OrgScope         $scope       Organization.
	 * @param int              $post_id     Post of the event.
	 * @param OccurrenceWindow $window      Start and end, in the time zone of the event.
	 * @param string           $utc_now     UTC timestamp.
	 * @param CorrelationId    $correlation Trace of the request.
	 * @return PublicId Public id of the new date.
	 * @throws AccessDeniedException    When the account may not manage the event.
	 * @throws ConflictException        When the event has as many dates as it may have.
	 * @throws InvalidArgumentException When the date is not in the time zone of the event.
	 * @throws RuntimeException         When the event is not available.
	 */
	public function add_occurrence( Actor $actor, OrgScope $scope, int $post_id, OccurrenceWindow $window, string $utc_now, CorrelationId $correlation ): PublicId {
		$this->authorize_event( $actor, $scope, $this->events->find( $scope, $post_id ) );
		$uuid = PublicId::generate();
		$this->tx->run(
			function () use ( $actor, $scope, $post_id, $window, $utc_now, $correlation, $uuid ): void {
				$row           = $this->events->lock( $scope, $post_id );
				$domain_object = $this->authorize_event( $actor, $scope, $row );
				if ( $row['timezone'] !== $window->zone ) {
					throw new InvalidArgumentException( 'The date is not in the time zone of the event.' );
				}
				if ( $this->occurrences->count( $scope, $post_id ) >= OccurrenceRepository::MAX_PER_EVENT ) {
					throw new ConflictException( 'The event has as many dates as it may have.' );
				}
				$this->occurrences->create( $scope, $uuid, $post_id, $window, $utc_now );
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'event.occurrence_created', $domain_object, 'success', $correlation, $event );
				$this->outbox->append( $scope, $event, 'event', $post_id, 'event.occurrence_created', $correlation, array( 'public_id' => $uuid->to_string() ) );
			}
		);
		return $uuid;
	}

	/**
	 * Move a planned date of an event. Giving the times it already has changes nothing.
	 *
	 * @param Actor            $actor       Acting account.
	 * @param OrgScope         $scope       Organization.
	 * @param int              $post_id     Post of the event.
	 * @param PublicId         $occurrence  Public id of the date.
	 * @param OccurrenceWindow $window      New start and end, in the time zone of the event.
	 * @param string           $utc_now     UTC timestamp.
	 * @param CorrelationId    $correlation Trace of the request.
	 * @return bool True when the date was moved.
	 * @throws AccessDeniedException    When the account may not manage the event.
	 * @throws InvalidArgumentException When the date is not in the time zone of the event.
	 * @throws RuntimeException         When the event or the date is not available.
	 */
	public function reschedule_occurrence( Actor $actor, OrgScope $scope, int $post_id, PublicId $occurrence, OccurrenceWindow $window, string $utc_now, CorrelationId $correlation ): bool {
		$this->authorize_event( $actor, $scope, $this->events->find( $scope, $post_id ) );
		return $this->tx->run(
			function () use ( $actor, $scope, $post_id, $occurrence, $window, $utc_now, $correlation ): bool {
				// Always the event first, then the date: two requests never wait for each other.
				$row           = $this->events->lock( $scope, $post_id );
				$domain_object = $this->authorize_event( $actor, $scope, $row );
				$date          = $this->occurrences->lock( $scope, $occurrence );
				if ( ! $date || (int) $date['event_post_id'] !== $post_id || 'scheduled' !== $date['status'] ) {
					throw new RuntimeException( 'Date unavailable.' );
				}
				if ( $row['timezone'] !== $window->zone || $date['timezone'] !== $window->zone ) {
					throw new InvalidArgumentException( 'The date is not in the time zone of the event.' );
				}
				if ( $date['start_at'] === $window->start_utc() && $date['end_at'] === $window->end_utc() ) {
					return false;
				}
				if ( ! $this->occurrences->reschedule( $scope, $occurrence, $window, $utc_now ) ) {
					throw new RuntimeException( 'Date unavailable.' );
				}
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'event.occurrence_rescheduled', $domain_object, 'success', $correlation, $event );
				$this->outbox->append( $scope, $event, 'event', $post_id, 'event.occurrence_rescheduled', $correlation, array( 'public_id' => $occurrence->to_string() ) );
				return true;
			}
		);
	}

	/**
	 * Delete a date nobody registered for.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param int           $post_id     Post of the event.
	 * @param PublicId      $occurrence  Public id of the date.
	 * @param CorrelationId $correlation Trace of the request.
	 * @throws AccessDeniedException When the account may not manage the event.
	 * @throws ConflictException     When a registration names the date.
	 * @throws RuntimeException      When the event or the date is not available.
	 */
	public function remove_occurrence( Actor $actor, OrgScope $scope, int $post_id, PublicId $occurrence, CorrelationId $correlation ): void {
		$this->authorize_event( $actor, $scope, $this->events->find( $scope, $post_id ) );
		$this->tx->run(
			function () use ( $actor, $scope, $post_id, $occurrence, $correlation ): void {
				$row           = $this->events->lock( $scope, $post_id );
				$domain_object = $this->authorize_event( $actor, $scope, $row );
				$date          = $this->occurrences->lock( $scope, $occurrence );
				if ( ! $date || (int) $date['event_post_id'] !== $post_id ) {
					throw new RuntimeException( 'Date unavailable.' );
				}
				if ( $this->occurrences->in_use( $scope, (int) $date['id'] ) ) {
					throw new ConflictException( 'A registration names this date.' );
				}
				$this->occurrences->remove( $scope, $occurrence );
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'event.occurrence_removed', $domain_object, 'success', $correlation, $event );
				$this->outbox->append( $scope, $event, 'event', $post_id, 'event.occurrence_removed', $correlation, array( 'public_id' => $occurrence->to_string() ) );
			}
		);
	}

	/**
	 * Tell whether WordPress may move the post of an event to the trash or delete it.
	 *
	 * A post that is no event of any organization is not the business of this service. An event somebody
	 * registered for is kept, whatever became of the registration: the registration, its history and the
	 * places it held name the event.
	 *
	 * @param OrgScope $scope   Organization of the event.
	 * @param int      $post_id Post of the event.
	 * @return bool
	 */
	public function may_be_deleted( OrgScope $scope, int $post_id ): bool {
		return ! $this->events->has_registrations( $scope, $post_id );
	}

	/**
	 * Take away what is stored for an event whose post WordPress is deleting for good.
	 *
	 * Called by the plugin when WordPress deletes the post, after may_be_deleted() said yes. This method
	 * decides nothing about who may: WordPress has asked that for the post already, and the answer came
	 * from EventPostType. The account is only written to the log; it is the one WordPress acts for, or
	 * zero when a background run empties the trash.
	 *
	 * @param OrgScope      $scope       Organization of the event.
	 * @param int           $post_id     Post of the event.
	 * @param int           $account     Account for the log, zero for none.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @throws ConflictException When somebody registered for the event.
	 */
	public function forget( OrgScope $scope, int $post_id, int $account, string $utc_now, CorrelationId $correlation ): void {
		$actor = new Actor( max( 0, $account ) );
		$this->tx->run(
			function () use ( $actor, $scope, $post_id, $utc_now, $correlation ): void {
				$row = $this->events->lock( $scope, $post_id );
				if ( ! $row ) {
					return;
				}
				if ( $this->events->has_registrations( $scope, $post_id ) ) {
					throw new ConflictException( 'Somebody registered for this event.' );
				}
				// Written before the rows go: the log names the event by the number of its post.
				$this->audit->append( $scope, $actor, 'event.removed', new PolicyObject( $scope->id, 'event', $post_id, null, $post_id ), 'success', $correlation );
				$this->events->remove( $scope, $post_id, $utc_now );
			}
		);
	}

	/**
	 * Check the post and the time zone of an event that is being set up.
	 *
	 * @param int    $post_id Post of the event.
	 * @param string $zone    Name of the time zone.
	 * @throws InvalidArgumentException For an unknown time zone.
	 * @throws RuntimeException         When the post is no event.
	 */
	private function require_post_and_zone( int $post_id, string $zone ): void {
		if ( ! EventZone::is_current( $zone ) ) {
			throw new InvalidArgumentException( 'Unknown time zone.' );
		}
		if ( $post_id < 1 || ! $this->posts->is_event( $post_id ) ) {
			throw new RuntimeException( 'Event post unavailable.' );
		}
	}

	/**
	 * Check the shape of the settings as given and bring the times into the stored form.
	 *
	 * @param array<array-key, mixed> $settings Settings as given.
	 * @return array{0: string, 1: ?string, 2: ?string, 3: ?PublicId} Time zone, start and end of the registration in UTC, form.
	 * @throws InvalidArgumentException For anything but the four known settings in their form.
	 */
	private static function read_settings( array $settings ): array {
		$known = array( 'timezone', 'registration_open_at', 'registration_close_at', 'form' );
		if ( array_diff( array_keys( $settings ), $known ) || array_diff( $known, array_keys( $settings ) ) || ! is_string( $settings['timezone'] )
			|| ( null !== $settings['form'] && ! is_string( $settings['form'] ) ) ) {
			throw new InvalidArgumentException( 'Invalid event settings.' );
		}
		if ( ! EventZone::is_known( $settings['timezone'] ) ) {
			throw new InvalidArgumentException( 'Unknown time zone.' );
		}
		$open_at  = self::moment( $settings['registration_open_at'], $settings['timezone'] );
		$close_at = self::moment( $settings['registration_close_at'], $settings['timezone'] );
		if ( null !== $open_at && null !== $close_at && $close_at <= $open_at ) {
			throw new InvalidArgumentException( 'The registration has to close after it opens.' );
		}
		return array( $settings['timezone'], $open_at, $close_at, null === $settings['form'] ? null : PublicId::from_string( $settings['form'] ) );
	}

	/**
	 * Read a moment given as local time of the event with its offset and write it as stored: UTC, without offset.
	 *
	 * The same check as for a date: the time has to exist in the time zone with exactly this offset.
	 *
	 * @param mixed  $input Moment such as "2026-05-01T08:00:00+02:00", or null.
	 * @param string $zone  Name of the time zone of the event.
	 * @return string|null
	 * @throws InvalidArgumentException For anything else.
	 */
	private static function moment( mixed $input, string $zone ): ?string {
		if ( null === $input ) {
			return null;
		}
		if ( ! is_string( $input ) ) {
			throw new InvalidArgumentException( 'A local time with its offset is required.' );
		}
		return OccurrenceWindow::instant( $input, $zone );
	}

	/**
	 * Refuse who may not manage the events of the organization as a whole.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @throws AccessDeniedException When the account may not.
	 */
	private function authorize_organization( Actor $actor, OrgScope $scope ): void {
		if ( ! $this->policy->can( $actor, 'event.manage', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed ) {
			throw new AccessDeniedException( 'Event access denied.' );
		}
	}

	/**
	 * Refuse who may not manage an event, with the same answer whether the event exists or not.
	 *
	 * @param Actor      $actor Acting account.
	 * @param OrgScope   $scope Organization.
	 * @param array|null $row   The event as stored in the organization, or null when there is none.
	 * @phpstan-param array<string, mixed>|null $row
	 * @phpstan-assert !null $row
	 * @return PolicyObject The event.
	 * @throws AccessDeniedException When the account may not manage the event.
	 * @throws RuntimeException      When the account manages the events of the organization and this one does not exist or is not active.
	 */
	private function authorize_event( Actor $actor, OrgScope $scope, ?array $row ): PolicyObject {
		if ( ! $row || 'active' !== $row['status'] ) {
			$this->authorize_organization( $actor, $scope );
			throw new RuntimeException( 'Event unavailable.' );
		}
		$post_id       = (int) $row['event_post_id'];
		$domain_object = new PolicyObject( $scope->id, 'event', $post_id, null, $post_id );
		if ( ! $this->policy->can( $actor, 'event.manage', $domain_object )->allowed ) {
			throw new AccessDeniedException( 'Event access denied.' );
		}
		return $domain_object;
	}
}
