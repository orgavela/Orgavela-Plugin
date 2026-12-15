<?php
/**
 * Rules for the key, the title and the text of a consent text.
 *
 * @package UOP
 */

namespace UOP\Domain\Consents;

use InvalidArgumentException;
use UOP\Domain\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A consent text is plain text. What a person agreed to is shown later exactly as it was stored. */
final class ConsentRules {
	/**
	 * Shortest text of a version, in characters.
	 */
	public const MIN_LENGTH = 20;

	/**
	 * Longest text of a version, in bytes.
	 */
	public const MAX_BYTES = 100000;

	/**
	 * Check key and title of a consent text.
	 *
	 * @param string $key   Key: lower-case letters, digits and underscores, beginning with a letter.
	 * @param string $title Title: one line of text.
	 * @throws InvalidArgumentException When key or title is not valid.
	 */
	public static function validate_identity( string $key, string $title ): void {
		if ( ! preg_match( '/^[a-z][a-z0-9_]{0,99}$/D', $key ) ) {
			throw new InvalidArgumentException( 'Invalid consent key.' );
		}
		self::validate_title( $title );
	}

	/**
	 * Check the title of a consent text.
	 *
	 * @param string $title Title: one line of text that shows something, at most 191 characters.
	 * @throws InvalidArgumentException When the title is not valid.
	 */
	public static function validate_title( string $title ): void {
		if ( ! PlainText::is_line( $title ) || ! PlainText::shows( $title ) || mb_strlen( $title ) > 191 ) {
			throw new InvalidArgumentException( 'Invalid consent title.' );
		}
	}

	/**
	 * Check the text of a version: plain text in UTF-8 with line feeds as the only control character, without
	 * angle brackets, without blank space at either end, at least 20 characters and at most 100,000 bytes long,
	 * with something in it that shows.
	 *
	 * Angle brackets are refused so that the text can never be taken for markup, whoever shows it later.
	 *
	 * @param string $content Text of the version.
	 * @throws InvalidArgumentException When the text is not valid.
	 */
	public static function validate_text( string $content ): void {
		if ( strlen( $content ) > self::MAX_BYTES || trim( $content ) !== $content || ! mb_check_encoding( $content, 'UTF-8' )
			|| mb_strlen( $content ) < self::MIN_LENGTH || 1 === preg_match( '/[\x00-\x09\x0B-\x1F\x7F-\x{9F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{E0000}-\x{E007F}<>]/u', $content ) || ! PlainText::shows( $content ) ) {
			throw new InvalidArgumentException( 'Invalid consent text.' );
		}
	}
}
