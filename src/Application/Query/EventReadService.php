<?php
/**
 * Reading the settings and the dates of an event.
 *
 * @package UOP
 */

namespace UOP\Application\Query;

use InvalidArgumentException;
use UOP\Application\AccessDeniedException;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\PublicId;
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\EventRepository;
use UOP\Infrastructure\Database\FormRepository;
use UOP\Infrastructure\Database\OccurrenceRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * For who manages the event. What visitors read of an event is its post and is shown by WordPress.
 *
 * Who may not manage the event gets one and the same refusal, whether the event exists or not.
 */
final class EventReadService {
	/**
	 * Dates on one page.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Bind persistence and the permission check.
	 *
	 * @param EventRepository      $events      Settings of events.
	 * @param OccurrenceRepository $occurrences Dates of events.
	 * @param FormRepository       $forms       Forms, for the form of an event.
	 * @param PolicyService        $policy      Permission check.
	 */
	public function __construct( private EventRepository $events, private OccurrenceRepository $occurrences, private FormRepository $forms, private PolicyService $policy ) {}

	/**
	 * Tell whether the account may manage the event, or, where the organization has no such event, its events.
	 *
	 * For an entrance that has to decide before it asks for anything (ADR 318). The services decide again.
	 *
	 * @param Actor    $actor   Acting account.
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @return bool
	 */
	public function may_manage( Actor $actor, OrgScope $scope, int $post_id ): bool {
		try {
			$this->authorize( $actor, $scope, $post_id );
		} catch ( AccessDeniedException ) {
			return false;
		}
		return true;
	}

	/**
	 * Read the settings of an event.
	 *
	 * Times come back twice: as stored in UTC and as the local time of the event with its offset.
	 *
	 * @param Actor    $actor   Acting account.
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @return array{public_id:string,status:string,timezone:string,version:int,registration_open_at:?string,registration_open_local:?string,registration_close_at:?string,registration_close_local:?string,form:?array{public_id:string,title:string,archived:bool}}|null Null when the organization has no such event.
	 * @throws AccessDeniedException When the account may not manage the event.
	 */
	public function settings( Actor $actor, OrgScope $scope, int $post_id ): ?array {
		$row = $this->authorize( $actor, $scope, $post_id );
		if ( ! $row ) {
			return null;
		}
		$zone = (string) $row['timezone'];
		$form = null;
		if ( null !== $row['default_form_id'] ) {
			$stored = $this->forms->by_internal_id( $scope, (int) $row['default_form_id'] );
			if ( $stored ) {
				$form = array(
					'public_id' => PublicId::from_binary( (string) $stored['public_id'] )->to_string(),
					'title'     => (string) $stored['title'],
					'archived'  => null !== $stored['archived_at'],
				);
			}
		}
		$open  = null === $row['registration_open_at'] ? null : (string) $row['registration_open_at'];
		$close = null === $row['registration_close_at'] ? null : (string) $row['registration_close_at'];
		return array(
			'public_id'                => PublicId::from_binary( (string) $row['public_id'] )->to_string(),
			'status'                   => (string) $row['status'],
			'timezone'                 => $zone,
			'version'                  => (int) $row['version'],
			'registration_open_at'     => $open,
			'registration_open_local'  => null === $open ? null : OccurrenceWindow::local( $open, $zone ),
			'registration_close_at'    => $close,
			'registration_close_local' => null === $close ? null : OccurrenceWindow::local( $close, $zone ),
			'form'                     => $form,
		);
	}

	/**
	 * List one page of the dates of an event, earliest first.
	 *
	 * @param Actor         $actor   Acting account.
	 * @param OrgScope      $scope   Organization.
	 * @param int           $post_id Post of the event.
	 * @param PublicId|null $after   Last date of the page before; null starts.
	 * @return array{items:list<array{public_id:string,start_at:string,end_at:string,start_local:?string,end_local:?string,timezone:string,status:string}>,next_cursor:?string}|null Null when the organization has no such event.
	 * @throws AccessDeniedException    When the account may not manage the event.
	 * @throws InvalidArgumentException When the date to continue after is not one of this event.
	 */
	public function occurrences( Actor $actor, OrgScope $scope, int $post_id, ?PublicId $after = null ): ?array {
		if ( ! $this->authorize( $actor, $scope, $post_id ) ) {
			return null;
		}
		$cursor = null === $after ? null : $this->occurrences->find( $scope, $after );
		// One row more than the page shows whether another page follows.
		$rows  = null === $after
			? $this->occurrences->page( $scope, $post_id, null, 0, self::PAGE_SIZE + 1 )
			: $this->occurrences->page( $scope, $cursor && (int) $cursor['event_post_id'] === $post_id ? $post_id : 0, (string) ( $cursor['start_at'] ?? '' ), (int) ( $cursor['id'] ?? 0 ), self::PAGE_SIZE + 1 );
		$items = array();
		foreach ( array_slice( $rows, 0, self::PAGE_SIZE ) as $row ) {
			$items[] = array(
				'public_id'   => PublicId::from_binary( (string) $row['public_id'] )->to_string(),
				'start_at'    => (string) $row['start_at'],
				'end_at'      => (string) $row['end_at'],
				'start_local' => OccurrenceWindow::local( (string) $row['start_at'], (string) $row['timezone'] ),
				'end_local'   => OccurrenceWindow::local( (string) $row['end_at'], (string) $row['timezone'] ),
				'timezone'    => (string) $row['timezone'],
				'status'      => (string) $row['status'],
			);
		}
		return array(
			'items'       => $items,
			'next_cursor' => count( $rows ) > self::PAGE_SIZE && $items ? $items[ count( $items ) - 1 ]['public_id'] : null,
		);
	}

	/**
	 * Refuse who may not manage the event, with the same answer whether the event exists or not.
	 *
	 * @param Actor    $actor   Acting account.
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @return array<string, mixed>|null The event as stored, or null when the account manages the events of the organization and this one does not exist.
	 * @throws AccessDeniedException When the account may not.
	 */
	private function authorize( Actor $actor, OrgScope $scope, int $post_id ): ?array {
		$row           = $this->events->find( $scope, $post_id );
		$domain_object = $row ? new PolicyObject( $scope->id, 'event', $post_id, null, $post_id ) : new PolicyObject( $scope->id, 'organization', $scope->id );
		if ( ! $this->policy->can( $actor, 'event.manage', $domain_object )->allowed ) {
			throw new AccessDeniedException( 'Event access denied.' );
		}
		return $row;
	}
}
