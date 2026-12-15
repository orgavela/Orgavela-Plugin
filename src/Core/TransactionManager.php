<?php
/**
 * Complete transaction retry boundary.
 *
 * @package UOP
 */

namespace UOP\Core;

use Closure;
use LogicException;
use Throwable;
use UOP\Infrastructure\Database\Connection;
use UOP\Infrastructure\Database\DatabaseException;
use UOP\Infrastructure\Database\TransactionState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Nested business transactions are explicitly forbidden. */
final class TransactionManager {
	/**
	 * Errors after which the database has rolled the transaction back and asks for it to be started again.
	 *
	 * 1213 is a deadlock. 1020 is "Record has changed since last read": with innodb_snapshot_isolation, MariaDB
	 * refuses to lock a row that another session changed after this transaction first read. The setting is the
	 * default from 11.8 on and can be switched on in earlier versions. The new attempt reads the row as it is now
	 * and answers from that.
	 *
	 * @var list<int>
	 */
	private const RESTART = array( 1020, 1213 );

	/**
	 * Active transaction flag.
	 *
	 * @var bool
	 */
	private bool $active = false;
	/**
	 * Deferred callbacks for the current attempt only.
	 *
	 * @var list<Closure(): void>
	 */
	private array $callbacks = array();
	/**
	 * Deferred queue work for the current attempt; runs after the callbacks above.
	 *
	 * @var list<Closure(): void>
	 */
	private array $queue_work = array();

	/**
	 * Explicit retry and post-commit diagnostic seams.
	 *
	 * @param Connection $connection Database.
	 * @param Closure    $pause Jitter delay in microseconds.
	 * @param Closure    $diagnose Post-commit error handler.
	 * @phpstan-param Closure(int): void $pause
	 * @phpstan-param Closure(Throwable): void $diagnose
	 */
	public function __construct( private Connection $connection, private Closure $pause, private Closure $diagnose ) {}

	/**
	 * Execute once plus at most three complete retries after deadlock.
	 *
	 * @template T
	 * @param Closure $work Transactional work, without external side effects.
	 * @phpstan-param Closure(): T $work
	 * @return mixed
	 * @phpstan-return T
	 * @throws LogicException On nested transaction use, or when other code has a transaction open on the connection.
	 * @throws Throwable On business or database failure.
	 */
	public function run( Closure $work ): mixed {
		$state = TransactionState::for_connection( $this->connection );
		if ( $state->active ) {
			throw new LogicException( 'Nested business transactions are forbidden.' );
		}
		for ( $attempt = 0; ; ++$attempt ) {
			$this->refuse_foreign_transaction();
			// The check above is where a long-lived adapter moves to a new database session.
			// The state belongs to the session, so it is read again before anything is marked.
			$state = TransactionState::for_connection( $this->connection );
			if ( $state->active ) {
				throw new LogicException( 'Nested business transactions are forbidden.' );
			}
			$state->active    = true;
			$this->active     = true;
			$this->callbacks  = array();
			$this->queue_work = array();
			try {
				$this->connection->execute( 'START TRANSACTION' );
				$result = $work();
				$this->connection->execute( 'COMMIT' );
			} catch ( Throwable $error ) {
				$this->callbacks  = array();
				$this->queue_work = array();
				try {
					$this->connection->execute( 'ROLLBACK' );
				} finally {
					$this->active  = false;
					$state->active = false;
					$this->complete_attempt( $state );
				}
				if ( $error instanceof DatabaseException && in_array( $error->getCode(), self::RESTART, true ) && $attempt < 3 ) {
					( $this->pause )( random_int( 1000, 10000 ) );
					continue;
				}
				throw $error;
			}
			$this->active  = false;
			$state->active = false;
			$this->complete_attempt( $state );
			// Contract order: public post-commit hooks first, then the attempt to queue.
			$callbacks        = array_merge( $this->callbacks, $this->queue_work );
			$this->callbacks  = array();
			$this->queue_work = array();
			foreach ( $callbacks as $callback ) {
				try {
					$callback();
				} catch ( Throwable $error ) {
					try {
						( $this->diagnose )( $error );
					} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Diagnostics must not change successful command semantics.
						// Diagnostics cannot invalidate an already committed command.
					}
				}
			}
			return $result;
		}
	}

	/**
	 * Stop before START TRANSACTION would silently commit a transaction that other code
	 * has open on the same connection.
	 *
	 * The statement changes nothing: read-write is the default for the next transaction.
	 * The database refuses it with error 1568 while a transaction is in progress.
	 *
	 * @throws LogicException When another transaction is open on the connection.
	 * @throws DatabaseException On any other database failure.
	 */
	private function refuse_foreign_transaction(): void {
		try {
			$this->connection->execute( 'SET TRANSACTION READ WRITE' );
		} catch ( DatabaseException $error ) {
			if ( 1568 === $error->getCode() ) {
				throw new LogicException( 'Another transaction is open on this database connection.' );
			}
			throw $error;
		}
	}

	/**
	 * Invalidate transactional caches on either outcome, before public callbacks.
	 *
	 * @param TransactionState $state Shared connection state.
	 */
	private function complete_attempt( TransactionState $state ): void {
		foreach ( $state->take_completion() as $callback ) {
			try {
				$callback();
			} catch ( Throwable $error ) {
				try {
					( $this->diagnose )( $error );
				} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Preserve the commit/rollback outcome even if cache diagnostics fail.
					// Owned migration options also bypass cache on reads.
				}
			}
		}
	}

	/**
	 * Defer an infrastructure callback until successful commit.
	 *
	 * @param Closure $callback Callback.
	 * @phpstan-param Closure(): void $callback
	 * @throws LogicException If called outside a transaction.
	 */
	public function after_commit( Closure $callback ): void {
		if ( ! $this->active ) {
			throw new LogicException( 'Post-commit callbacks require an active transaction.' );
		}
		$this->callbacks[] = $callback;
	}

	/**
	 * Defer queue work until the commit has succeeded and the post-commit callbacks have run.
	 *
	 * @param Closure $callback Callback.
	 * @phpstan-param Closure(): void $callback
	 * @throws LogicException If called outside a transaction.
	 */
	public function after_hooks( Closure $callback ): void {
		if ( ! $this->active ) {
			throw new LogicException( 'Post-commit queue work requires an active transaction.' );
		}
		$this->queue_work[] = $callback;
	}
}
