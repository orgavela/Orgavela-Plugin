<?php
/**
 * Read-only compatibility gate.
 *
 * @package UOP
 */

namespace UOP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Checks the frozen support floor before any UOP mutation. */
final class EnvironmentChecker {
	/**
	 * Evaluate a captured environment.
	 *
	 * @param string $php PHP version.
	 * @param string $wordpress WordPress version.
	 * @param string $database Database server version.
	 * @param bool   $innodb Transactional engine availability.
	 * @param bool   $utf8mb4 Charset availability.
	 * @param bool   $mysqli Whether WordPress talks to the database through the standard mysqli driver.
	 * @param string $comment What the server calls itself (`@@version_comment`); names MariaDB where the version number does not.
	 * @return list<string> Stable error codes.
	 */
	public function errors( string $php, string $wordpress, string $database, bool $innodb, bool $utf8mb4, bool $mysqli = true, string $comment = '' ): array {
		$errors = array();
		if ( version_compare( $php, '8.3', '<' ) ) {
			$errors[] = 'php_minimum';
		}
		if ( version_compare( $wordpress, '6.9', '<' ) ) {
			$errors[] = 'wordpress_minimum';
		}
		// Some hosts report MariaDB without the suffix in the version number; the server's own description still names it.
		$is_maria = false !== stripos( $database, 'MariaDB' ) || false !== stripos( $comment, 'MariaDB' );
		$version  = $is_maria ? $this->version_in( '/(\d+\.\d+\.\d+)-MariaDB/i', $database ) : '';
		if ( '' === $version ) {
			$version = $this->version_in( '/^(\d+\.\d+\.\d+)/', $database );
		}
		if ( '' === $version || version_compare( $version, $is_maria ? '10.11' : '8.0', '<' ) ) {
			$errors[] = 'database_minimum';
		}
		if ( ! $innodb ) {
			$errors[] = 'innodb_required';
		}
		if ( ! $utf8mb4 ) {
			$errors[] = 'utf8mb4_required';
		}
		// Transactions and the migration lock are bound to one mysqli session. A database
		// drop-in with another driver would otherwise fail later with a generic message.
		if ( ! $mysqli ) {
			$errors[] = 'mysqli_required';
		}
		return $errors;
	}

	/**
	 * Read a version number out of what the server reports.
	 *
	 * @param string $pattern Regular expression with the version number in its first group.
	 * @param string $text    Reported text.
	 * @return string Version number, or an empty string when there is none.
	 */
	private function version_in( string $pattern, string $text ): string {
		return 1 === preg_match( $pattern, $text, $matches ) ? $matches[1] : '';
	}
}
