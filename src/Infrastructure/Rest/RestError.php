<?php
/**
 * Errors of the REST addresses of the plugin, as WordPress sends them.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Rest;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every error under /uop/v1 has a code of the plugin, a fixed sentence and its status, whoever noticed it:
 * a service, the route or WordPress itself (ADR 318).
 */
final class RestError {
	/**
	 * Build the error of one kind.
	 *
	 * @param string      $kind   Kind of error, one of ErrorContract::KINDS.
	 * @param string|null $reason What a caller can do something about, from a fixed list.
	 * @param array       $params Names of the attributes the error is about.
	 * @phpstan-param list<string> $params
	 * @return WP_Error
	 */
	public static function of( string $kind, ?string $reason = null, array $params = array() ): WP_Error {
		$kind                  = isset( ErrorContract::KINDS[ $kind ] ) ? $kind : 'internal';
		list( $status, $code ) = ErrorContract::KINDS[ $kind ];
		$data                  = array( 'status' => $status );
		if ( null !== $reason ) {
			$data['reason'] = $reason;
		}
		if ( $params ) {
			$data['params'] = $params;
		}
		return new WP_Error( $code, self::message( $kind ), $data );
	}

	/**
	 * Turn a failure into the error a caller gets. The text of the failure stays on the website.
	 *
	 * What nobody foresaw is written to the error log of the server with its class and its place, without
	 * its text and without anything of the request: this is the trace the operator has of it.
	 *
	 * @param Throwable                                   $failure   What a service or the route threw.
	 * @param array<string, array{0: string, 1: ?string}> $overrides Refusals that mean something else at one address.
	 * @return WP_Error
	 */
	public static function from( Throwable $failure, array $overrides = array() ): WP_Error {
		list( $kind, $reason ) = ErrorContract::classify( $failure, $overrides );
		if ( 'internal' === $kind ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The only trace of a failure nobody foresaw; class and place, no content.
			error_log( sprintf( 'UOP Core: a REST request failed with %s at %s:%d.', get_class( $failure ), basename( $failure->getFile() ), $failure->getLine() ) );
		}
		return self::of( $kind, $reason );
	}

	/**
	 * Give an error WordPress itself raised at an address of the plugin the code of the plugin (F6-12).
	 *
	 * WordPress checks the syntax of JSON, the declared attributes, the address and the sign-in before the
	 * plugin is asked. Without this step those errors would carry codes of a second family. An error with a
	 * status the contract does not know (405 or 413 of another plugin, say) passes as it is.
	 *
	 * @param mixed $response Answer on its way out.
	 * @param mixed $server   Server of WordPress; not used.
	 * @param mixed $request  Request.
	 * @return mixed The answer, with the error rewritten where it was one of WordPress.
	 */
	public static function unify( $response, $server = null, $request = null ) {
		if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || ! $response->is_error() ) {
			return $response;
		}
		$route = $request->get_route();
		if ( 0 !== strcasecmp( '/' . RestApi::ROOT, $route ) && 0 !== stripos( $route, '/' . RestApi::ROOT . '/' ) ) {
			return $response;
		}
		$data = $response->get_data();
		$code = is_array( $data ) && is_string( $data['code'] ?? null ) ? $data['code'] : '';
		if ( in_array( $code, array_column( ErrorContract::KINDS, 1 ), true ) ) {
			return $response;
		}
		$meaning = ErrorContract::foreign( $code, $response->get_status() );
		if ( null === $meaning ) {
			return $response;
		}
		list( $kind, $reason ) = $meaning;
		$named                 = is_array( $data ) && is_array( $data['data'] ?? null ) && is_array( $data['data']['params'] ?? null ) ? $data['data']['params'] : array();
		$names                 = array_is_list( $named ) ? $named : array_keys( $named );
		$error                 = self::of( $kind, $reason, array_values( array_filter( array_map( 'strval', array_filter( $names, 'is_scalar' ) ), static fn ( string $name ): bool => 1 === preg_match( '/^[a-z_]{1,40}$/D', $name ) ) ) );
		$response->set_status( ErrorContract::KINDS[ $kind ][0] );
		$response->set_data(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $error->get_error_data(),
			)
		);
		return $response;
	}

	/**
	 * The sentence that goes with a kind of error.
	 *
	 * @param string $kind Kind of error.
	 * @return string
	 */
	private static function message( string $kind ): string {
		return match ( $kind ) {
			'invalid_request' => __( 'The request does not have the form this address accepts.', 'uop-core' ),
			'unauthenticated' => __( 'This address requires signing in.', 'uop-core' ),
			'forbidden'       => __( 'This account is not allowed to do this.', 'uop-core' ),
			'not_found'       => __( 'There is nothing at this address.', 'uop-core' ),
			'conflict'        => __( 'The request does not fit the current state. Nothing was changed.', 'uop-core' ),
			'unprocessable'   => __( 'The content of the request is not possible. Nothing was changed.', 'uop-core' ),
			'rate_limited'    => __( 'Too many requests. Try again later.', 'uop-core' ),
			'unavailable'     => __( 'This is not available at the moment. Try again later.', 'uop-core' ),
			default           => __( 'The request failed.', 'uop-core' ),
		};
	}
}
