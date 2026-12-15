<?php
/**
 * The acting account may not do what it asked for.
 *
 * @package UOP
 */

namespace UOP\Application;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown with the same message whatever the request names, and before anything is written, so a
 * refusal does not tell an account without the right what exists. Who holds the right for the
 * organization learns whether a person, a field or a form exists (ADR 315 no. 13 and no. 15).
 */
final class AccessDeniedException extends RuntimeException {}
