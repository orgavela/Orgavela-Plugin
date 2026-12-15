<?php
/**
 * The errors of the REST addresses of the plugin: one family of codes, one meaning per status.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Rest;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use UOP\Application\AccessDeniedException;
use UOP\Application\ConflictException;
use UOP\Infrastructure\Database\DatabaseException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Knows nothing of WordPress, so that the contract can be checked on its own (ADR 318).
 *
 * A refusal of a service becomes a kind of error and, where a caller can do something about it, a reason.
 * The text of a refusal is never sent: what leaves the website is the code, a fixed sentence and the reason.
 */
final class ErrorContract {
	/**
	 * Kind of error with its HTTP status and its code.
	 *
	 * @var array<string, array{0: int, 1: string}>
	 */
	public const KINDS = array(
		'invalid_request' => array( 400, 'uop_invalid_request' ),
		'unauthenticated' => array( 401, 'uop_unauthenticated' ),
		'forbidden'       => array( 403, 'uop_forbidden' ),
		'not_found'       => array( 404, 'uop_not_found' ),
		'conflict'        => array( 409, 'uop_conflict' ),
		'unprocessable'   => array( 422, 'uop_unprocessable' ),
		'rate_limited'    => array( 429, 'uop_rate_limited' ),
		'internal'        => array( 500, 'uop_internal' ),
		'unavailable'     => array( 503, 'uop_unavailable' ),
	);

	/**
	 * What a refusal of the services means for a caller: kind of error and reason.
	 *
	 * Every refusal the served services can give stands here; a test compares the list with the code.
	 *
	 * @var array<string, array{0: string, 1: ?string}>
	 */
	public const REFUSALS = array(
		// Events.
		'Event unavailable.'                               => array( 'not_found', null ),
		'Event post unavailable.'                          => array( 'not_found', null ),
		'Date unavailable.'                                => array( 'not_found', null ),
		'The event is set up already.'                     => array( 'conflict', 'already_set_up' ),
		'Stale event settings version.'                    => array( 'conflict', 'stale_version' ),
		'The time zone cannot change while the event has dates.' => array( 'conflict', 'timezone_has_dates' ),
		'The event has as many dates as it may have.'      => array( 'conflict', 'date_limit' ),
		'A registration names this date.'                  => array( 'conflict', 'date_in_use' ),
		'Somebody registered for this event.'              => array( 'conflict', 'event_in_use' ),
		'A date needs an active event of the organization in the same time zone.' => array( 'conflict', 'event_changed' ),
		'Invalid event settings.'                          => array( 'unprocessable', 'settings' ),
		'Unknown time zone.'                               => array( 'unprocessable', 'timezone_unknown' ),
		'The registration has to close after it opens.'    => array( 'unprocessable', 'registration_order' ),
		'A date has to end after it begins.'               => array( 'unprocessable', 'date_order' ),
		'A local time with its offset is required.'        => array( 'unprocessable', 'time_format' ),
		'This local time does not exist in the time zone.' => array( 'unprocessable', 'time_not_in_timezone' ),
		'The date is not in the time zone of the event.'   => array( 'unprocessable', 'time_not_in_timezone' ),
		'The date is outside the years 2000 to 2199.'      => array( 'unprocessable', 'time_out_of_range' ),
		'Invalid position in the list of dates.'           => array( 'unprocessable', 'cursor' ),
		// Forms.
		'Form unavailable.'                                => array( 'not_found', null ),
		'A form with this key exists.'                     => array( 'conflict', 'key_taken' ),
		'Stale form draft revision.'                       => array( 'conflict', 'stale_revision' ),
		'Invalid form page cursor.'                        => array( 'unprocessable', 'cursor' ),
		'Invalid form root properties.'                    => array( 'unprocessable', 'form_properties' ),
		'The stored draft cannot be read.'                 => array( 'unprocessable', 'draft_unreadable' ),
		'Consent definition has no active immutable version.' => array( 'unprocessable', 'consent_version_missing' ),
		'A condition reads a profile field that does not exist.' => array( 'unprocessable', 'profile_field_missing' ),
		'An age rule needs a date of birth that neither the person nor a delegate may change.' => array( 'unprocessable', 'birth_date_unprotected' ),
		'Invalid V1 form draft envelope.'                  => array( 'unprocessable', 'draft_envelope' ),
		'Form field properties are not allowed.'           => array( 'unprocessable', 'field_properties' ),
		'Duplicate field key.'                             => array( 'unprocessable', 'field_key_duplicate' ),
		'Exactly the consent fields name a version of the consent text.' => array( 'unprocessable', 'consent_version' ),
		'Only consent fields may reference consent definitions.' => array( 'unprocessable', 'consent_reference' ),
		'Consent field requires a stable definition reference.' => array( 'unprocessable', 'consent_reference' ),
		'Consent definition may appear only once per form version.' => array( 'unprocessable', 'consent_duplicate' ),
		'Invalid conditional visibility AST.'              => array( 'unprocessable', 'condition' ),
		'Condition references an unknown or consent form field.' => array( 'unprocessable', 'condition_field' ),
		'Circular form condition dependency.'              => array( 'unprocessable', 'condition_cycle' ),
		'A comparison does not fit the type of the field it reads.' => array( 'unprocessable', 'condition_type' ),
		'A comparison does not fit the type of the profile field it reads.' => array( 'unprocessable', 'condition_type' ),
		'A form without fields cannot be published.'       => array( 'unprocessable', 'draft_empty' ),
		'The form is too large.'                           => array( 'unprocessable', 'draft_too_large' ),
		'The form holds something that cannot be stored.'  => array( 'unprocessable', 'draft_not_storable' ),
		// What a form says about its fields and conditions.
		'Invalid profile field identity.'                  => array( 'unprocessable', 'field_identity' ),
		'Invalid options for the field type.'              => array( 'unprocessable', 'field_options' ),
		'Choice fields require options.'                   => array( 'unprocessable', 'field_options' ),
		'Options must be unique short strings.'            => array( 'unprocessable', 'field_options' ),
		'Condition schema version must equal one.'         => array( 'unprocessable', 'condition_version' ),
		'Condition AST is too complex.'                    => array( 'unprocessable', 'condition_too_complex' ),
		'Invalid condition group.'                         => array( 'unprocessable', 'condition' ),
		'Invalid group child.'                             => array( 'unprocessable', 'condition' ),
		'Invalid not node.'                                => array( 'unprocessable', 'condition' ),
		'Invalid condition predicate.'                     => array( 'unprocessable', 'condition' ),
		'Unexpected condition context.'                    => array( 'unprocessable', 'condition' ),
		'Existence operators have no value.'               => array( 'unprocessable', 'condition_value' ),
		'Operator requires a value.'                       => array( 'unprocessable', 'condition_value' ),
		'Condition value is not a supported literal.'      => array( 'unprocessable', 'condition_value' ),
		'Condition value does not fit the operator.'       => array( 'unprocessable', 'condition_value' ),
		'Age comparisons read the date of birth of the profile at the start of the event.' => array( 'unprocessable', 'condition_age' ),
		// Profile fields and their values share the rules of form fields. No address serves them yet (0.3-E); their refusals have their place already.
		'Unknown field definition attribute.'              => array( 'unprocessable', 'field_properties' ),
		'A consent is not a profile field.'                => array( 'unprocessable', 'field_type' ),
		'Unknown sensitivity classification.'              => array( 'unprocessable', 'field_sensitivity' ),
		'Field policy flags must be boolean.'              => array( 'unprocessable', 'field_policy' ),
		'A field that can be changed can be seen.'         => array( 'unprocessable', 'field_policy' ),
		'The date of birth is at least personal.'          => array( 'unprocessable', 'field_sensitivity' ),
		'The date of birth for age rules is a date that neither the person nor a delegate may change.' => array( 'unprocessable', 'birth_date_unprotected' ),
		'Invalid privacy metadata.'                        => array( 'unprocessable', 'field_privacy' ),
		'Invalid retention class.'                         => array( 'unprocessable', 'field_retention' ),
		'Consent is recorded separately, not as a profile value.' => array( 'unprocessable', 'value_consent' ),
		'Invalid multiselect values.'                      => array( 'unprocessable', 'value' ),
		'Checkbox must be boolean.'                        => array( 'unprocessable', 'value' ),
		'Number must be numeric.'                          => array( 'unprocessable', 'value' ),
		'Number exceeds fixed decimal precision.'          => array( 'unprocessable', 'value' ),
		'Text-like input must be a string.'                => array( 'unprocessable', 'value' ),
		'Invalid calendar date.'                           => array( 'unprocessable', 'value' ),
		'Invalid profile field value.'                     => array( 'unprocessable', 'value' ),
		// Both.
		'Invalid canonical UUID v4.'                       => array( 'unprocessable', 'id' ),
		// Nothing a caller can do anything about.
		'New form not found.'                              => array( 'internal', null ),
		'Form version was not persisted.'                  => array( 'internal', null ),
	);

	/**
	 * Reasons the plugin gives for errors that are no refusal of a service.
	 *
	 * @var list<string>
	 */
	public const OWN_REASONS = array( 'content_type', 'body', 'attributes', 'values', 'query', 'nonce', 'batch', 'form_unavailable' );

	/**
	 * Tell what a failure means for a caller.
	 *
	 * A refused permission is 403 and never a conflict (F6-05). What nobody foresaw is 500, whatever it says.
	 *
	 * @param Throwable                                   $failure   What a service or the route threw.
	 * @param array<string, array{0: string, 1: ?string}> $overrides Refusals that mean something else at one address.
	 * @return array{0: string, 1: ?string} Kind of error and reason.
	 */
	public static function classify( Throwable $failure, array $overrides = array() ): array {
		if ( $failure instanceof AccessDeniedException ) {
			return array( 'forbidden', null );
		}
		if ( $failure instanceof DatabaseException ) {
			return array( 'unavailable', null );
		}
		$known = $overrides[ $failure->getMessage() ] ?? self::REFUSALS[ $failure->getMessage() ] ?? null;
		if ( $failure instanceof ConflictException ) {
			return $known ?? array( 'conflict', null );
		}
		if ( $failure instanceof InvalidArgumentException ) {
			return $known ?? array( 'unprocessable', null );
		}
		if ( $failure instanceof RuntimeException && null !== $known ) {
			return $known;
		}
		return array( 'internal', null );
	}

	/**
	 * Translate an error WordPress itself gave at an address of the plugin (F6-12).
	 *
	 * An error with a status the contract has no meaning for is somebody else's, such as 405 or 413 of
	 * another plugin. It has no translation: it keeps its status and its code.
	 *
	 * @param string $code   Code of WordPress.
	 * @param int    $status HTTP status of WordPress.
	 * @return array{0: string, 1: ?string}|null Kind of error and reason, or null for an error that stays as it is.
	 */
	public static function foreign( string $code, int $status ): ?array {
		$known = array(
			'rest_invalid_json'           => array( 'invalid_request', 'body' ),
			'rest_invalid_param'          => array( 'invalid_request', 'values' ),
			'rest_invalid_params'         => array( 'invalid_request', 'values' ),
			'rest_missing_callback_param' => array( 'invalid_request', 'attributes' ),
			'rest_no_route'               => array( 'not_found', null ),
			'rest_not_logged_in'          => array( 'unauthenticated', null ),
			'rest_cookie_invalid_nonce'   => array( 'forbidden', 'nonce' ),
			// The addresses take no part in batch requests of WordPress.
			'rest_batch_not_allowed'      => array( 'invalid_request', 'batch' ),
		);
		if ( isset( $known[ $code ] ) ) {
			return $known[ $code ];
		}
		foreach ( self::KINDS as $kind => $entry ) {
			if ( $entry[0] === $status ) {
				return array( $kind, null );
			}
		}
		return null;
	}

	/**
	 * Check a value read from JSON against the type an address accepts, without converting anything.
	 *
	 * WordPress reads "3" as the number 3 and "false" as a truth value. A request to the plugin says what it means.
	 *
	 * @param mixed                $value  Value as read from JSON.
	 * @param array<string, mixed> $schema Schema of the attribute; "type" is one type or a list of types.
	 * @return bool
	 */
	public static function strict( mixed $value, array $schema ): bool {
		foreach ( (array) ( $schema['type'] ?? array() ) as $type ) {
			$fits = match ( $type ) {
				'string'  => is_string( $value ),
				'integer' => is_int( $value ),
				'boolean' => is_bool( $value ),
				'null'    => null === $value,
				'array'   => is_array( $value ) && array_is_list( $value ),
				'object'  => is_array( $value ) && ( array() === $value || ! array_is_list( $value ) ),
				default   => false,
			};
			if ( $fits ) {
				return true;
			}
		}
		return false;
	}
}
