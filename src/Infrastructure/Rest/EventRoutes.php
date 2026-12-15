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
 * An event is addressed by the number of its post, the same number WordPress uses for the text of the event
 * at /wp/v2. A date is addressed by its public id. The organization is looked up from the event and the time
 * is read from the clock; neither comes from the request.
 *
 * Every address is hidden: who may not manage the event gets 404, as for an event that does not exist, is in
 * the trash or was never set up.
 */
final class EventRoutes {
	/**
	 * Number of a post in an address.
	 */
	private const POST = '(?P<post>[1-9][0-9]{0,15})';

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
		$event  = '/events/' . self::POST;
		$dates  = $event . '/occurrences';
		$date   = $dates . '/(?P<occurrence>' . self::UUID . ')';
		$may    = fn ( Actor $actor, array $parts ): bool => $this->may_manage( $actor, (int) $parts['post'] );
		$post   = array(
			'post' => array(
				'type'        => 'integer',
				'description' => 'Number of the post of the event.',
			),
		);
		$both   = $post + array(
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
			new Endpoint( 'GET', $event . '/settings', $may, fn ( Actor $actor, array $parts ): ?array => $this->settings( $actor, (int) $parts['post'] ), true, $post ),
			new Endpoint(
				'PATCH',
				$event . '/settings',
				$may,
				fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->change_settings( $actor, (int) $parts['post'], $body ),
				true,
				$post,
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
						'maxLength'   => 36,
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
				fn ( Actor $actor, array $parts, array $query ): ?array => $this->dates( $actor, (int) $parts['post'], $query['after'] ?? null ),
				true,
				$post,
				array(
					'after' => array(
						'type'        => 'string',
						'description' => 'Public id of the last date of the page before.',
						'pattern'     => '^' . self::UUID . '$',
					),
				)
			),
			new Endpoint( 'POST', $dates, $may, fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->add_date( $actor, (int) $parts['post'], $body ), true, $post, array(), $window, array( 'start', 'end' ), 201 ),
			new Endpoint( 'PATCH', $date, $may, fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->change_date( $actor, (int) $parts['post'], (string) $parts['occurrence'], $body ), true, $both, array(), $window, array( 'start', 'end' ) ),
			new Endpoint( 'DELETE', $date, $may, fn ( Actor $actor, array $parts ): ?array => $this->remove_date( $actor, (int) $parts['post'], (string) $parts['occurrence'] ), true, $both ),
		);
	}

	/**
	 * Tell whether the account may manage the event. No for a post that is no event, is in the trash or has no settings.
	 *
	 * @param Actor $actor   Account.
	 * @param int   $post_id Post.
	 * @return bool
	 */
	private function may_manage( Actor $actor, int $post_id ): bool {
		$scope = $this->scope( $post_id );
		return null !== $scope && $this->reading->may_manage( $actor, $scope, $post_id );
	}

	/**
	 * Look up the organization of an event that can be managed at all.
	 *
	 * @param int $post_id Post.
	 * @return OrgScope|null
	 */
	private function scope( int $post_id ): ?OrgScope {
		if ( ! $this->posts->is_event( $post_id ) ) {
			return null;
		}
		$organization = $this->directory->organization_of( $post_id );
		return null === $organization ? null : new OrgScope( $organization );
	}

	/**
	 * Read the settings.
	 *
	 * @param Actor $actor   Account.
	 * @param int   $post_id Post.
	 * @return array<string, mixed>|null
	 */
	private function settings( Actor $actor, int $post_id ): ?array {
		$scope = $this->scope( $post_id );
		return $scope ? $this->reading->settings( $actor, $scope, $post_id ) : null;
	}

	/**
	 * Change the settings named in the body; the others stay as they are.
	 *
	 * A registration period that stays is the same moment afterwards, also when the time zone changes.
	 *
	 * @param Actor                $actor   Account.
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $body    Checked body.
	 * @return array<string, mixed>|null The settings as they are afterwards.
	 * @throws InvalidArgumentException For a time zone nobody knows, and when a stored time that is to stay cannot be read.
	 */
	private function change_settings( Actor $actor, int $post_id, array $body ): ?array {
		$scope  = $this->scope( $post_id );
		$stored = $scope ? $this->reading->settings( $actor, $scope, $post_id ) : null;
		if ( ! $scope || ! $stored ) {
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
		$this->events->save_settings( $actor, $scope, $post_id, (int) $body['version'], $settings, SqlTime::now( $this->clock ), CorrelationId::generate() );
		return $this->reading->settings( $actor, $scope, $post_id );
	}

	/**
	 * List one page of the dates.
	 *
	 * @param Actor       $actor   Account.
	 * @param int         $post_id Post.
	 * @param string|null $after   Public id of the last date of the page before.
	 * @return array<string, mixed>|null
	 */
	private function dates( Actor $actor, int $post_id, ?string $after ): ?array {
		$scope = $this->scope( $post_id );
		return $scope ? $this->reading->occurrences( $actor, $scope, $post_id, null === $after ? null : PublicId::from_string( $after ) ) : null;
	}

	/**
	 * Add a date, in the time zone of the event.
	 *
	 * @param Actor                $actor   Account.
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $body    Checked body.
	 * @return array<string, mixed>|null
	 */
	private function add_date( Actor $actor, int $post_id, array $body ): ?array {
		$scope  = $this->scope( $post_id );
		$stored = $scope ? $this->reading->settings( $actor, $scope, $post_id ) : null;
		if ( ! $scope || ! $stored ) {
			return null;
		}
		$window = new OccurrenceWindow( (string) $body['start'], (string) $body['end'], (string) $stored['timezone'] );
		return array( 'public_id' => $this->events->add_occurrence( $actor, $scope, $post_id, $window, SqlTime::now( $this->clock ), CorrelationId::generate() )->to_string() );
	}

	/**
	 * Move a date.
	 *
	 * @param Actor                $actor      Account.
	 * @param int                  $post_id    Post.
	 * @param string               $occurrence Public id of the date.
	 * @param array<string, mixed> $body       Checked body.
	 * @return array<string, mixed>|null
	 */
	private function change_date( Actor $actor, int $post_id, string $occurrence, array $body ): ?array {
		$scope  = $this->scope( $post_id );
		$stored = $scope ? $this->reading->settings( $actor, $scope, $post_id ) : null;
		if ( ! $scope || ! $stored ) {
			return null;
		}
		$window  = new OccurrenceWindow( (string) $body['start'], (string) $body['end'], (string) $stored['timezone'] );
		$changed = $this->events->reschedule_occurrence( $actor, $scope, $post_id, PublicId::from_string( $occurrence ), $window, SqlTime::now( $this->clock ), CorrelationId::generate() );
		return array(
			'public_id' => $occurrence,
			'changed'   => $changed,
		);
	}

	/**
	 * Remove a date nobody registered for.
	 *
	 * @param Actor  $actor      Account.
	 * @param int    $post_id    Post.
	 * @param string $occurrence Public id of the date.
	 * @return array<string, mixed>|null
	 */
	private function remove_date( Actor $actor, int $post_id, string $occurrence ): ?array {
		$scope = $this->scope( $post_id );
		if ( ! $scope ) {
			return null;
		}
		$this->events->remove_occurrence( $actor, $scope, $post_id, PublicId::from_string( $occurrence ), CorrelationId::generate() );
		return array(
			'public_id' => $occurrence,
			'removed'   => true,
		);
	}
}
