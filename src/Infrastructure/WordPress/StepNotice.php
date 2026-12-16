<?php
/**
 * The notice a page of the administration shows after a step, carried in the address.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * After a step that worked, a page leads on to itself and says what happened. Which notice that is stands
 * in the address, so that the page keeps nothing between two requests. The name of the notice comes with a
 * seal made for the account, its session, the page, this notice and everything else the address says. Without
 * the seal no notice is shown: an address somebody else put together, in a mail for example, cannot make a
 * page say "was removed" to whoever opens it (second review of 0.3-F, S-09). And the seal of one address
 * shows nothing on another: the notice about one person does not appear on the page of the next (second
 * review of 0.3-G, T-12). The texts themselves are fixed texts of the plugin.
 */
final class StepNotice {
	/**
	 * Name of the notice in the address.
	 */
	public const NAME = 'uop_notice';

	/**
	 * Name of the seal in the address.
	 */
	public const SEAL = 'uop_told';

	/**
	 * Add a notice and its seal to an address.
	 *
	 * @param string $url    Address of the page.
	 * @param string $page   Name of the page.
	 * @param string $notice Name of the notice.
	 * @param array  $more   What else the address is to say, after the notice.
	 * @phpstan-param array<string, string> $more
	 * @return string
	 */
	public static function to( string $url, string $page, string $notice, array $more = array() ): string {
		$said = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $said );
		$seal = self::seal( $page, $notice, $more + $said );
		return add_query_arg( array( self::SEAL => $seal ) + array( self::NAME => $notice ) + array_map( 'rawurlencode', $more ), $url );
	}

	/**
	 * Read the notice the address names, if it carries the seal for the account that is asking and for this address.
	 *
	 * @param string $page Name of the page.
	 * @return string Name of the notice, or nothing.
	 */
	public static function shown( string $page ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- This is the check: the notice counts only with its seal.
		$notice = isset( $_GET[ self::NAME ] ) && is_scalar( $_GET[ self::NAME ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::NAME ] ) ) : '';
		$seal   = isset( $_GET[ self::SEAL ] ) && is_scalar( $_GET[ self::SEAL ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::SEAL ] ) ) : '';
		if ( '' === $notice || '' === $seal ) {
			return '';
		}
		$said = array();
		foreach ( $_GET as $name => $value ) {
			if ( ! is_scalar( $value ) ) {
				// The plugin writes no address with a group in it.
				return '';
			}
			$said[ (string) $name ] = wp_unslash( (string) $value ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared, as part of the name the seal was made for.
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return false !== wp_verify_nonce( $seal, self::name( $page, $notice, $said ) ) ? $notice : '';
	}

	/**
	 * Have WordPress take notice and seal out of the address once the page is shown, so that loading the
	 * page again does not repeat a notice about something that happened once.
	 *
	 * @param mixed $names Names WordPress removes from the address.
	 * @return mixed
	 */
	public static function forget( $names ) {
		if ( ! is_array( $names ) ) {
			return $names;
		}
		foreach ( array( self::NAME, self::SEAL ) as $name ) {
			if ( ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Make the seal for one notice on one page, for the account that is asking and its session.
	 *
	 * @param string $page   Name of the page.
	 * @param string $notice Name of the notice.
	 * @param array  $said   What else the address says, by name; notice and seal themselves do not count.
	 * @phpstan-param array<array-key, mixed> $said
	 * @return string
	 */
	public static function seal( string $page, string $notice, array $said = array() ): string {
		return wp_create_nonce( self::name( $page, $notice, $said ) );
	}

	/**
	 * Name what a seal is made for.
	 *
	 * @param string $page   Name of the page.
	 * @param string $notice Name of the notice.
	 * @param array  $said   What else the address says, by name.
	 * @phpstan-param array<array-key, mixed> $said
	 * @return string
	 */
	private static function name( string $page, string $notice, array $said ): string {
		unset( $said[ self::NAME ], $said[ self::SEAL ] );
		$parts = array();
		foreach ( $said as $name => $value ) {
			$parts[ (string) $name ] = is_scalar( $value ) ? (string) $value : '';
		}
		ksort( $parts, SORT_STRING );
		return 'uop_notice_' . $page . '_' . $notice . '_' . md5( (string) wp_json_encode( $parts ) );
	}
}
