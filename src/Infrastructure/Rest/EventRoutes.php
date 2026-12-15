<?php
/**
 * REST addresses for the settings and the dates of an event.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Rest;

use InvalidArgumentException;
use UOP\Application\Event\EventPosts;
use UOP\Application\Event\EventService;
use UOP\Application\Policy\Actor;
use UOP\Application\Query\EventReadService;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Domain\Events\EventZone;
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\EventDirectory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An event and a date are addressed by their public ids, as every resource of the plugin is. WordPress knows
 * an event by the number of its post; one address names the public id of the event of a post. The
 * organization is looked up from the event and the time is read from the clock; neither comes from the request.
 *
 * Every address is hidden: who may not manage the event gets 404, as for an event that does not exist, is in
 * the trash or was never set up.
 */
final class EventRoutes {
	/**
	 * Public id in an address, in the one spelling the plugin writes.
	 */
	public const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

	/**
	 * Bind the services.
	 *
	 * @param EventDirectory   $directory Organization of an event.
	 * @param EventService     $events    Changes to events.
	 * @param EventReadService $reading   Reading events.
	 * @param EventPosts       $posts     What WordPress knows about the post.
	 * @param Clock            $clock     Time.
	 */
	public function __construct( private EventDirectory $directory, private EventService $events, private EventReadService $reading, private EventPosts $posts, private Clock $clock ) {}

	/**
	 * Describe the addresses.
	 *
	 * @return list<Endpoint>
	 */
	public function endpoints(): array {
		$event  = '/events/(?P<event>' . self::UUID . ')';
		$dates  = $event . '/occurrences';
		$date   = $dates . '/(?P<occurrence>' . self::UUID . ')';
		$may    = fn ( Actor $actor, array $parts ): bool => $this->may_manage( $actor, $this->find( (string) $parts['event'] ) );
		$one    = array(
			'event' => array(
				'type'        => 'string',
				'description' => 'Public id of the event.',
			),
		);
		$both   = $one + array(
			'occurrence' => array(
				'type'        => 'string',
				'description' => 'Public id of the date.',
			),
		);
		$moment = array(
			'type'        => 'string',
			'description' => 'Local time of the event with its offset, such as 2027-05-01T08:00:00+02:00.',
			'maxLength'   => 25,
		);
		$window = array(
			'start' => $moment,
			'end'   => $moment,
		);
		return array(
			new Endpoint(
				'GET',
				'/posts/(?P<post>[1-9][0-9]{0,15})/event',
				fn ( Actor $actor, array $parts ): bool => $this->may_manage( $actor, $this->of_post( (int) $parts['post'] ) ),
				fn ( Actor $actor, array $parts ): ?array => $this->named( $actor, (int) $parts['post'] ),
				true,
				array(
					'post' => array(
						'type'        => 'integer',
						'description' => 'Number of the post of the event, as WordPress knows it.',
					),
				)
			),
			new Endpoint( 'GET', $event . '/settings', $may, fn ( Actor $actor, array $parts ): ?array => $this->settings( $actor, $this->find( (string) $parts['event'] ) ), true, $one ),
			new Endpoint(
				'PATCH',
				$event . '/settings',
				$may,
				fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->change_settings( $actor, $this->find( (string) $parts['event'] ), $body ),
				true,
				$one,
				array(),
				array(
					'version'               => array(
						'type'        => 'integer',
						'description' => 'Version of the settings as last read.',
						'minimum'     => 0,
					),
					'timezone'              => array(
						'type'        => 'string',
						'description' => 'Name of the time zone, such as Europe/Berlin.',
						'maxLength'   => 64,
					),
					'registration_open_at'  => array( 'type' => array( 'string', 'null' ) ) + $moment,
					'registration_close_at' => array( 'type' => array( 'string', 'null' ) ) + $moment,
					'form'                  => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Public id of the form for registrations, or null for none.',
						'pattern'     => '^' . self::UUID . '$',
					),
				),
				array( 'version' ),
				200,
				// Here the form is named in the body; that it is not available says something about the content, not about the address.
				array( 'Form unavailable.' => array( 'unprocessable', 'form_unavailable' ) )
			),
			new Endpoint(
				'GET',
				$dates,
				$may,
				fn ( Actor $actor, array $parts, array $query ): ?array => $this->dates( $actor, $this->find( (string) $parts['event'] ), $query['after'] ?? null ),
				true,
				$one,
				array(
					'after' => array(
						'type'        => 'string',
						'description' => 'Public id of the last date of the page before.',
						'pattern'     => '^' . self::UUID . '$',
					),
				)
			),
			new Endpoint( 'POST', $dates, $may, fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->add_date( $actor, $this->find( (string) $parts['event'] ), $body ), true, $one, array(), $window, array( 'start', 'end' ), 201 ),
			new Endpoint( 'PATCH', $date, $may, fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->change_date( $actor, $this->find( (string) $parts['event'] ), (string) $parts['occurrence'], $body ), true, $both, array(), $window, array( 'start', 'end' ) ),
			new Endpoint( 'DELETE', $date, $may, fn ( Actor $actor, array $parts ): ?array => $this->remove_date( $actor, $this->find( (string) $parts['event'] ), (string) $parts['occurrence'] ), true, $both ),
		);
	}

	/**
	 * Find an event that can be managed at all: not one whose post is gone or in the trash.
	 *
	 * @param string $event Public id of the event.
	 * @return array{0: OrgScope, 1: int}|null Organization and post of the event.
	 */
	private function find( string $event ): ?array {
		$found = $this->directory->locate( PublicId::from_string( $event ) );
		return null !== $found && $this->posts->is_event( $found['post'] ) ? array( new OrgScope( $found['organization'] ), $found['post'] ) : null;
	}

	/**
	 * Find the event of a post, under the same conditions.
	 *
	 * @param int $post_id Post.
	 * @return array{0: OrgScope, 1: int}|null Organization and post of the event.
	 */
	private function of_post( int $post_id ): ?array {
		$organization = $this->posts->is_event( $post_id ) ? $this->directory->organization_of( $post_id ) : null;
		return null === $organization ? null : array( new OrgScope( $organization ), $post_id );
	}

	/**
	 * Tell whether the account may manage the event. No where there is none.
	 *
	 * @param Actor      $actor Account.
	 * @param array|null $event Organization and post of the event.
	 * @phpstan-param array{0: OrgScope, 1: int}|null $event
	 * @return bool
	 */
	private function may_manage( Actor $actor, ?array $event ): bool {
		return null !== $event && $this->reading->may_manage( $actor, $event[0], $event[1] );
	}

	/**
	 * Name the public id of the event of a post.
	 *
	 * @param Actor $actor   Account.
	 * @param int   $post_id Post.
	 * @return array<string, mixed>|null
	 */
	private function named( Actor $actor, int $post_id ): ?array {
		$settings = $this->settings( $actor, $this->of_post( $post_id ) );
		return null === $settings ? null : array(
			'public_id' => $settings['public_id'],
			'post'      => $post_id,
		);
	}

	/**
	 * Read the settings, with the number WordPress has for the event.
	 *
	 * @param Actor      $actor Account.
	 * @param array|null $event Organization and post of the event.
	 * @phpstan-param array{0: OrgScope, 1: int}|null $event
	 * @return array<string, mixed>|null
	 */
	private function settings( Actor $actor, ?array $event ): ?array {
		$settings = $event ? $this->reading->settings( $actor, $event[0], $event[1] ) : null;
		return null === $settings ? null : $settings + array( 'post' => $event[1] );
	}

	/**
	 * Change the settings named in the body; the others stay as they are.
	 *
	 * A registration period that stays is the same moment afterwards, also when the time zone changes.
	 *
	 * @param Actor                $actor Account.
	 * @param array|null           $event Organization and post of the event.
	 * @phpstan-param array{0: OrgScope, 1: int}|null $event
	 * @param array<string, mixed> $body  Checked body.
	 * @return array<string, mixed>|null The settings as they are afterwards.
	 * @throws InvalidArgumentException For a time zone nobody knows, and when a stored time that is to stay cannot be read.
	 */
	private function change_settings( Actor $actor, ?array $event, array $body ): ?array {
		$stored = $this->settings( $actor, $event );
		if ( ! $event || ! $stored ) {
			return null;
		}
		$zone = (string) ( $body['timezone'] ?? $stored['timezone'] );
		if ( ! EventZone::is_known( $zone ) ) {
			throw new InvalidArgumentException( 'Unknown time zone.' );
		}
		$settings = array( 'timezone' => $zone );
		foreach ( array( 'registration_open_at', 'registration_close_at' ) as $name ) {
			$settings[ $name ] = array_key_exists( $name, $body ) ? $body[ $name ] : ( null === $stored[ $name ] ? null : OccurrenceWindow::local( (string) $stored[ $name ], $zone ) );
			if ( null === $settings[ $name ] && null !== $stored[ $name ] && ! array_key_exists( $name, $body ) ) {
				// What is stored cannot be read as a time. It is not dropped without a word.
				throw new InvalidArgumentException( 'Invalid event settings.' );
			}
		}
		$settings['form'] = array_key_exists( 'form', $body ) ? $body['form'] : ( $stored['form']['public_id'] ?? null );
		$this->events->save_settings( $actor, $event[0], $event[1], (int) $body['version'], $settings, SqlTime::now( $this->clock ), CorrelationId::generate() );
		return $this->settings( $actor, $event );
	}

	/**
	 * List one page of the dates.
	 *
	 * @param Actor       $actor Account.
	 * @param array|null  $event Organization and post of the event.
	 * @phpstan-param array{0: OrgScope, 1: int}|null $event
	 * @param string|null $after Public id of the last date of the page before.
	 * @return array<string, mixed>|null
	 */
	private function dates( Actor $actor, ?array $event, ?string $after ): ?array {
		return $event ? $this->reading->occurrences( $actor, $event[0], $event[1], null === $after ? null : PublicId::from_string( $after ) ) : null;
	}

	/**
	 * Add a date, in the time zone of the event.
	 *
	 * @param Actor                $actor Account.
	 * @param array|null           $event Organization and post of the event.
	 * @phpstan-param array{0: OrgScope, 1: int}|null $event
	 * @param array<string, mixed> $body  Checked body.
	 * @return array<string, mixed>|null
	 */
	private function add_date( Actor $actor, ?array $event, array $body ): ?array {
		$stored = $this->settings( $actor, $event );
		if ( ! $event || ! $stored ) {
			return null;
		}
		$window = new OccurrenceWindow( (string) $body['start'], (string) $body['end'], (string) $stored['timezone'] );
		return array( 'public_id' => $this->events->add_occurrence( $actor, $event[0], $event[1], $window, SqlTime::now( $this->clock ), CorrelationId::generate() )->to_string() );
	}

	/**
	 * Move a date.
	 *
	 * @param Actor                $actor      Account.
	 * @param array|null           $event      Organization and post of the event.
	 * @phpstan-param array{0: OrgScope, 1: int}|null $event
	 * @param string               $occurrence Public id of the date.
	 * @param array<string, mixed> $body       Checked body.
	 * @return array<string, mixed>|null
	 */
	private function change_date( Actor $actor, ?array $event, string $occurrence, array $body ): ?array {
		$stored = $this->settings( $actor, $event );
		if ( ! $event || ! $stored ) {
			return null;
		}
		$window  = new OccurrenceWindow( (string) $body['start'], (string) $body['end'], (string) $stored['timezone'] );
		$changed = $this->events->reschedule_occurrence( $actor, $event[0], $event[1], PublicId::from_string( $occurrence ), $window, SqlTime::now( $this->clock ), CorrelationId::generate() );
		return array(
			'public_id' => $occurrence,
			'changed'   => $changed,
		);
	}

	/**
	 * Remove a date nobody registered for.
	 *
	 * @param Actor      $actor      Account.
	 * @param array|null $event      Organization and post of the event.
	 * @phpstan-param array{0: OrgScope, 1: int}|null $event
	 * @param string     $occurrence Public id of the date.
	 * @return array<string, mixed>|null
	 */
	private function remove_date( Actor $actor, ?array $event, string $occurrence ): ?array {
		if ( ! $event ) {
			return null;
		}
		$this->events->remove_occurrence( $actor, $event[0], $event[1], PublicId::from_string( $occurrence ), CorrelationId::generate() );
		return array(
			'public_id' => $occurrence,
			'removed'   => true,
		);
	}
}
