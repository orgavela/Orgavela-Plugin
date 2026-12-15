<?php
/**
 * The REST interface of the plugin: every address is announced here, and here only.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Rest;

use Closure;
use JsonException;
use Throwable;
use UOP\Application\AccessDeniedException;
use UOP\Application\Policy\Actor;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What is the same for every address stands here once (ADR 318): who is not signed in gets 401; the right
 * is checked at the address before the handler runs, for reading and for writing (F6-06); the body is read
 * strictly, with nothing in it the address does not name; every failure becomes an error of one family.
 *
 * The account is the one WordPress has signed in. No address takes an account, an organization or a time
 * from the request.
 */
final class RestApi {
	/**
	 * Namespace of the addresses with their version.
	 */
	public const ROOT = 'uop/v1';

	/**
	 * Largest body an address reads, in bytes.
	 */
	public const BODY_LIMIT = 1048576;

	/**
	 * Bind who describes the addresses.
	 *
	 * @param array $sources Each returns a list of Endpoint; asked only when WordPress serves a REST request.
	 * @phpstan-param list<Closure(): list<Endpoint>> $sources
	 */
	public function __construct( private array $sources ) {}

	/** Attach the interface to WordPress. */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
		add_filter( 'rest_pre_dispatch', array( self::class, 'refuse_early' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( RestError::class, 'unify' ), 10, 3 );
	}

	/**
	 * Refuse a JSON body that is no object before WordPress reads it.
	 *
	 * WordPress takes whatever JSON holds for the list of attributes. A text, a number or null there makes it
	 * stumble with a warning of PHP before any address is asked.
	 *
	 * @param mixed $result  Answer somebody gave already, or null.
	 * @param mixed $server  Server of WordPress; not used.
	 * @param mixed $request Request.
	 * @return mixed The answer so far, or the error.
	 */
	public static function refuse_early( $result, $server = null, $request = null ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request || 0 !== stripos( $request->get_route(), '/' . self::ROOT . '/' ) || ! $request->is_json_content_type() ) {
			return $result;
		}
		$raw = $request->get_body();
		return '' === $raw || str_starts_with( ltrim( $raw ), '{' ) ? $result : RestError::of( 'invalid_request', 'body' );
	}

	/** Announce every address to WordPress. */
	public function register(): void {
		foreach ( $this->sources as $source ) {
			foreach ( $source() as $endpoint ) {
				register_rest_route(
					self::ROOT,
					$endpoint->path,
					array(
						'methods'             => $endpoint->method,
						'callback'            => fn ( WP_REST_Request $request ) => $this->serve( $endpoint, $request ),
						'permission_callback' => fn ( WP_REST_Request $request ) => $this->permit( $endpoint, $request ),
						'args'                => $endpoint->args(),
					)
				);
			}
		}
	}

	/**
	 * Decide whether the account WordPress has signed in may use the address.
	 *
	 * @param Endpoint        $endpoint Address.
	 * @param WP_REST_Request $request  Request.
	 * @return true|WP_Error
	 */
	public function permit( Endpoint $endpoint, WP_REST_Request $request ): bool|WP_Error {
		$account = get_current_user_id();
		if ( $account < 1 ) {
			return RestError::of( 'unauthenticated' );
		}
		try {
			$parts = self::parts( $endpoint, $request );
			if ( null === $parts ) {
				return RestError::of( 'not_found' );
			}
			if ( true === ( $endpoint->permission )( new Actor( $account ), $parts ) ) {
				return true;
			}
		} catch ( AccessDeniedException ) {
			return RestError::of( $endpoint->hidden ? 'not_found' : 'forbidden' );
		} catch ( Throwable $failure ) {
			return RestError::from( $failure );
		}
		return RestError::of( $endpoint->hidden ? 'not_found' : 'forbidden' );
	}

	/**
	 * Read the request strictly, hand it to the handler and turn the outcome into the answer.
	 *
	 * @param Endpoint        $endpoint Address.
	 * @param WP_REST_Request $request  Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function serve( Endpoint $endpoint, WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$account = get_current_user_id();
		if ( $account < 1 ) {
			return RestError::of( 'unauthenticated' );
		}
		$parts = self::parts( $endpoint, $request );
		if ( null === $parts ) {
			return RestError::of( 'not_found' );
		}
		$query = self::query( $endpoint, $request );
		if ( $query instanceof WP_Error ) {
			return $query;
		}
		$body = $endpoint->body ? self::body( $endpoint, $request ) : array();
		if ( $body instanceof WP_Error ) {
			return $body;
		}
		try {
			$answer = ( $endpoint->handler )( new Actor( $account ), $parts, $query, $body );
		} catch ( Throwable $failure ) {
			return RestError::from( $failure, $endpoint->overrides );
		}
		return null === $answer ? RestError::of( 'not_found' ) : new WP_REST_Response( $answer, $endpoint->status );
	}

	/**
	 * Read the parts of the address from the address alone.
	 *
	 * WordPress mixes the body, the query and the address into one list in which the body comes first.
	 * A part of the address is never taken from there.
	 *
	 * @param Endpoint        $endpoint Address.
	 * @param WP_REST_Request $request  Request.
	 * @return array<string, int|string>|null Null when the address is not spelled as the plugin spells it, a part is missing or is no number where one is expected.
	 */
	private static function parts( Endpoint $endpoint, WP_REST_Request $request ): ?array {
		// WordPress finds an address whatever the case of its letters. The plugin has each address in one spelling.
		$route = $request->get_route();
		$root  = '/' . self::ROOT;
		if ( ! str_starts_with( $route, $root ) || 1 !== preg_match( '@^' . $endpoint->path . '$@D', substr( $route, strlen( $root ) ) ) ) {
			return null;
		}
		$given = $request->get_url_params();
		$parts = array();
		foreach ( $endpoint->parts as $name => $schema ) {
			$value = $given[ $name ] ?? null;
			if ( 'integer' === ( $schema['type'] ?? '' ) ) {
				// WordPress has turned a number of the address into a number by now; before that it is its digits.
				if ( is_string( $value ) && ctype_digit( $value ) && strlen( $value ) <= 16 ) {
					$value = (int) $value;
				}
				if ( ! is_int( $value ) || $value < 1 ) {
					return null;
				}
			} elseif ( ! is_string( $value ) || '' === $value ) {
				return null;
			}
			$parts[ $name ] = $value;
		}
		return $parts;
	}

	/**
	 * Read what the address accepts from the query, from the query alone.
	 *
	 * @param Endpoint        $endpoint Address.
	 * @param WP_REST_Request $request  Request.
	 * @return array<string, string>|WP_Error
	 */
	private static function query( Endpoint $endpoint, WP_REST_Request $request ): array|WP_Error {
		$given = $request->get_query_params();
		$query = array();
		foreach ( $endpoint->query as $name => $schema ) {
			if ( ! array_key_exists( $name, $given ) ) {
				continue;
			}
			if ( ! is_string( $given[ $name ] ) || ! self::fits( $given[ $name ], $schema ) || is_wp_error( rest_validate_value_from_schema( $given[ $name ], $schema, $name ) ) ) {
				return RestError::of( 'invalid_request', 'query', array( $name ) );
			}
			$query[ $name ] = $given[ $name ];
		}
		return $query;
	}

	/**
	 * Read the body as one JSON object with exactly the attributes the address names.
	 *
	 * The schema WordPress checks does not refuse an attribute it does not know. Here nothing passes that
	 * the address does not name, and no value is converted into the type that was expected.
	 *
	 * @param Endpoint        $endpoint Address.
	 * @param WP_REST_Request $request  Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function body( Endpoint $endpoint, WP_REST_Request $request ): array|WP_Error {
		if ( ! $request->is_json_content_type() ) {
			return RestError::of( 'invalid_request', 'content_type' );
		}
		$raw = $request->get_body();
		if ( strlen( $raw ) > self::BODY_LIMIT || ! str_starts_with( ltrim( $raw ), '{' ) ) {
			return RestError::of( 'invalid_request', 'body' );
		}
		try {
			$data = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return RestError::of( 'invalid_request', 'body' );
		}
		if ( ! is_array( $data ) ) {
			return RestError::of( 'invalid_request', 'body' );
		}
		$names = array_map( 'strval', array_keys( $data ) );
		$wrong = array_merge( array_diff( $names, array_keys( $endpoint->body ) ), array_diff( $endpoint->required, $names ) );
		if ( $wrong ) {
			// Names of attributes the address does not know are not repeated: they are text of the caller.
			return RestError::of( 'invalid_request', 'attributes', array_values( array_intersect( $wrong, $endpoint->required ) ) );
		}
		$wrong = array();
		foreach ( $data as $name => $value ) {
			$schema = $endpoint->body[ $name ];
			if ( ! ErrorContract::strict( $value, $schema ) || ! self::fits( $value, $schema ) || is_wp_error( rest_validate_value_from_schema( $value, $schema, (string) $name ) ) ) {
				$wrong[] = (string) $name;
			}
		}
		return $wrong ? RestError::of( 'invalid_request', 'values', $wrong ) : $data;
	}

	/**
	 * Tell whether a text fits the pattern of its schema from its first character to its last.
	 *
	 * WordPress checks a pattern in a way that lets a line break after the text pass. Text that is no UTF-8
	 * fits no pattern.
	 *
	 * @param mixed                $value  Value.
	 * @param array<string, mixed> $schema Schema of the value.
	 * @return bool True also where there is no text or no pattern.
	 */
	private static function fits( mixed $value, array $schema ): bool {
		$pattern = $schema['pattern'] ?? null;
		return ! is_string( $value ) || ! is_string( $pattern ) || 1 === preg_match( '#' . str_replace( '#', '\\#', $pattern ) . '#Du', $value );
	}
}
