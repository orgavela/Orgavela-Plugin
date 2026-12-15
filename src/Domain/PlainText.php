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
	 * Characters that end a line or turn the direction of the text around: the control characters of ASCII and
	 * of the range after it (among them "next line"), the line and paragraph separators, and the characters
	 * that embed, override or isolate a direction. For use inside a character class of a pattern with "u".
	 */
	public const BREAKING = '\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}';

	/**
	 * Tell whether a string is one line a person can read as written: valid UTF-8, no control characters,
	 * no line or paragraph separators, no characters that turn the direction of the text around, and no
	 * blank space of any kind at either end.
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	public static function is_line( string $value ): bool {
		return mb_check_encoding( $value, 'UTF-8' )
			&& trim( $value ) === $value
			&& 1 !== preg_match( '/[' . self::BREAKING . ']|^\p{Z}|\p{Z}$/Du', $value );
	}

	/**
	 * Tell whether a string shows anything: at least one letter, digit, punctuation mark or symbol. Blank space,
	 * control and formatting characters, a combining mark without a letter, and the letters and symbols that are
	 * drawn as nothing (the Hangul fillers and the blank Braille pattern) show nothing. A title made of such
	 * characters would be a link nobody sees.
	 *
	 * @param string $value Candidate in valid UTF-8.
	 * @return bool
	 */
	public static function shows( string $value ): bool {
		return 1 === preg_match( '/(?![\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}])[\p{L}\p{N}\p{P}\p{S}]/u', $value );
	}
}
