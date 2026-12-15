<?php
/**
 * What titles, labels and texts written by people have to be before they are stored.
 *
 * @package UOP
 */

namespace UOP\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Text is refused, never repaired: what is stored is what was entered. */
final class PlainText {
	/**
	 * Tell whether a string is one line a person can read as written: valid UTF-8, no control characters,
	 * no characters that turn the direction of the text around, no blank space at either end.
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	public static function is_line( string $value ): bool {
		return mb_check_encoding( $value, 'UTF-8' )
			&& trim( $value ) === $value
			&& 1 !== preg_match( '/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value );
	}

	/**
	 * Tell whether a string shows anything: at least one character that is neither blank space nor a control
	 * or formatting character. A title made of zero-width characters would be a link nobody sees.
	 *
	 * @param string $value Candidate in valid UTF-8.
	 * @return bool
	 */
	public static function shows( string $value ): bool {
		return 1 === preg_match( '/[^\p{Z}\p{C}]/u', $value );
	}
}
