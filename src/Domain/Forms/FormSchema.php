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
	 * Check a draft as an author may send it. What the server adds on publishing is not allowed here.
	 *
	 * @param array<string, mixed> $schema Draft.
	 * @throws InvalidArgumentException For unknown properties, invalid fields or conditions, and a draft that is too large.
	 */
	public function validate_draft( array $schema ): void {
		if ( count( $schema ) !== 2 || ! array_key_exists( 'schema_version', $schema ) || ! array_key_exists( 'fields', $schema ) || 1 !== $schema['schema_version']
			|| ! is_array( $schema['fields'] ) || ! array_is_list( $schema['fields'] )
			|| ! $schema['fields'] || count( $schema['fields'] ) > self::MAX_FIELDS ) {
			throw new InvalidArgumentException( 'Invalid V1 form draft envelope.' );
		}
		$json = json_encode( $schema ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The rules of the domain do not depend on WordPress.
		if ( false === $json ) {
			throw new InvalidArgumentException( 'The form holds something that cannot be stored.' );
		}
		if ( strlen( $json ) > self::MAX_BYTES ) {
			throw new InvalidArgumentException( 'The form is too large.' );
		}
		$keys     = array();
		$consents = array();
		$engine   = new ConditionEngine();
		foreach ( $schema['fields'] as $field ) {
			if ( ! is_array( $field ) || array_diff( array_keys( $field ), array( 'key', 'type', 'label', 'required', 'options', 'visible_when', 'consent_definition_public_id' ) )
				|| ! is_bool( $field['required'] ?? null ) ) {
				throw new InvalidArgumentException( 'Form field properties are not allowed.' );
			}
			// Only what a form field shares with a profile field. The rules for the date of birth of the
			// profile (ADR 312) do not apply to a field of a form that happens to have the same key.
			FieldRules::validate_basics( $field );
			$key = (string) $field['key'];
			if ( isset( $keys[ $key ] ) ) {
				throw new InvalidArgumentException( 'Duplicate field key.' );
			}
			$keys[ $key ] = true;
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
				$consent = PublicId::from_string( $field['consent_definition_public_id'] )->to_string();
				if ( isset( $consents[ $consent ] ) ) {
					throw new InvalidArgumentException( 'Consent definition may appear only once per form version.' );
				}
				$consents[ $consent ] = true;
			} elseif ( array_key_exists( 'consent_definition_public_id', $field ) ) {
				throw new InvalidArgumentException( 'Only consent fields may reference consent definitions.' );
			}
		}
		$this->validate_references( $schema, $keys );
	}

	/**
	 * Check a version as it is stored on publishing: a valid draft in which every consent field
	 * names the exact version of the consent text, and no other field does.
	 *
	 * @param array<string, mixed> $schema Version to store.
	 * @throws InvalidArgumentException When the version is not a valid draft with pinned consent versions.
	 */
	public function validate_published( array $schema ): void {
		if ( ! is_array( $schema['fields'] ?? null ) || ! array_is_list( $schema['fields'] ) ) {
			throw new InvalidArgumentException( 'Invalid V1 form draft envelope.' );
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
	 * Validate that registration conditions reference existing, non-consent
	 * fields and that conditional visibility has no cycles.
	 *
	 * @param array<string, mixed> $schema Validated form draft.
	 * @param array<string, bool>  $keys   Form field identities.
	 * @throws InvalidArgumentException For a missing reference or cyclic graph.
	 */
	private function validate_references( array $schema, array $keys ): void {
		$types = array();
		foreach ( $schema['fields'] as $field ) {
			$types[ $field['key'] ] = $field['type'];
		}
		$edges = array();
		foreach ( $schema['fields'] as $field ) {
			$key           = $field['key'];
			$edges[ $key ] = array();
			if ( isset( $field['visible_when'] ) ) {
				foreach ( ( new ConditionEngine() )->references( $field['visible_when'] ) as $reference ) {
					if ( 'registration' === $reference['source'] ) {
						$edges[ $key ][] = $reference['field'];
					}
				}
			}
			foreach ( $edges[ $key ] as $reference ) {
				if ( ! isset( $keys[ $reference ] ) || 'consent' === $types[ $reference ] ) {
					throw new InvalidArgumentException( 'Condition references an unknown or consent form field.' );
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
