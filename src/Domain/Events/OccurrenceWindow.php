<?php
/**
 * One date of an event: local start and end with their offset, and the time zone of the event.
 *
 * @package UOP
 */

namespace UOP\Domain\Events;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Start and end are local times with the offset written out ("2026-10-25T02:30:00+02:00"). The offset
 * tells the two 02:30 of an autumn night apart and has to be the one the time zone has at that moment;
 * a time the clocks skip in spring does not exist and is refused. Stored is the moment in UTC.
 */
final readonly class OccurrenceWindow {
	/**
	 * Earliest and latest moment a date may have, in UTC. The database keeps dates from the year 1000 on;
	 * nothing is planned before the plugin existed or centuries ahead, and a slip of the pen is caught.
	 */
	private const EARLIEST = '2000-01-01 00:00:00';
	private const LATEST   = '2199-12-31 23:59:59';

	/**
	 * Check both times against the time zone.
	 *
	 * @param string $start Local start with offset.
	 * @param string $end   Local end with offset.
	 * @param string $zone  Name of the time zone of the event.
	 * @throws InvalidArgumentException When a time is malformed, does not exist there or the end is not after the start.
	 */
	public function __construct( public string $start, public string $end, public string $zone ) {
		if ( ! EventZone::is_known( $zone ) ) {
			throw new InvalidArgumentException( 'Unknown time zone.' );
		}
		$from = self::moment( $start, $zone );
		$to   = self::moment( $end, $zone );
		if ( $to <= $from ) {
			throw new InvalidArgumentException( 'A date has to end after it begins.' );
		}
	}

	/**
	 * Start as stored: UTC, without offset.
	 *
	 * @return string
	 */
	public function start_utc(): string {
		return self::moment( $this->start, $this->zone )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * End as stored: UTC, without offset.
	 *
	 * @return string
	 */
	public function end_utc(): string {
		return self::moment( $this->end, $this->zone )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Write a stored UTC time as the local time of the zone, with its offset.
	 *
	 * @param string $utc  Stored time, "YYYY-MM-DD HH:MM:SS".
	 * @param string $zone Name of the time zone.
	 * @return string|null Null when the stored time or the zone cannot be read.
	 */
	public static function local( string $utc, string $zone ): ?string {
		if ( ! EventZone::is_known( $zone ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $utc ) ) {
			return null;
		}
		$moment = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );
		if ( ! $moment || $moment->format( 'Y-m-d H:i:s' ) !== $utc ) {
			return null;
		}
		return $moment->setTimezone( new DateTimeZone( $zone ) )->format( 'Y-m-d\TH:i:sP' );
	}

	/**
	 * Add the offset of the zone to a local time entered without one, as a form field for date and time gives it.
	 *
	 * A time that occurs twice when the clocks are set back is read as the earlier of the two, in every zone.
	 *
	 * @param string $local Local time, "YYYY-MM-DDTHH:MM" or "YYYY-MM-DDTHH:MM:SS".
	 * @param string $zone  Name of the time zone.
	 * @return string|null Null for anything else, for a day the calendar does not have and for a time the clocks skip.
	 */
	public static function with_offset( string $local, string $zone ): ?string {
		if ( ! EventZone::is_known( $zone ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(?::[0-9]{2})?$/D', $local ) ) {
			return null;
		}
		$local = 16 === strlen( $local ) ? $local . ':00' : $local;
		// The digits read as if they were UTC: the moment meant is this one minus the offset of the zone.
		$naive = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s', $local, new DateTimeZone( 'UTC' ) );
		if ( ! $naive || $naive->format( 'Y-m-d\TH:i:s' ) !== $local ) {
			return null;
		}
		$place   = new DateTimeZone( $zone );
		$digits  = $naive->getTimestamp();
		$offsets = array();
		// Offsets lie between -12 and +14 hours, so the moment meant lies in this window. Every offset the zone
		// has in it is tried; asked hour by hour, none is missed that lasts an hour.
		for ( $hours = -15; $hours <= 13; ++$hours ) {
			$offsets[ $place->getOffset( $naive->setTimestamp( $digits + 3600 * $hours ) ) ] = true;
		}
		$earliest = null;
		foreach ( array_keys( $offsets ) as $offset ) {
			$moment = $naive->setTimestamp( $digits - $offset )->setTimezone( $place );
			// Kept when the clock of the zone shows exactly the digits given at that moment.
			if ( $moment->format( 'Y-m-d\TH:i:s' ) === $local && ( null === $earliest || $moment < $earliest ) ) {
				$earliest = $moment;
			}
		}
		return $earliest?->format( 'Y-m-d\TH:i:sP' );
	}

	/**
	 * Read one local time with its offset, check it against the zone and write it as stored: UTC, without offset.
	 *
	 * @param string $input Local time with offset.
	 * @param string $zone  Name of the time zone.
	 * @return string
	 * @throws InvalidArgumentException When the zone is unknown or the time is malformed, out of range or does not exist there.
	 */
	public static function instant( string $input, string $zone ): string {
		if ( ! EventZone::is_known( $zone ) ) {
			throw new InvalidArgumentException( 'Unknown time zone.' );
		}
		return self::moment( $input, $zone )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Read one local time and make sure it exists in the zone with exactly this offset.
	 *
	 * @param string $input Local time with offset.
	 * @param string $zone  Name of the time zone.
	 * @return DateTimeImmutable The moment in UTC.
	 * @throws InvalidArgumentException When the time is malformed, out of range or does not exist there.
	 */
	private static function moment( string $input, string $zone ): DateTimeImmutable {
		if ( ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2}$/D', $input ) ) {
			throw new InvalidArgumentException( 'A local time with its offset is required.' );
		}
		$moment = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $input );
		if ( ! $moment ) {
			throw new InvalidArgumentException( 'A local time with its offset is required.' );
		}
		$utc = $moment->setTimezone( new DateTimeZone( 'UTC' ) );
		// Written back in the zone, the time has to read exactly as given: this refuses a 31 February,
		// a time the clocks skip and an offset the zone does not have at that moment.
		if ( $utc->setTimezone( new DateTimeZone( $zone ) )->format( 'Y-m-d\TH:i:sP' ) !== $input ) {
			throw new InvalidArgumentException( 'This local time does not exist in the time zone.' );
		}
		$stored = $utc->format( 'Y-m-d H:i:s' );
		if ( $stored < self::EARLIEST || $stored > self::LATEST ) {
			throw new InvalidArgumentException( 'The date is outside the years 2000 to 2199.' );
		}
		return $utc;
	}
}
