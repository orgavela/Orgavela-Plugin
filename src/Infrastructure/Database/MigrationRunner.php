<?php
/**
 * Serialized migration execution and failure reporting.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use Closure;
use RuntimeException;
use Throwable;
use UOP\Core\Clock;
use UOP\Core\SqlTime;
use UOP\Core\TransactionManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connection-scoped advisory locks survive DDL commits and release on connection loss. */
final class MigrationRunner {
	/**
	 * Bind migration infrastructure.
	 *
	 * @param Connection         $db Connection.
	 * @param MigrationState     $state Durable state.
	 * @param MigrationRegistry  $registry Ordered registry.
	 * @param TransactionManager $transactions Transaction manager.
	 * @param Closure            $environment Read-only gate.
	 * @param string             $lock_name Database and site-specific lock.
	 * @param Clock              $clock Time of attempts and failures.
	 * @phpstan-param Closure(): list<string> $environment
	 */
	public function __construct(
		private Connection $db,
		private MigrationState $state,
		private MigrationRegistry $registry,
		private TransactionManager $transactions,
		private Closure $environment,
		private string $lock_name,
		private Clock $clock
	) {}

	/**
	 * Resume after the last verified checkpoint.
	 *
	 * @throws RuntimeException If unsupported, busy, inconsistent, or a migration fails.
	 * @throws SchemaNewerThanCodeException If the database belongs to a newer plugin version; nothing is changed.
	 */
	public function run(): void {
		if ( ( $this->environment )() ) {
			throw new RuntimeException( 'Environment is unsupported; migration was not started.' );
		}
		$lock = $this->db->rows( 'SELECT GET_LOCK(%s, 0) AS acquired', array( $this->lock_name ) );
		if ( 1 !== (int) ( $lock[0]['acquired'] ?? 0 ) ) {
			throw new RuntimeException( 'Another migration runner is active.' );
		}
		$context  = null;
		$phase    = 'start';
		$version  = 0;
		$attempts = 1;
		try {
			$installed = (int) $this->state->read( 'uop_db_version', 0 );
			$version   = $installed;
			if ( $installed > $this->registry->latest() ) {
				throw new SchemaNewerThanCodeException( 'Schema downgrade is not supported.' );
			}
			$previous = $this->state->read( 'uop_migration_status', array() );
			if ( is_array( $previous ) && in_array( $previous['status'] ?? '', array( 'failed', 'running' ), true ) ) {
				$attempts = (int) ( $previous['attempts'] ?? 0 ) + 1;
			}
			if ( $installed === $this->registry->latest() ) {
				$phase = 'verify';
				foreach ( $this->registry->pending( $installed - 1 ) as $migration ) {
					$context = new MigrationContext( $this->state, $this->transactions, $installed );
					$migration->verify( $context );
				}
				$phase = 'versions';
				if ( $installed !== (int) $this->state->read( 'uop_data_version', 0 ) ) {
					throw new RuntimeException( 'Schema and data versions are inconsistent.' );
				}
				$this->state->write(
					'uop_migration_status',
					array(
						'status'  => 'complete',
						'version' => $installed,
					)
				);
			}
			foreach ( $this->registry->pending( $installed ) as $migration ) {
				$version = $migration->version();
				$phase   = 'apply';
				// The attempt is counted before any work, so a run that dies without
				// reaching the error handler still delays the next automatic attempt.
				$this->state->write(
					'uop_migration_status',
					array(
						'status'     => 'running',
						'version'    => $version,
						'attempts'   => $attempts,
						'started_at' => $this->now(),
					)
				);
				$context = new MigrationContext( $this->state, $this->transactions, $version );
				$migration->up( $context );
				$phase = 'verify';
				$migration->verify( $context );
				$phase = 'promote';
				$this->transactions->run(
					function () use ( $migration ): void {
						$this->state->write( 'uop_db_version', $migration->version() );
						$this->state->write( 'uop_data_version', $migration->version() );
						$this->state->write( 'uop_migration_progress_' . $migration->version(), array() );
						$this->state->write(
							'uop_migration_status',
							array(
								'status'  => 'complete',
								'version' => $migration->version(),
							)
						);
					}
				);
			}
		} catch ( SchemaNewerThanCodeException $error ) {
			// Not a failed migration: the stored status belongs to the newer version and stays as it is.
			throw $error;
		} catch ( Throwable $error ) {
			try {
				$owner = $this->db->rows( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID() AS owned', array( $this->lock_name ) );
				if ( 1 === (int) ( $owner[0]['owned'] ?? 0 ) ) {
					// Stable codes only: no exception message, SQL, values or trace.
					$this->state->write(
						'uop_migration_status',
						array(
							'status'     => 'failed',
							'version'    => $version,
							'step'       => $context?->current_step() ?? $phase,
							'reason'     => $error instanceof SchemaDriftException ? $error->reason() : 'exception',
							'table'      => $error instanceof SchemaDriftException ? $error->table() : '',
							'error_type' => get_class( $error ),
							'error_code' => $error->getCode(),
							'attempts'   => $attempts,
							'failed_at'  => $this->now(),
						)
					);
				}
			} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A lost connection cannot safely persist diagnostics; keep the original failure and checkpoint.
				// Never reconnect or overwrite a successor runner's state to log an error.
			}
			throw $error;
		} finally {
			try {
				$this->db->rows( 'SELECT RELEASE_LOCK(%s) AS released', array( $this->lock_name ) );
			} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Connection-owned locks are released by disconnect; preserve the original error.
				// No reconnect for cleanup.
			}
		}
	}

	/**
	 * Format the current UTC time for the stored status.
	 *
	 * @return string
	 */
	private function now(): string {
		return SqlTime::now( $this->clock );
	}
}
