<?php
/**
 * Physical schema differs from the frozen manifest.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries only a stable reason code and the manifest table key; never SQL or values. */
final class SchemaDriftException extends RuntimeException {
	/**
	 * Describe one deviation.
	 *
	 * @param string $message Stable English diagnostic.
	 * @param string $reason  Stable reason code.
	 * @param string $table   Manifest table key without site prefix, or an empty string.
	 */
	public function __construct( string $message, private string $reason, private string $table = '' ) {
		parent::__construct( $message );
	}

	/**
	 * Get the stable reason code.
	 *
	 * @return string
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Get the affected manifest table key.
	 *
	 * @return string
	 */
	public function table(): string {
		return $this->table;
	}
}
