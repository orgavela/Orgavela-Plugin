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
 * Thrown before anything is looked up for the caller. The message is the same whatever
 * the request names, so a refusal does not tell what exists.
 */
final class AccessDeniedException extends RuntimeException {}
