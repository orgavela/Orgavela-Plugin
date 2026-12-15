<?php
/**
 * Rules for profile fields and form fields, and the exact form of their values.
 *
 * @package UOP
 */

namespace UOP\Domain\Profiles;

use InvalidArgumentException;
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Profile fields and form fields share one list of types and one validation of values. */
final class FieldRules {
	/**
	 * Largest number of options a choice field may offer.
	 */
	private const MAX_OPTIONS = 100;

	/**
	 * Protection levels, from the widest to the narrowest circle of readers.
	 */
	public const LEVELS = array( 'public', 'internal', 'personal', 'sensitive', 'medical' );

	/**
	 * Return the field types of version 1.
	 *
	 * @return list<string>
	 */
	public static function types(): array {
		return array( 'text', 'textarea', 'email', 'phone', 'number', 'date', 'select', 'radio', 'checkbox', 'multiselect', 'consent' );
	}

	/**
	 * Check what a profile field and a form field have in common: key, type, label and options.
	 *
	 * @param array<string, mixed> $definition Definition; other attributes are not looked at here.
	 * @throws InvalidArgumentException For an invalid key, type, label or list of options.
	 */
	public static function validate_basics( array $definition ): void {
		$key   = $definition['key'] ?? null;
		$type  = $definition['type'] ?? null;
		$label = $definition['label'] ?? null;
		if ( ! is_string( $key ) || ! preg_match( '/^[a-z][a-z0-9_]{0,99}$/D', $key )
			|| ! is_string( $type ) || ! in_array( $type, self::types(), true )
			|| ! is_string( $label ) || ! self::is_text( $label ) || '' === trim( $label ) || mb_strlen( $label ) > 191 ) {
			throw new InvalidArgumentException( 'Invalid profile field identity.' );
		}
		// A key that is present has to carry a list: "options": null is not the same as no options.
		$choices = array_key_exists( 'options', $definition ) ? $definition['options'] : array();
		$chooses = in_array( $type, array( 'select', 'radio', 'multiselect' ), true );
		if ( ! is_array( $choices ) || ! array_is_list( $choices ) || count( $choices ) > self::MAX_OPTIONS || ( ! $chooses && $choices ) ) {
			throw new InvalidArgumentException( 'Invalid options for the field type.' );
		}
		if ( $chooses && ! $choices ) {
			throw new InvalidArgumentException( 'Choice fields require options.' );
		}
		$seen = array();
		foreach ( $choices as $choice ) {
			if ( ! is_string( $choice ) || ! self::is_text( $choice ) || '' === $choice || mb_strlen( $choice ) > 100 || isset( $seen[ $choice ] ) ) {
				throw new InvalidArgumentException( 'Options must be unique short strings.' );
			}
			$seen[ $choice ] = true;
		}
	}

	/**
	 * Check every property an author may set on a profile field.
	 *
	 * @param array<string, mixed> $definition Definition with known attributes only.
	 * @throws InvalidArgumentException When an unknown or incompatible rule appears.
	 */
	public static function validate( array $definition ): void {
		$allowed = array( 'key', 'type', 'label', 'sensitivity', 'subject_view', 'subject_edit', 'delegate_view', 'delegate_edit', 'privacy_purpose', 'lawful_basis_note', 'retention_class', 'options' );
		if ( array_diff( array_keys( $definition ), $allowed ) ) {
			throw new InvalidArgumentException( 'Unknown field definition attribute.' );
		}
		self::validate_basics( $definition );
		if ( 'consent' === $definition['type'] ) {
			// A consent is recorded with its text and version, never as a value of the profile.
			throw new InvalidArgumentException( 'A consent is not a profile field.' );
		}
		// A profile field is shown in lists, forms and exports: its label and options are lines that show something,
		// its purpose is a line. A form field keeps the wider rule of validate_basics() until the form editor (0.3-F).
		if ( ! PlainText::is_line( $definition['label'] ) || ! PlainText::shows( $definition['label'] ) ) {
			throw new InvalidArgumentException( 'Invalid profile field identity.' );
		}
		foreach ( $definition['options'] ?? array() as $choice ) {
			if ( ! PlainText::is_line( $choice ) || ! PlainText::shows( $choice ) ) {
				throw new InvalidArgumentException( 'Options must be unique short strings.' );
			}
		}
		// A property that is present says something: null is not "as usual".
		$sensitivity = array_key_exists( 'sensitivity', $definition ) ? $definition['sensitivity'] : 'personal';
		if ( ! is_string( $sensitivity ) || ! in_array( $sensitivity, self::LEVELS, true ) ) {
			throw new InvalidArgumentException( 'Unknown sensitivity classification.' );
		}
		foreach ( array( 'subject_view', 'subject_edit', 'delegate_view', 'delegate_edit' ) as $flag ) {
			if ( array_key_exists( $flag, $definition ) && ! is_bool( $definition[ $flag ] ) ) {
				throw new InvalidArgumentException( 'Field policy flags must be boolean.' );
			}
		}
		// Nobody changes what they do not see: a page would show such a field as closed and close it on the next save.
		$complete = self::with_defaults( $definition );
		if ( ( $complete['subject_edit'] && ! $complete['subject_view'] ) || ( $complete['delegate_edit'] && ! $complete['delegate_view'] ) ) {
			throw new InvalidArgumentException( 'A field that can be changed can be seen.' );
		}
		// ADR 320 no. 7: the date of birth is at least personal, whoever defines it.
		if ( ConditionEngine::BIRTH_DATE_FIELD === $definition['key'] && in_array( $sensitivity, array( 'public', 'internal' ), true ) ) {
			throw new InvalidArgumentException( 'The date of birth is at least personal.' );
		}
		// ADR 311 and 312: the date of birth that age rules read is entered by the organization. Neither the
		// person nor a delegate may change it, and both settings have to say so; the defaults do not count.
		if ( ConditionEngine::BIRTH_DATE_FIELD === $definition['key']
			&& ( 'date' !== $definition['type'] || false !== ( $definition['subject_edit'] ?? null ) || false !== ( $definition['delegate_edit'] ?? null ) ) ) {
			throw new InvalidArgumentException( 'The date of birth for age rules is a date that neither the person nor a delegate may change.' );
		}
		foreach ( array(
			'privacy_purpose'   => 255,
			'lawful_basis_note' => 2000,
		) as $property => $limit ) {
			if ( isset( $definition[ $property ] ) && ( ! is_string( $definition[ $property ] ) || ! self::is_text( $definition[ $property ] ) || mb_strlen( $definition[ $property ] ) > $limit ) ) {
				throw new InvalidArgumentException( 'Invalid privacy metadata.' );
			}
		}
		// The purpose is one line; the note may have paragraphs and no other control character.
		if ( ( isset( $definition['privacy_purpose'] ) && ! PlainText::is_line( $definition['privacy_purpose'] ) )
			|| ( isset( $definition['lawful_basis_note'] ) && ( trim( $definition['lawful_basis_note'] ) !== $definition['lawful_basis_note'] || preg_match( '/[\x00-\x09\x0B-\x1F\x7F]/', $definition['lawful_basis_note'] ) ) ) ) {
			throw new InvalidArgumentException( 'Invalid privacy metadata.' );
		}
		// The retention class is the name a retention rule refers to, not free text.
		if ( isset( $definition['retention_class'] ) && ( ! is_string( $definition['retention_class'] ) || ! preg_match( '/^(?:[a-z][a-z0-9_]{0,63})?$/D', $definition['retention_class'] ) ) ) {
			throw new InvalidArgumentException( 'Invalid retention class.' );
		}
	}

	/**
	 * Fill in what a definition leaves open, in one place for every way a field is stored.
	 *
	 * A field is "personal" unless the definition says otherwise. The person sees and changes their own fields; a
	 * delegate sees and changes nothing that the definition does not open. An internal field is a note of the
	 * organization about the person: it is closed for the person unless the definition opens it.
	 *
	 * @param array<string, mixed> $definition Definition as validate() accepts it.
	 * @return array<string, mixed> The definition with every property set.
	 */
	public static function with_defaults( array $definition ): array {
		$open = 'internal' !== ( $definition['sensitivity'] ?? 'personal' );
		return array_merge(
			array(
				'sensitivity'       => 'personal',
				'subject_view'      => $open,
				'subject_edit'      => $open,
				'delegate_view'     => false,
				'delegate_edit'     => false,
				'privacy_purpose'   => '',
				'lawful_basis_note' => '',
				'retention_class'   => '',
				'options'           => array(),
			),
			$definition
		);
	}

	/**
	 * Turn a value into the exact columns it is stored in, without a lossy conversion to text.
	 *
	 * @param string $type    Frozen V1 type.
	 * @param mixed  $value   Raw typed input; null clears the field.
	 * @param array  $choices Validated choice values.
	 * @phpstan-param list<string> $choices
	 * @return list<array{slot:string,value:string|int,ordinal:int}>
	 * @throws InvalidArgumentException For invalid value type or representation.
	 */
	public static function normalize( string $type, mixed $value, array $choices = array() ): array {
		if ( ! in_array( $type, self::types(), true ) || 'consent' === $type ) {
			throw new InvalidArgumentException( 'Consent is recorded separately, not as a profile value.' );
		}
		if ( null === $value ) {
			return array();
		}
		if ( 'multiselect' === $type ) {
			if ( ! is_array( $value ) || count( $value ) > self::MAX_OPTIONS ) {
				throw new InvalidArgumentException( 'Invalid multiselect values.' );
			}
			$result = array();
			$seen   = array();
			foreach ( array_values( $value ) as $ordinal => $item ) {
				$normalized = self::normalize( 'select', $item, $choices );
				// Compared as texts: "1" and "01" are two choices.
				if ( isset( $seen[ $normalized[0]['value'] ] ) ) {
					throw new InvalidArgumentException( 'Invalid multiselect values.' );
				}
				$seen[ $normalized[0]['value'] ] = true;
				$result[]                        = array(
					'slot'    => 'value_string',
					'value'   => $normalized[0]['value'],
					'ordinal' => $ordinal,
				);
			}
			return $result;
		}
		if ( 'checkbox' === $type ) {
			if ( ! is_bool( $value ) ) {
				throw new InvalidArgumentException( 'Checkbox must be boolean.' );
			}
			return array(
				array(
					'slot'    => 'value_boolean',
					'value'   => $value ? 1 : 0,
					'ordinal' => 0,
				),
			);
		}
		if ( 'number' === $type ) {
			if ( ! is_int( $value ) && ! is_float( $value ) && ! is_string( $value ) ) {
				throw new InvalidArgumentException( 'Number must be numeric.' );
			}
			// A float is written in its shortest exact form, whatever the settings of PHP say about precision.
			$number = is_float( $value ) ? (string) json_encode( $value ) : (string) $value; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The rules of the domain do not depend on WordPress.
			if ( ! preg_match( '/^-?(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,6})?$/D', $number ) ) {
				throw new InvalidArgumentException( 'Number exceeds fixed decimal precision.' );
			}
			return array(
				array(
					'slot'    => 'value_decimal',
					'value'   => $number,
					'ordinal' => 0,
				),
			);
		}
		if ( ! is_string( $value ) || ! self::is_text( $value ) ) {
			throw new InvalidArgumentException( 'Text-like input must be a string.' );
		}
		if ( 'date' === $type ) {
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
			// Years before 1000 are outside what the database promises to store, and a typing error in practice.
			if ( ! $date || $date->format( 'Y-m-d' ) !== $value || $value < '1000-01-01' ) {
				throw new InvalidArgumentException( 'Invalid calendar date.' );
			}
			return array(
				array(
					'slot'    => 'value_date',
					'value'   => $value,
					'ordinal' => 0,
				),
			);
		}
		$limit = 'textarea' === $type ? 10000 : 191;
		if ( mb_strlen( $value ) > $limit || ( 'email' === $type && ! filter_var( $value, FILTER_VALIDATE_EMAIL ) )
			|| ( 'phone' === $type && ! preg_match( '/^[+0-9 ()\/-]{3,40}$/D', $value ) )
			|| ( in_array( $type, array( 'select', 'radio' ), true ) && ! in_array( $value, $choices, true ) ) ) {
			throw new InvalidArgumentException( 'Invalid profile field value.' );
		}
		return array(
			array(
				'slot'    => 'textarea' === $type ? 'value_text' : 'value_string',
				'value'   => $value,
				'ordinal' => 0,
			),
		);
	}

	/**
	 * Tell whether a string is valid UTF-8. The database would store anything else cut off or changed.
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	public static function is_text( string $value ): bool {
		return mb_check_encoding( $value, 'UTF-8' );
	}
}
