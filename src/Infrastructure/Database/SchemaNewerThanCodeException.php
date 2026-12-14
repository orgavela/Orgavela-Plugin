<?php
/**
 * The database belongs to a newer plugin version than the installed code.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Raised without touching schema, data or the stored migration status. */
final class SchemaNewerThanCodeException extends RuntimeException {
}
