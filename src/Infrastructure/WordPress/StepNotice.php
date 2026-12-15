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
 * seal made for the account, its session, the page and this notice. Without the seal no notice is shown:
 * an address somebody else put together, in a mail for example, cannot make a page say "was removed" to
 * whoever opens it (second review of 0.3-F, S-09). The texts themselves are fixed texts of the plugin.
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
		return add_query_arg( array( self::SEAL => self::seal( $page, $notice ) ) + array( self::NAME => $notice ) + $more, $url );
	}

	/**
	 * Read the notice the address names, if it carries the seal for the account that is asking.
	 *
	 * @param string $page Name of the page.
	 * @return string Name of the notice, or nothing.
	 */
	public static function shown( string $page ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- This is the check: the notice counts only with its seal.
		$notice = isset( $_GET[ self::NAME ] ) && is_scalar( $_GET[ self::NAME ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::NAME ] ) ) : '';
		$seal   = isset( $_GET[ self::SEAL ] ) && is_scalar( $_GET[ self::SEAL ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::SEAL ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return '' !== $notice && '' !== $seal && false !== wp_verify_nonce( $seal, 'uop_notice_' . $page . '_' . $notice ) ? $notice : '';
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
	 * @return string
	 */
	public static function seal( string $page, string $notice ): string {
		return wp_create_nonce( 'uop_notice_' . $page . '_' . $notice );
	}
}
