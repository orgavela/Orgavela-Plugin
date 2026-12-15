<?php
/**
 * Text between a form of the administration and the services, in both directions.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A page neither repairs what somebody entered nor shows it differently from how it is stored. */
final class FormText {
	/**
	 * Read what a form sent as it was written.
	 *
	 * Only what a browser adds is taken away: its line ends become line feeds, and blank space at both ends goes.
	 * Nothing is taken out of the text. The service refuses what is not valid, and a refused text is not a changed one.
	 *
	 * @param string $raw Field of a form, without the slashes of WordPress.
	 * @return string
	 */
	public static function entered( string $raw ): string {
		return trim( str_replace( array( "\r\n", "\r" ), "\n", $raw ) );
	}

	/**
	 * Prepare stored text for esc_html() and esc_attr(), so that it is shown character for character.
	 *
	 * Those functions leave a character reference such as "&amp;" or "&#8211;" as it is, and the browser then
	 * shows "&" or a dash. For a label that is a small difference; for the text of a consent it is a difference
	 * between what was agreed to and what is shown. Every ampersand is therefore written as its own numeric
	 * reference first: that is the one form both functions keep, whatever follows it, so "&amp;" stays five
	 * characters on the screen. Writing "&amp;" instead would not do: WordPress would read "&amp;#8211;" as a
	 * reference it may restore.
	 *
	 * @param string $text Stored text.
	 * @return string Text for esc_html() or esc_attr(), never for output without one of them.
	 */
	public static function literal( string $text ): string {
		return str_replace( '&', '&#38;', $text );
	}
}
