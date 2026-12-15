<?php
/**
 * Bounded condition tree and the authoritative evaluation on the server.
 *
 * @package UOP
 */

namespace UOP\Domain\Conditions;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * No code, no unknown operator and no path taken from a request is ever executed.
 *
 * A condition has three possible results (ADR 312): true, false and unknown. Unknown is the
 * result of every comparison with a value that is not there or cannot be compared, and of an
 * age rule without a valid date of birth, start of the event or time zone. Negation keeps
 * unknown unknown. evaluate() answers true only for a result that is certainly true.
 *
 * Facts are handed over in the type of their field: a yes/no as bool, a text as string, a number
 * as int, float or decimal text ("172.500000"), a date as "YYYY-MM-DD", a multiple choice as a list
 * of non-empty strings. A value of another kind than the one a condition compares with is unknown.
 */
final class ConditionEngine {
	/**
	 * Allowed comparison operators.
	 */
	private const OPS = array( 'eq', 'neq', 'in', 'not_in', 'exists', 'empty', 'lt', 'lte', 'gt', 'gte', 'date_before', 'date_after', 'age_lt_at', 'age_gte_at' );
	/**
	 * A stored number as the number type writes it: up to 13 digits, up to 6 decimal places, no exponent.
	 */
	private const NUMBER = '/^-?(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,6})?$/D';
	/**
	 * Highest age an age rule can ask for; an older person is a typing error in the year of birth.
	 */
	public const MAX_AGE = 150;
	/**
	 * Age rules. They read the date of birth of the profile only (ADR 311).
	 */
	public const AGE_OPS = array( 'age_lt_at', 'age_gte_at' );
	/**
	 * The one profile field an age rule may read.
	 */
	public const BIRTH_DATE_FIELD = 'date_of_birth';

	/**
	 * Check the whole tree before anything is evaluated.
	 *
	 * @param array<string, mixed> $ast Tree with its schema version.
	 * @throws InvalidArgumentException For invalid nodes, limits or operators.
	 */
	public function validate( array $ast ): void {
		if ( 1 !== ( $ast['schema_version'] ?? null ) ) {
			throw new InvalidArgumentException( 'Condition schema version must equal one.' );
		}
		$count = 0;
		$node  = $ast;
		unset( $node['schema_version'] );
		$this->validate_node( $node, 0, $count );
	}

	/**
	 * Decide a condition from facts the server loaded itself.
	 *
	 * @param array<string, mixed> $ast      Condition tree.
	 * @param array                $facts    Values by source ("profile", "registration") and field key.
	 * @phpstan-param array<string, array<string, mixed>> $facts
	 * @param array                $contexts "event.start": start of the event in UTC, as "Y-m-d H:i:s" or with
	 *                                       an explicit offset ("Y-m-dTH:i:s+00:00"). "event.timezone": IANA
	 *                                       name of the zone the event takes place in.
	 * @phpstan-param array<string, mixed> $contexts
	 * @return bool True only when the condition is certainly met.
	 */
	public function evaluate( array $ast, array $facts, array $contexts = array() ): bool {
		$this->validate( $ast );
		unset( $ast['schema_version'] );
		return true === $this->evaluate_node( $ast, $facts, $contexts );
	}

	/**
	 * List the fields a tree reads.
	 *
	 * @param array<string, mixed> $ast Validated condition tree.
	 * @return list<array{source: string, field: string, operator: string}>
	 */
	public function references( array $ast ): array {
		unset( $ast['schema_version'] );
		$found = array();
		$this->collect( $ast, $found );
		return $found;
	}

	/**
	 * Walk a validated tree and collect its predicates.
	 *
	 * @param array<string, mixed> $node  Group, negation or predicate.
	 * @param array                $found Collected so far.
	 * @phpstan-param list<array{source: string, field: string, operator: string}> $found
	 */
	private function collect( array $node, array &$found ): void {
		foreach ( array( 'all', 'any' ) as $group ) {
			if ( isset( $node[ $group ] ) && is_array( $node[ $group ] ) ) {
				foreach ( $node[ $group ] as $child ) {
					if ( is_array( $child ) ) {
						$this->collect( $child, $found );
					}
				}
				return;
			}
		}
		if ( isset( $node['not'] ) && is_array( $node['not'] ) ) {
			$this->collect( $node['not'], $found );
			return;
		}
		if ( isset( $node['source'], $node['field'], $node['operator'] ) && is_string( $node['source'] ) && is_string( $node['field'] ) && is_string( $node['operator'] ) ) {
			$found[] = array(
				'source'   => $node['source'],
				'field'    => $node['field'],
				'operator' => $node['operator'],
			);
		}
	}

	/**
	 * Refuse unknown properties, oversized trees and invalid predicates.
	 *
	 * @param array<string, mixed> $node  One node.
	 * @param int                  $depth Current nesting.
	 * @param int                  $count Nodes so far.
	 * @throws InvalidArgumentException For an invalid tree.
	 */
	private function validate_node( array $node, int $depth, int &$count ): void {
		++$count;
		if ( $depth > 8 || $count > 100 ) {
			throw new InvalidArgumentException( 'Condition AST is too complex.' );
		}
		foreach ( array( 'all', 'any' ) as $group ) {
			if ( array_key_exists( $group, $node ) ) {
				if ( 1 !== count( $node ) || ! is_array( $node[ $group ] ) || ! array_is_list( $node[ $group ] ) || ! $node[ $group ] || count( $node[ $group ] ) > 25 ) {
					throw new InvalidArgumentException( 'Invalid condition group.' );
				}
				foreach ( $node[ $group ] as $child ) {
					if ( ! is_array( $child ) ) {
						throw new InvalidArgumentException( 'Invalid group child.' );
					}
					$this->validate_node( $child, $depth + 1, $count );
				}
				return;
			}
		}
		if ( array_key_exists( 'not', $node ) ) {
			if ( 1 !== count( $node ) || ! is_array( $node['not'] ) ) {
				throw new InvalidArgumentException( 'Invalid not node.' );
			}
			$this->validate_node( $node['not'], $depth + 1, $count );
			return;
		}
		$allowed = array( 'source', 'field', 'operator', 'value', 'context' );
		if ( array_diff( array_keys( $node ), $allowed ) || ! isset( $node['source'], $node['field'], $node['operator'] )
			|| ! in_array( $node['source'], array( 'profile', 'registration' ), true )
			|| ! is_string( $node['field'] ) || ! preg_match( '/^[a-z][a-z0-9_]{0,99}$/D', $node['field'] )
			|| ! in_array( $node['operator'], self::OPS, true ) ) {
			throw new InvalidArgumentException( 'Invalid condition predicate.' );
		}
		$op    = $node['operator'];
		$value = $node['value'] ?? null;
		if ( in_array( $op, array( 'exists', 'empty' ), true ) ) {
			if ( array_key_exists( 'value', $node ) ) {
				throw new InvalidArgumentException( 'Existence operators have no value.' );
			}
		} elseif ( ! array_key_exists( 'value', $node ) ) {
			throw new InvalidArgumentException( 'Operator requires a value.' );
		}
		if ( array_key_exists( 'value', $node ) ) {
			$json = json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The rules of the domain do not depend on WordPress.
			if ( false === $json || strlen( $json ) > 1000 ) {
				throw new InvalidArgumentException( 'Condition value is not a supported literal.' );
			}
		}
		// Each operator accepts only the kind of value it can compare.
		$valid = match ( $op ) {
			'exists', 'empty' => true,
			'eq', 'neq' => self::is_literal( $value ),
			'in', 'not_in' => is_array( $value ) && array_is_list( $value ) && array() !== $value && count( $value ) <= 100 && array() === array_filter( $value, static fn ( mixed $item ): bool => ! self::is_literal( $item ) ),
			'lt', 'lte', 'gt', 'gte' => is_int( $value ) || is_float( $value ),
			'date_before', 'date_after' => $this->date_valid( $value ),
			default => is_int( $value ) && $value >= 0 && $value <= self::MAX_AGE,
		};
		if ( ! $valid ) {
			throw new InvalidArgumentException( 'Condition value does not fit the operator.' );
		}
		$age = in_array( $op, self::AGE_OPS, true );
		if ( $age && ( 'profile' !== $node['source'] || self::BIRTH_DATE_FIELD !== $node['field'] || 'event.start' !== ( $node['context'] ?? null ) ) ) {
			throw new InvalidArgumentException( 'Age comparisons read the date of birth of the profile at the start of the event.' );
		}
		if ( ! $age && array_key_exists( 'context', $node ) ) {
			throw new InvalidArgumentException( 'Unexpected condition context.' );
		}
	}

	/**
	 * Tell whether a value is a single text, number or yes/no.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	private static function is_literal( mixed $value ): bool {
		return is_string( $value ) || is_int( $value ) || is_float( $value ) || is_bool( $value );
	}

	/**
	 * Evaluate one node of a validated tree.
	 *
	 * @param array<string, mixed> $node     Node.
	 * @param array                $facts    Values by source and field.
	 * @phpstan-param array<string, array<string, mixed>> $facts
	 * @param array                $contexts Start and time zone of the event.
	 * @phpstan-param array<string, mixed> $contexts
	 * @return bool|null Null is unknown and never a yes.
	 */
	private function evaluate_node( array $node, array $facts, array $contexts ): ?bool {
		if ( isset( $node['all'] ) ) {
			$unknown = false;
			foreach ( $node['all'] as $child ) {
				$result = $this->evaluate_node( $child, $facts, $contexts );
				if ( false === $result ) {
					return false;
				}
				$unknown = $unknown || null === $result;
			}
			return $unknown ? null : true;
		}
		if ( isset( $node['any'] ) ) {
			$unknown = false;
			foreach ( $node['any'] as $child ) {
				$result = $this->evaluate_node( $child, $facts, $contexts );
				if ( true === $result ) {
					return true;
				}
				$unknown = $unknown || null === $result;
			}
			return $unknown ? null : false;
		}
		if ( isset( $node['not'] ) ) {
			$result = $this->evaluate_node( $node['not'], $facts, $contexts );
			return null === $result ? null : ! $result;
		}
		$actual = $facts[ (string) $node['source'] ][ (string) $node['field'] ] ?? null;
		$target = $node['value'] ?? null;
		$op     = (string) $node['operator'];
		if ( is_array( $actual ) ) {
			// A choice of nothing but empty entries is no choice.
			$actual = array_values( array_filter( $actual, static fn ( mixed $item ): bool => null !== $item && '' !== $item ) );
		}
		$missing = null === $actual || '' === $actual || array() === $actual;
		if ( 'exists' === $op ) {
			return ! $missing;
		}
		if ( 'empty' === $op ) {
			return $missing;
		}
		if ( $missing ) {
			// Nothing can be said about a value that is not there.
			return null;
		}
		return match ( $op ) {
			'eq' => $this->equals( $actual, $target ),
			'neq' => self::negate( $this->equals( $actual, $target ) ),
			'in' => $this->among( $actual, $target ),
			'not_in' => self::negate( $this->among( $actual, $target ) ),
			'lt', 'lte', 'gt', 'gte' => $this->compare( $actual, $target, $op ),
			'date_before', 'date_after' => $this->compare_dates( $actual, $target, 'date_before' === $op ),
			'age_lt_at', 'age_gte_at' => $this->age_compare( $actual, $target, $contexts['event.start'] ?? null, $contexts['event.timezone'] ?? null, 'age_lt_at' === $op ),
			default => null,
		};
	}

	/**
	 * Negate a result, keeping unknown unknown.
	 *
	 * @param bool|null $result Result.
	 * @return bool|null
	 */
	private static function negate( ?bool $result ): ?bool {
		return null === $result ? null : ! $result;
	}

	/**
	 * Compare a stored value with a literal of the same kind. Numbers compare by amount, so the stored
	 * "12.500000" equals 12.5. Amounts are compared as floating point numbers: beyond about 15 significant
	 * digits two different decimals can compare equal.
	 *
	 * @param mixed $actual Stored value.
	 * @param mixed $target Literal of the condition.
	 * @return bool|null Unknown for a list of values, which only "in" and "not_in" can read, and for a stored
	 *                   value of another kind than the literal: a yes/no against a text, a text against a number.
	 */
	private function equals( mixed $actual, mixed $target ): ?bool {
		if ( is_bool( $target ) || is_bool( $actual ) ) {
			return is_bool( $target ) && is_bool( $actual ) ? $actual === $target : null;
		}
		if ( is_int( $target ) || is_float( $target ) ) {
			$amount = self::amount( $actual );
			return null === $amount ? null : (float) $target === $amount;
		}
		return is_string( $actual ) && is_string( $target ) ? $actual === $target : null;
	}

	/**
	 * Read a stored value as an amount.
	 *
	 * @param mixed $value Stored value.
	 * @return float|null Null for everything that is no number as the number type stores it. A text such as
	 *                    "01234", " 12" or "1e2" is a text, not a number.
	 */
	private static function amount( mixed $value ): ?float {
		if ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) {
			return (float) $value;
		}
		return is_string( $value ) && 1 === preg_match( self::NUMBER, $value ) ? (float) $value : null;
	}

	/**
	 * Tell whether a stored value, or at least one of several chosen values, is in a list.
	 *
	 * @param mixed $actual Stored value or list of chosen values.
	 * @param mixed $target Literals of the condition.
	 * @return bool|null
	 */
	private function among( mixed $actual, mixed $target ): ?bool {
		if ( ! is_array( $target ) ) {
			return null;
		}
		$unknown = false;
		foreach ( is_array( $actual ) ? $actual : array( $actual ) as $item ) {
			$comparable = false;
			foreach ( $target as $candidate ) {
				$equal = $this->equals( $item, $candidate );
				if ( true === $equal ) {
					return true;
				}
				$comparable = $comparable || false === $equal;
			}
			// A value that fits no entry of the list in kind is neither in the list nor certainly outside it.
			$unknown = $unknown || ! $comparable;
		}
		return $unknown ? null : false;
	}

	/**
	 * Compare two amounts.
	 *
	 * @param mixed  $actual Stored value.
	 * @param mixed  $target Number of the condition.
	 * @param string $op     Operator.
	 * @return bool|null Unknown when the stored value is no number.
	 */
	private function compare( mixed $actual, mixed $target, string $op ): ?bool {
		$amount = self::amount( $actual );
		if ( null === $amount || ( ! is_int( $target ) && ! is_float( $target ) ) ) {
			return null;
		}
		return match ( $op ) {
			'lt' => $amount < (float) $target,
			'lte' => $amount <= (float) $target,
			'gt' => $amount > (float) $target,
			default => $amount >= (float) $target,
		};
	}

	/**
	 * Compare two calendar dates in the form YYYY-MM-DD.
	 *
	 * @param mixed $actual Stored date.
	 * @param mixed $target Date of the condition.
	 * @param bool  $before Whether the stored date has to be the earlier one.
	 * @return bool|null Unknown when the stored value is no date.
	 */
	private function compare_dates( mixed $actual, mixed $target, bool $before ): ?bool {
		if ( ! $this->date_valid( $actual ) || ! $this->date_valid( $target ) ) {
			return null;
		}
		return $before ? $actual < $target : $actual > $target;
	}

	/**
	 * Compare the age a person has on the day the event starts, counted in the time zone of the event.
	 *
	 * A person born on 29 February has the birthday on 1 March in a year without that day.
	 *
	 * @param mixed $dob      Date of birth.
	 * @param mixed $target   Age in years.
	 * @param mixed $event_at Start of the event.
	 * @param mixed $zone     IANA name of the time zone of the event. A name that was renamed since
	 *                         ("Europe/Kiev") counts: a site keeps the name it was set up with.
	 * @param bool  $under    Whether the person has to be younger than the age.
	 * @return bool|null Unknown without a valid date of birth, start or time zone, for a date of birth after
	 *                   the event, and for an age nobody reaches.
	 */
	private function age_compare( mixed $dob, mixed $target, mixed $event_at, mixed $zone, bool $under ): ?bool {
		if ( ! is_string( $dob ) || ! $this->date_valid( $dob ) || ! is_int( $target ) || ! is_string( $event_at ) || ! is_string( $zone )
			|| ! in_array( $zone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) ) {
			return null;
		}
		$utc   = new DateTimeZone( 'UTC' );
		$start = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $event_at, $utc );
		if ( false === $start || $start->format( 'Y-m-d H:i:s' ) !== $event_at ) {
			$start = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $event_at );
			// No place on earth is more than 14 hours away from UTC.
			if ( false === $start || $start->format( 'Y-m-d\TH:i:sP' ) !== $event_at || abs( $start->getOffset() ) > 50400 ) {
				return null;
			}
		}
		$day = $start->setTimezone( new DateTimeZone( $zone ) )->format( 'Y-m-d' );
		if ( $day < $dob ) {
			return null;
		}
		$age = (int) substr( $day, 0, 4 ) - (int) substr( $dob, 0, 4 ) - ( substr( $day, 5 ) < substr( $dob, 5 ) ? 1 : 0 );
		if ( $age > self::MAX_AGE ) {
			// A year of birth such as 0014: typed wrongly, and not a proof of being an adult.
			return null;
		}
		return $under ? $age < $target : $age >= $target;
	}

	/**
	 * Tell whether a value is a real calendar date in the form YYYY-MM-DD.
	 *
	 * @param mixed $date Candidate.
	 * @return bool
	 */
	private function date_valid( mixed $date ): bool {
		if ( ! is_string( $date ) ) {
			return false;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $date;
	}
}
