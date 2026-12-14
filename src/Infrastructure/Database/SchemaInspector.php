<?php
/**
 * Physical schema verification.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Checks columns, order, defaults, character sets, indexes, engine, collation and absence of physical FKs. */
final class SchemaInspector {
	/**
	 * Explicit database context.
	 *
	 * @param Connection     $db Connection.
	 * @param SchemaManifest $manifest Frozen definition.
	 * @param string         $prefix Site table prefix.
	 * @param string         $collation WordPress collation name.
	 */
	public function __construct( private Connection $db, private SchemaManifest $manifest, private string $prefix, private string $collation ) {}

	/**
	 * Verify one complete table.
	 *
	 * @param string $name Manifest key.
	 * @throws SchemaDriftException On any drift.
	 */
	public function verify_table( string $name ): void {
		$table = $this->prefix . $name;
		$meta  = $this->db->rows( 'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', array( $table ) );
		if ( ! $meta ) {
			$this->fail( 'Schema table is missing.', 'table_missing', $name );
		}
		if ( 1 !== count( $meta ) || 'InnoDB' !== $meta[0]['ENGINE'] || ( $this->collation && $this->collation !== $meta[0]['TABLE_COLLATION'] ) || ! str_starts_with( (string) $meta[0]['TABLE_COLLATION'], 'utf8mb4_' ) ) {
			$this->fail( 'Schema engine or collation drift.', 'engine_or_collation', $name );
		}
		$table_collation = (string) $meta[0]['TABLE_COLLATION'];
		$columns         = array();
		foreach ( $this->db->rows( 'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION', array( $table ) ) as $row ) {
			// A table default does not bind its columns: one latin1 column inside a
			// utf8mb4 table silently corrupts names. Binary columns report no character set.
			if ( null !== $row['CHARACTER_SET_NAME'] && ( 'utf8mb4' !== $row['CHARACTER_SET_NAME'] || $table_collation !== $row['COLLATION_NAME'] ) ) {
				$this->fail( 'Schema column character set or collation drift.', 'column_charset', $name );
			}
			$default = $row['COLUMN_DEFAULT'];
			// MariaDB can represent SQL NULL as the string NULL in information_schema.
			$default                        = null === $default || 'NULL' === $default ? null : trim( (string) $default, "'" );
			$columns[ $row['COLUMN_NAME'] ] = array(
				'type'     => SchemaManifest::normalize_type( (string) $row['COLUMN_TYPE'] ),
				'nullable' => 'YES' === $row['IS_NULLABLE'],
				'default'  => $default,
				'auto'     => str_contains( (string) $row['EXTRA'], 'auto_increment' ),
			);
		}
		$indexes = array();
		foreach ( $this->db->rows( 'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, COLLATION AS SORT_ORDER FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY INDEX_NAME, SEQ_IN_INDEX', array( $table ) ) as $row ) {
			if ( null !== $row['SUB_PART'] ) {
				$this->fail( 'Unexpected index prefix length.', 'index_prefix', $name );
			}
			// The manifest only declares ascending index parts; keyset pagination relies on it.
			if ( 'A' !== $row['SORT_ORDER'] ) {
				$this->fail( 'Unexpected index sort order.', 'index_order', $name );
			}
			$key                          = (string) $row['INDEX_NAME'];
			$indexes[ $key ]['unique']    = 0 === (int) $row['NON_UNIQUE'];
			$indexes[ $key ]['columns'][] = (string) $row['COLUMN_NAME'];
		}
		ksort( $indexes );
		$expected = $this->manifest->expected( $name );
		if ( $columns !== $expected['columns'] || $indexes !== $expected['indexes'] ) {
			$this->fail( 'Schema column or index drift.', 'column_or_index', $name );
		}
		$fks = $this->db->rows( 'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s', array( $table ) );
		if ( $fks ) {
			$this->fail( 'Physical foreign keys are not part of V1.', 'foreign_key', $name );
		}
	}

	/**
	 * Verify all tables and reject unexpected UOP tables.
	 *
	 * @throws SchemaDriftException On unexpected tables.
	 */
	public function verify_all(): void {
		foreach ( array_keys( $this->manifest->tables() ) as $name ) {
			$this->verify_table( $name );
		}
		$actual = $this->db->rows( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, %d) = %s', array( strlen( $this->prefix ), $this->prefix ) );
		if ( count( $actual ) !== count( $this->manifest->tables() ) ) {
			throw new SchemaDriftException( 'Unexpected UOP table set.', 'table_set' );
		}
	}

	/**
	 * Report a deviation by stable reason code and manifest table key.
	 *
	 * @param string $message Stable English diagnostic.
	 * @param string $reason  Stable reason code.
	 * @param string $name    Manifest table key.
	 * @throws SchemaDriftException Always.
	 */
	private function fail( string $message, string $reason, string $name ): never {
		$drift = new SchemaDriftException( $message, $reason, $name );
		throw $drift;
	}
}
