<?php
/**
 * The fixed form of a form draft and of a published form version.
 *
 * @package UOP
 */

namespace UOP\Domain\Forms;

use InvalidArgumentException;
use UOP\Core\PublicId;
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\Profiles\FieldRules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A form is a declared list of known field types and conditions, never markup or code. */
final class FormSchema {
	/**
	 * Largest size of a draft or version as stored, in bytes.
	 */
	public const MAX_BYTES = 262144;
	/**
	 * Largest number of fields of one form.
	 */
	public const MAX_FIELDS = 100;

	/**
	 * Properties an author may set on a field.
	 */
	private const PROPERTIES = array( 'key', 'type', 'label', 'required', 'options', 'visible_when', 'consent_definition_public_id' );

	/**
	 * Comparisons that read an amount.
	 */
	public const AMOUNT_OPS = array( 'lt', 'lte', 'gt', 'gte' );
	/**
	 * Comparisons that read a calendar date.
	 */
	public const DATE_OPS = array( 'date_before', 'date_after' );

	/**
	 * Check a draft as an author may send it. What the server adds on publishing is not allowed here.
	 *
	 * A draft may have no field yet: a form is created first and filled then (ADR 321 no. 2). Only a version
	 * that is published needs one.
	 *
	 * @param array<string, mixed> $schema Draft.
	 * @throws InvalidArgumentException For unknown properties, invalid fields or conditions, and a draft that is too large.
	 */
	public function validate_draft( array $schema ): void {
		$this->validate_envelope( $schema );
		$keys     = array();
		$consents = array();
		$engine   = new ConditionEngine();
		foreach ( $schema['fields'] as $field ) {
			$this->validate_field( $field, $engine );
			$key = (string) $field['key'];
			if ( isset( $keys[ $key ] ) ) {
				throw new InvalidArgumentException( 'Duplicate field key.' );
			}
			$keys[ $key ] = true;
			if ( 'consent' === $field['type'] ) {
				$consent = PublicId::from_string( $field['consent_definition_public_id'] )->to_string();
				if ( isset( $consents[ $consent ] ) ) {
					throw new InvalidArgumentException( 'Consent definition may appear only once per form version.' );
				}
				$consents[ $consent ] = true;
			}
		}
		$this->validate_references( $schema );
	}

	/**
	 * Say what keeps a stored draft from being valid, field by field, for a page that lets an author repair it.
	 *
	 * @param array<string, mixed> $schema Draft whose field list is a list.
	 * @return array{form: ?string, fields: array<int, string>} The refusal of the draft as a whole, or null for a
	 *               valid one; and, by position in the list, the refusal of every field that is invalid on its own
	 *               or breaks a rule together with another field: a condition that reads what it cannot read, a key
	 *               or a consent text two fields share, and, when nothing else is wrong, a circle of conditions.
	 */
	public function problems( array $schema ): array {
		$found  = array(
			'form'   => null,
			'fields' => array(),
		);
		$engine = new ConditionEngine();
		$fields = is_array( $schema['fields'] ?? null ) ? array_values( $schema['fields'] ) : array();
		foreach ( $fields as $position => $field ) {
			try {
				$this->validate_field( $field, $engine );
			} catch ( InvalidArgumentException $refusal ) {
				$found['fields'][ $position ] = $refusal->getMessage();
			}
		}
		// What one field says about another is put down to the field that says it, and what two fields share to
		// both. Only fields that are valid on their own are asked; the others are named already.
		$alone  = $found['fields'];
		$types  = array();
		$shared = array();
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && is_string( $field['key'] ?? null ) && is_string( $field['type'] ?? null ) ) {
				$types[ $field['key'] ] = $field['type'];
			}
		}
		foreach ( $fields as $position => $field ) {
			if ( isset( $alone[ $position ] ) ) {
				continue;
			}
			$shared['Duplicate field key.'][ $field['key'] ][] = $position;
			if ( 'consent' === $field['type'] ) {
				$shared['Consent definition may appear only once per form version.'][ PublicId::from_string( $field['consent_definition_public_id'] )->to_string() ][] = $position;
			}
			try {
				$this->validate_answers_read( $field, $types );
			} catch ( InvalidArgumentException $refusal ) {
				$found['fields'][ $position ] = $refusal->getMessage();
			}
		}
		foreach ( $shared as $refusal => $groups ) {
			foreach ( $groups as $positions ) {
				foreach ( count( $positions ) > 1 ? $positions : array() as $position ) {
					$found['fields'][ $position ] ??= $refusal;
				}
			}
		}
		if ( ! $found['fields'] ) {
			// What is left is a circle of conditions. Every field on it is part of it.
			foreach ( self::circle( $fields, $engine ) as $position ) {
				$found['fields'][ $position ] = 'Circular form condition dependency.';
			}
		}
		ksort( $found['fields'] );
		try {
			$this->validate_draft( $schema );
		} catch ( InvalidArgumentException $refusal ) {
			$found['form'] = $refusal->getMessage();
		}
		return $found;
	}

	/**
	 * List the fields whose condition leads back to the field itself, directly or through other fields.
	 *
	 * @param list<array<string, mixed>> $fields Fields that are valid on their own, with keys of their own.
	 * @param ConditionEngine            $engine Rules for conditions.
	 * @return list<int> Positions.
	 */
	private static function circle( array $fields, ConditionEngine $engine ): array {
		$edges = array();
		foreach ( $fields as $field ) {
			$edges[ $field['key'] ] = array();
			foreach ( isset( $field['visible_when'] ) ? $engine->references( $field['visible_when'] ) : array() as $reference ) {
				if ( 'registration' === $reference['source'] ) {
					$edges[ $field['key'] ][ $reference['field'] ] = true;
				}
			}
		}
		$found = array();
		foreach ( $fields as $position => $field ) {
			// Everything the field reaches; the field is on a circle when it reaches itself.
			$reached = array();
			$open    = array_keys( $edges[ $field['key'] ] );
			while ( $open ) {
				$key = (string) array_pop( $open );
				if ( isset( $reached[ $key ] ) ) {
					continue;
				}
				$reached[ $key ] = true;
				foreach ( array_keys( $edges[ $key ] ?? array() ) as $next ) {
					$open[] = $next;
				}
			}
			if ( isset( $reached[ $field['key'] ] ) ) {
				$found[] = $position;
			}
		}
		return $found;
	}

	/**
	 * Check what holds a draft together: version, field list and size.
	 *
	 * @param array<string, mixed> $schema Draft.
	 * @throws InvalidArgumentException For another shape, too many fields or a draft that is too large.
	 */
	private function validate_envelope( array $schema ): void {
		if ( count( $schema ) !== 2 || ! array_key_exists( 'schema_version', $schema ) || ! array_key_exists( 'fields', $schema ) || 1 !== $schema['schema_version']
			|| ! is_array( $schema['fields'] ) || ! array_is_list( $schema['fields'] )
			|| count( $schema['fields'] ) > self::MAX_FIELDS ) {
			throw new InvalidArgumentException( 'Invalid V1 form draft envelope.' );
		}
		$json = json_encode( $schema ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The rules of the domain do not depend on WordPress.
		if ( false === $json ) {
			throw new InvalidArgumentException( 'The form holds something that cannot be stored.' );
		}
		if ( strlen( $json ) > self::MAX_BYTES ) {
			throw new InvalidArgumentException( 'The form is too large.' );
		}
	}

	/**
	 * Check one field on its own: its properties, its condition as a tree, and its reference to a consent text.
	 *
	 * @param mixed           $field  Field as the draft holds it.
	 * @param ConditionEngine $engine Rules for conditions.
	 * @throws InvalidArgumentException For a field that is invalid whatever the rest of the form says.
	 */
	private function validate_field( mixed $field, ConditionEngine $engine ): void {
		if ( ! is_array( $field ) || array_diff( array_keys( $field ), self::PROPERTIES ) || ! is_bool( $field['required'] ?? null ) ) {
			throw new InvalidArgumentException( 'Form field properties are not allowed.' );
		}
		// Only what a form field shares with a profile field. The rules for the date of birth of the
		// profile (ADR 312) do not apply to a field of a form that happens to have the same key.
		FieldRules::validate_basics( $field );
		if ( array_key_exists( 'visible_when', $field ) ) {
			if ( ! is_array( $field['visible_when'] ) ) {
				throw new InvalidArgumentException( 'Invalid conditional visibility AST.' );
			}
			$engine->validate( $field['visible_when'] );
		}
		if ( 'consent' === $field['type'] ) {
			if ( empty( $field['consent_definition_public_id'] ) || ! is_string( $field['consent_definition_public_id'] ) ) {
				throw new InvalidArgumentException( 'Consent field requires a stable definition reference.' );
			}
			PublicId::from_string( $field['consent_definition_public_id'] );
		} elseif ( array_key_exists( 'consent_definition_public_id', $field ) ) {
			throw new InvalidArgumentException( 'Only consent fields may reference consent definitions.' );
		}
	}

	/**
	 * Check a version as it is stored on publishing: a valid draft in which every consent field
	 * names the exact version of the consent text, and no other field does.
	 *
	 * @param array<string, mixed> $schema Version to store.
	 * @throws InvalidArgumentException When the version is not a valid draft with pinned consent versions, or has no field.
	 */
	public function validate_published( array $schema ): void {
		if ( ! is_array( $schema['fields'] ?? null ) || ! array_is_list( $schema['fields'] ) ) {
			throw new InvalidArgumentException( 'Invalid V1 form draft envelope.' );
		}
		if ( ! $schema['fields'] ) {
			throw new InvalidArgumentException( 'A form without fields cannot be published.' );
		}
		foreach ( $schema['fields'] as $index => $field ) {
			if ( ! is_array( $field ) ) {
				throw new InvalidArgumentException( 'Form field properties are not allowed.' );
			}
			$pinned = array_key_exists( 'consent_version_public_id', $field );
			if ( ( 'consent' === ( $field['type'] ?? null ) ) !== $pinned ) {
				throw new InvalidArgumentException( 'Exactly the consent fields name a version of the consent text.' );
			}
			if ( $pinned ) {
				if ( ! is_string( $field['consent_version_public_id'] ) ) {
					throw new InvalidArgumentException( 'Exactly the consent fields name a version of the consent text.' );
				}
				PublicId::from_string( $field['consent_version_public_id'] );
				unset( $schema['fields'][ $index ]['consent_version_public_id'] );
			}
		}
		$this->validate_draft( $schema );
	}

	/**
	 * List the profile fields the conditions of a draft read.
	 *
	 * @param array<string, mixed> $schema Validated draft.
	 * @return array<string, bool> Field key => whether an age rule reads the field.
	 */
	public function profile_references( array $schema ): array {
		$engine = new ConditionEngine();
		$found  = array();
		foreach ( $schema['fields'] as $field ) {
			if ( ! isset( $field['visible_when'] ) ) {
				continue;
			}
			foreach ( $engine->references( $field['visible_when'] ) as $reference ) {
				if ( 'profile' === $reference['source'] ) {
					$found[ $reference['field'] ] = ( $found[ $reference['field'] ] ?? false ) || in_array( $reference['operator'], ConditionEngine::AGE_OPS, true );
				}
			}
		}
		return $found;
	}

	/**
	 * List the comparisons the conditions of a draft make with fields of the profile.
	 *
	 * @param array<string, mixed> $schema Validated draft.
	 * @return array<string, list<string>> Field key => operators, each once.
	 */
	public function profile_operators( array $schema ): array {
		$engine = new ConditionEngine();
		$found  = array();
		foreach ( $schema['fields'] as $field ) {
			foreach ( isset( $field['visible_when'] ) ? $engine->references( $field['visible_when'] ) : array() as $reference ) {
				if ( 'profile' === $reference['source'] && ! in_array( $reference['operator'], $found[ $reference['field'] ] ?? array(), true ) ) {
					$found[ $reference['field'] ][] = $reference['operator'];
				}
			}
		}
		return $found;
	}

	/**
	 * Tell whether a comparison can ever say anything about a field of a type (ADR 321 no. 6).
	 *
	 * "Less than" reads an amount and "before" a calendar date. On a field of another type the result is
	 * always unknown, and a field with such a condition would never be shown.
	 *
	 * @param string $operator Operator of a predicate.
	 * @param string $type     Type of the field the predicate reads.
	 * @return bool
	 */
	public static function operator_fits( string $operator, string $type ): bool {
		if ( in_array( $operator, self::AMOUNT_OPS, true ) ) {
			return 'number' === $type;
		}
		return ! in_array( $operator, self::DATE_OPS, true ) || 'date' === $type;
	}

	/**
	 * Validate that registration conditions reference existing, non-consent
	 * fields with a comparison that fits their type, and that conditional visibility has no cycles.
	 *
	 * @param array<string, mixed> $schema Validated form draft.
	 * @throws InvalidArgumentException For a missing reference, a comparison that does not fit, or a cyclic graph.
	 */
	private function validate_references( array $schema ): void {
		$types = array();
		foreach ( $schema['fields'] as $field ) {
			$types[ $field['key'] ] = $field['type'];
		}
		$edges = array();
		foreach ( $schema['fields'] as $field ) {
			$this->validate_answers_read( $field, $types );
			$edges[ $field['key'] ] = array();
			foreach ( isset( $field['visible_when'] ) ? ( new ConditionEngine() )->references( $field['visible_when'] ) : array() as $reference ) {
				if ( 'registration' === $reference['source'] ) {
					$edges[ $field['key'] ][] = $reference['field'];
				}
			}
		}
		$visiting = array();
		$visited  = array();
		foreach ( array_keys( $edges ) as $key ) {
			$this->check_cycle( $key, $edges, $visiting, $visited );
		}
	}

	/**
	 * Check the answers of the form that the condition of a field reads: each exists, is no consent, and
	 * is of a type the comparison can say something about.
	 *
	 * @param array<string, mixed>  $field Field that is valid on its own.
	 * @param array<string, string> $types Types of the fields of the form by key.
	 * @throws InvalidArgumentException For a missing or consent field, and for a comparison that does not fit.
	 */
	private function validate_answers_read( array $field, array $types ): void {
		foreach ( isset( $field['visible_when'] ) ? ( new ConditionEngine() )->references( $field['visible_when'] ) : array() as $reference ) {
			if ( 'registration' !== $reference['source'] ) {
				continue;
			}
			if ( ! isset( $types[ $reference['field'] ] ) || 'consent' === $types[ $reference['field'] ] ) {
				throw new InvalidArgumentException( 'Condition references an unknown or consent form field.' );
			}
			if ( ! self::operator_fits( $reference['operator'], $types[ $reference['field'] ] ) ) {
				throw new InvalidArgumentException( 'A comparison does not fit the type of the field it reads.' );
			}
		}
	}

	/**
	 * Detect direct and indirect cycles in a bounded dependency graph.
	 *
	 * @param string                      $key      Current field.
	 * @param array<string, list<string>> $edges    Directed field dependencies.
	 * @param array<string, bool>         $visiting Nodes on recursion path.
	 * @param array<string, bool>         $visited  Completed nodes.
	 * @throws InvalidArgumentException When a dependency cycle exists.
	 */
	private function check_cycle( string $key, array $edges, array &$visiting, array &$visited ): void {
		if ( isset( $visited[ $key ] ) ) {
			return;
		}
		if ( isset( $visiting[ $key ] ) ) {
			throw new InvalidArgumentException( 'Circular form condition dependency.' );
		}
		$visiting[ $key ] = true;
		foreach ( $edges[ $key ] as $dependency ) {
			$this->check_cycle( $dependency, $edges, $visiting, $visited );
		}
		unset( $visiting[ $key ] );
		$visited[ $key ] = true;
	}
}
