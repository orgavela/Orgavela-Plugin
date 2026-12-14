<?php
/**
 * Prepared WordPress database adapter.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use LogicException;
use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** No cache: transactions, migration locks and scoped reads require current data. */
final class WpdbConnection implements Connection {
	/**
	 * Original session identity; reconnects invalidate transactions and locks.
	 *
	 * @var int
	 */
	private int $session_id;
	/**
	 * Internal coordination state.
	 *
	 * @var object Stable physical connection identity.
	 */
	private object $identity;
	/**
	 * Prevent recursive fencing of the lock ownership query.
	 *
	 * @var bool
	 */
	private bool $checking_schema = false;
	/**
	 * Bind a WordPress connection.
	 *
	 * @param wpdb $wpdb       WordPress database.
	 * @param bool $long_lived True for the adapter that serves a whole process, such as a queue run:
	 *                         when WordPress has rebuilt its connection, this adapter follows it,
	 *                         unless a transaction was open. The adapter of a migration stays
	 *                         bound to its session, because the migration lock lives there.
	 */
	public function __construct( private wpdb $wpdb, private bool $long_lived = false ) {
		$handle           = $wpdb->__get( 'dbh' );
		$this->session_id = $handle instanceof \mysqli ? $handle->thread_id : 0;
		$this->identity   = $handle instanceof \mysqli ? $handle : $wpdb;
	}

	/**
	 * Share transaction ownership across adapter instances.
	 *
	 * @return object
	 */
	public function identity(): object {
		return $this->identity;
	}

	/**
	 * Create a missing table directly, or let dbDelta align an existing one, on the lock-owning session.
	 *
	 * @param string $ddl Frozen, validated CREATE TABLE definition.
	 * @param string $lock_name Required advisory lock.
	 * @throws DatabaseException On lock loss or SQL failure.
	 */
	public function apply_schema( string $ddl, string $lock_name ): void {
		if ( ! preg_match( '/^CREATE TABLE ([a-zA-Z0-9_]+) \(/', $ddl, $table ) ) {
			throw new DatabaseException( 'Schema operation failed.' );
		}
		$this->assert_lock_owner( $lock_name );
		if ( ! $this->rows( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', array( $table[1] ) ) ) {
			// dbDelta would probe a missing table with DESCRIBE and leave the plugin
			// dependent on how WordPress words and reports that expected failure.
			$this->assert_lock_owner( $lock_name );
			$this->execute( $ddl );
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$driver  = new \mysqli_driver(); // phpcs:ignore WordPress.DB.RestrictedFunctions -- Inspect and restore driver error mode; queries still use wpdb.
		$mode    = $driver->report_mode;
		$retries = $this->wpdb->__get( 'reconnect_retries' );
		$prior   = $this->wpdb->suppress_errors( true );
		$fence   = function ( string $query ) use ( $lock_name ): string {
			if ( ! $this->checking_schema ) {
				$this->checking_schema = true;
				try {
					$this->assert_lock_owner( $lock_name );
				} finally {
					$this->checking_schema = false;
				}
			}
			return $query;
		};
		$this->wpdb->__set( 'reconnect_retries', 0 );
		// Strict driver errors abort before wpdb can reconnect or terminate the request.
		mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- Preserve the locked physical session during WordPress's dbDelta queries.
		add_filter( 'query', $fence, PHP_INT_MAX );
		try {
			dbDelta( $ddl );
		} catch ( \mysqli_sql_exception $error ) {
			self::fail( 'Schema operation failed.', (int) $error->getCode() );
		} finally {
			remove_filter( 'query', $fence, PHP_INT_MAX );
			mysqli_report( $mode ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- Restore caller driver mode.
			$this->wpdb->__set( 'reconnect_retries', $retries );
			$this->wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Execute prepared SQL without leaking database diagnostics.
	 *
	 * @param string $sql Infrastructure SQL. The placeholder %b binds a binary string as a hex literal.
	 * @param array  $args Bound values and identifiers.
	 * @phpstan-param list<int|float|string> $args
	 * @return int
	 * @throws DatabaseException If execution fails.
	 */
	public function execute( string $sql, array $args = array() ): int {
		$query  = $this->prepare( $sql, $args );
		$handle = $this->wpdb->__get( 'dbh' );
		// A changed session has lost transaction and advisory-lock ownership. Fail closed.
		if ( ! $handle instanceof \mysqli || 0 === $this->session_id || $handle->thread_id !== $this->session_id ) {
			if ( ! $this->long_lived || ! $handle instanceof \mysqli || $handle->thread_id < 1 || TransactionState::for_connection( $this )->active ) {
				throw new DatabaseException( 'Database connection changed.', 2006 );
			}
			// Nothing was open on the lost session; continue on the one WordPress uses now.
			$this->session_id = $handle->thread_id;
			$this->identity   = $handle;
		}
		$driver  = new \mysqli_driver(); // phpcs:ignore WordPress.DB.RestrictedFunctions -- Inspect and restore driver error mode; the query still uses wpdb.
		$mode    = $driver->report_mode;
		$prior   = $this->wpdb->suppress_errors( true );
		$retries = $this->wpdb->__get( 'reconnect_retries' );
		$this->wpdb->__set( 'reconnect_retries', 0 );
		// A strict driver error leaves wpdb before it can reconnect, replay the statement
		// on a new session or end the request. This replaces a ping before every statement.
		mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- See above; restored in finally.
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the single adapter method below; uncached infrastructure query.
			$result = $this->wpdb->query( $query );
		} catch ( \mysqli_sql_exception $error ) {
			self::fail( 'Database operation failed.', (int) $error->getCode() );
		} finally {
			mysqli_report( $mode ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- Restore caller driver mode.
			$this->wpdb->__set( 'reconnect_retries', $retries );
			$this->wpdb->suppress_errors( $prior );
		}
		if ( false === $result ) {
			// Reached when wpdb itself rejects a statement, for example for invalid text.
			self::fail( 'Database operation failed.', (int) $handle->errno );
		}
		return (int) $result;
	}

	/**
	 * Read rows using the same error boundary.
	 *
	 * @param string $sql Infrastructure SQL.
	 * @param array  $args Bound values and identifiers.
	 * @phpstan-param list<int|float|string> $args
	 * @return list<array<string, mixed>>
	 */
	public function rows( string $sql, array $args = array() ): array {
		$this->execute( $sql, $args );
		return array_map( static fn ( object $row ): array => (array) $row, $this->wpdb->last_result );
	}

	/**
	 * Require that this session still holds the migration lock.
	 *
	 * @param string $lock_name Advisory lock.
	 * @throws DatabaseException On lock loss.
	 */
	private function assert_lock_owner( string $lock_name ): void {
		$owner = $this->rows( 'SELECT IS_USED_LOCK(%s) AS owner', array( $lock_name ) );
		if ( (int) ( $owner[0]['owner'] ?? 0 ) !== $this->session_id ) {
			throw new DatabaseException( 'Migration lock lost.' );
		}
	}

	/**
	 * Raise the failure for a driver or server error, reporting every form of a lost session as 2006.
	 *
	 * @param string $message Stable English diagnostic for any other error.
	 * @param int    $code    Driver or server error number.
	 * @throws DatabaseException Always.
	 */
	private static function fail( string $message, int $code ): never {
		// 2013 and 2055: lost during the statement. 4031: closed by the server for inactivity. 1927: killed.
		$lost    = in_array( $code, array( 2006, 2013, 2055, 4031, 1927 ), true );
		$failure = new DatabaseException( $lost ? 'Database connection lost.' : $message, $lost ? 2006 : $code );
		throw $failure;
	}

	/**
	 * Centralized placeholder expansion.
	 *
	 * Binary strings such as stored public IDs must use %b. WordPress checks statement text
	 * against the character set of the first table it finds and rejects raw bytes that are
	 * not valid text there. A hex literal is plain ASCII and independent of that table.
	 *
	 * @param string $sql Infrastructure SQL only.
	 * @param array  $args Bound values.
	 * @phpstan-param list<int|float|string> $args
	 * @return string
	 * @throws LogicException For a malformed infrastructure statement.
	 */
	private function prepare( string $sql, array $args ): string {
		if ( ! $args ) {
			return $sql;
		}
		if ( str_contains( $sql, '%b' ) ) {
			$index = 0;
			$sql   = (string) preg_replace_callback(
				'/%(.)/s',
				static function ( array $placeholder ) use ( &$args, &$index ): string {
					if ( '%' === $placeholder[1] ) {
						return $placeholder[0];
					}
					if ( ! in_array( $placeholder[1], array( 'i', 's', 'd', 'f', 'b' ), true ) ) {
						throw new LogicException( 'Unsupported placeholder in a statement with binary values.' );
					}
					$position = $index++;
					if ( 'b' !== $placeholder[1] ) {
						return $placeholder[0];
					}
					if ( ! isset( $args[ $position ] ) || ! is_string( $args[ $position ] ) ) {
						throw new LogicException( 'A binary placeholder requires a string value.' );
					}
					$args[ $position ] = bin2hex( $args[ $position ] );
					return 'UNHEX(%s)';
				},
				$sql
			);
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL templates are private infrastructure contracts; all variable values are arguments.
		return (string) $this->wpdb->prepare( $sql, $args );
	}
}
