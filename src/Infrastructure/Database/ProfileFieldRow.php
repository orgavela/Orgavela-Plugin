<?php
/**
 * Reading a stored profile field as a definition.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Works on a row that was read for an organization already; it reads nothing itself. */
final class ProfileFieldRow {
	/**
	 * Turn a stored row into the definition FieldRules reads, with every property set.
	 *
	 * @param array<string, mixed> $row Row as ProfileFieldRepository::lock() and all() return it.
	 * @return array<string, mixed>
	 */
	public static function definition( array $row ): array {
		$settings = json_decode( (string) $row['settings_json'], true, 32 );
		return array(
			'key'               => (string) $row['field_key'],
			'type'              => (string) $row['data_type'],
			'label'             => (string) $row['label'],
			'sensitivity'       => (string) $row['sensitivity'],
			'subject_view'      => (bool) $row['subject_view'],
			'subject_edit'      => (bool) $row['subject_edit'],
			'delegate_view'     => (bool) $row['delegate_view'],
			'delegate_edit'     => (bool) $row['delegate_edit'],
			'privacy_purpose'   => (string) $row['privacy_purpose'],
			'lawful_basis_note' => (string) $row['lawful_basis_note'],
			'retention_class'   => (string) $row['retention_class'],
			'options'           => is_array( $settings ) && is_array( $settings['options'] ?? null ) ? array_values( array_filter( $settings['options'], 'is_string' ) ) : array(),
		);
	}

	/**
	 * Name the state of a field in a few characters. A form sends it back, and a change is refused when the
	 * field looks different by then: the table has no counter of its own for that.
	 *
	 * @param array<string, mixed> $row Row as ProfileFieldRepository::lock() and all() return it.
	 * @return string
	 */
	public static function state( array $row ): string {
		return substr( hash( 'sha256', (string) wp_json_encode( array( self::definition( $row ), (string) $row['status'] ), JSON_THROW_ON_ERROR ) ), 0, 16 );
	}
}
