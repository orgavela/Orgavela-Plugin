<?php
/**
 * The answers to a published form, as the server reads them.
 *
 * @package UOP
 */

namespace UOP\Domain\Registrations;

use InvalidArgumentException;
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\Profiles\FieldRules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which question is asked is decided here and nowhere else: from the conditions of the form, from facts
 * about the person that the server loaded itself, and from the answers to the questions that are asked.
 * A condition that is not certainly met does not ask its question (ADR 312).
 *
 * An answer is stored in the exact form of its type, the same form a value of the profile has. A question
 * that is not asked takes no answer, and a question the form does not have is refused as a whole.
 */
final class Answers {
	/**
	 * The question is asked, has to be answered and is not.
	 */
	public const REQUIRED = 'required';
	/**
	 * The answer does not fit the type of the question.
	 */
	public const INVALID = 'invalid';
	/**
	 * The question is not asked of this person, and an answer came all the same.
	 */
	public const NOT_ASKED = 'not_asked';

	/**
	 * Read the answers to a published form.
	 *
	 * @param array<string, mixed> $schema   Published version of the form, as stored.
	 * @param array<mixed>         $answers  Answers by key of the question; a missing key is no answer.
	 * @param array<string, mixed> $profile  Facts about the person by key of the profile field, in the types the conditions expect.
	 * @param array<string, mixed> $contexts Start and time zone of the event, as the conditions expect them.
	 * @return array{asked: list<string>, fields: array<string, mixed>, values: array<string, list<array{slot:string,value:string|int,ordinal:int}>>, types: array<string, string>, problems: array<string, string>}
	 *               The keys of the questions that are asked, in the order of the form; the answers in their stored
	 *               form; the same answers as typed rows; the type of each answered question; and what is wrong, by
	 *               key of the question.
	 * @throws InvalidArgumentException For answers that are no list by key, and for an answer to a question the form
	 *                                  does not have or that is a consent.
	 */
	public function read( array $schema, array $answers, array $profile, array $contexts ): array {
		$fields = array();
		foreach ( is_array( $schema['fields'] ?? null ) ? $schema['fields'] : array() as $field ) {
			if ( is_array( $field ) && is_string( $field['key'] ?? null ) && is_string( $field['type'] ?? null ) ) {
				$fields[ $field['key'] ] = $field;
			}
		}
		foreach ( array_keys( $answers ) as $key ) {
			// A consent is no answer: it is recorded with its text and version, by its own service.
			if ( ! is_string( $key ) || ! isset( $fields[ $key ] ) || 'consent' === $fields[ $key ]['type'] ) {
				throw new InvalidArgumentException( 'The answers name a question the form does not have.' );
			}
		}
		$engine = new ConditionEngine();
		$state  = array(
			'asked'    => array(),
			'fields'   => array(),
			'values'   => array(),
			'types'    => array(),
			'problems' => array(),
		);
		$done   = array();
		foreach ( array_keys( $fields ) as $key ) {
			$this->settle( (string) $key, $fields, $answers, $profile, $contexts, $engine, $state, $done, array() );
		}
		// Settled in the order the conditions need; handed back in the order of the form.
		$order = array_flip( array_keys( $fields ) );
		usort( $state['asked'], static fn ( string $a, string $b ): int => $order[ $a ] <=> $order[ $b ] );
		foreach ( array( 'fields', 'values', 'types', 'problems' ) as $part ) {
			uksort( $state[ $part ], static fn ( string $a, string $b ): int => $order[ $a ] <=> $order[ $b ] );
		}
		return $state;
	}

	/**
	 * Tell whether a value is no answer: nothing, a text of blanks, an empty choice.
	 *
	 * @param mixed $value Value as it came.
	 * @return bool
	 */
	public static function is_blank( mixed $value ): bool {
		return null === $value || array() === $value || ( is_string( $value ) && '' === trim( $value ) );
	}

	/**
	 * Decide one question, after the questions its condition reads.
	 *
	 * @param string                              $key      Key of the question.
	 * @param array<string, array<string, mixed>> $fields   Questions of the form by key.
	 * @param array<mixed>                        $answers  Answers as they came.
	 * @param array<string, mixed>                $profile  Facts about the person.
	 * @param array<string, mixed>                $contexts Start and time zone of the event.
	 * @param ConditionEngine                     $engine   Rules for conditions.
	 * @param array                               $state    Result so far.
	 * @phpstan-param array{asked: list<string>, fields: array<string, mixed>, values: array<string, list<array{slot:string,value:string|int,ordinal:int}>>, types: array<string, string>, problems: array<string, string>} $state
	 * @param array<string, bool>                 $done     Questions that are decided.
	 * @param array<string, bool>                 $path     Questions on the way here; a circle asks none of its questions.
	 */
	private function settle( string $key, array $fields, array $answers, array $profile, array $contexts, ConditionEngine $engine, array &$state, array &$done, array $path ): void {
		if ( isset( $done[ $key ] ) || isset( $path[ $key ] ) ) {
			return;
		}
		$field        = $fields[ $key ];
		$path[ $key ] = true;
		$asked        = true;
		if ( isset( $field['visible_when'] ) && is_array( $field['visible_when'] ) ) {
			try {
				foreach ( $engine->references( $field['visible_when'] ) as $reference ) {
					if ( 'registration' === $reference['source'] && isset( $fields[ $reference['field'] ] ) ) {
						$this->settle( $reference['field'], $fields, $answers, $profile, $contexts, $engine, $state, $done, $path );
					}
				}
				// Only the answers to questions that are asked count as facts; a circle leaves its questions undecided here.
				$asked = $engine->evaluate(
					$field['visible_when'],
					array(
						'profile'      => $profile,
						'registration' => $state['fields'],
					),
					$contexts
				);
			} catch ( InvalidArgumentException ) {
				// A condition that cannot be read asks nothing.
				$asked = false;
			}
		} elseif ( array_key_exists( 'visible_when', $field ) ) {
			$asked = false;
		}
		$done[ $key ] = true;
		$value        = $answers[ $key ] ?? null;
		if ( 'consent' === $field['type'] ) {
			return;
		}
		if ( ! $asked ) {
			if ( ! self::is_blank( $value ) ) {
				$state['problems'][ $key ] = self::NOT_ASKED;
			}
			return;
		}
		$state['asked'][] = $key;
		$required         = true === ( $field['required'] ?? false );
		if ( self::is_blank( $value ) ) {
			if ( $required ) {
				$state['problems'][ $key ] = self::REQUIRED;
			}
			return;
		}
		try {
			$rows = FieldRules::normalize( $field['type'], $value, is_array( $field['options'] ?? null ) ? array_values( $field['options'] ) : array() );
		} catch ( InvalidArgumentException ) {
			$state['problems'][ $key ] = self::INVALID;
			return;
		}
		// A box that has to be ticked is not answered by leaving it empty.
		if ( $required && 'checkbox' === $field['type'] && true !== $value ) {
			$state['problems'][ $key ] = self::REQUIRED;
			return;
		}
		$state['types'][ $key ]  = $field['type'];
		$state['values'][ $key ] = $rows;
		$state['fields'][ $key ] = match ( $field['type'] ) {
			'multiselect' => array_map( static fn ( array $row ): string => (string) $row['value'], $rows ),
			'checkbox'    => 1 === $rows[0]['value'],
			default       => (string) $rows[0]['value'],
		};
	}
}
