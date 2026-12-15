<?php
/**
 * The request is allowed but does not fit the stored state.
 *
 * @package UOP
 */

namespace UOP\Application;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** For example a draft that somebody else changed in the meantime. Only who may act gets this answer. */
final class ConflictException extends RuntimeException {}
