<?php
namespace UOP\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UOP\Domain\Events\{EventZone, OccurrenceWindow};

/** Roadmap package 0.3-B, M3-05: dates of events are stored in UTC and checked against the time zone of the event. */
final class EventDomainTest extends TestCase {
    public function test_a_date_is_stored_in_utc(): void {
        $summer = new OccurrenceWindow('2026-07-20T19:00:00+02:00', '2026-07-20T21:00:00+02:00', 'Europe/Berlin');
        self::assertSame(['2026-07-20 17:00:00', '2026-07-20 19:00:00'], [$summer->start_utc(), $summer->end_utc()]);
        $winter = new OccurrenceWindow('2026-12-31T23:30:00+01:00', '2027-01-01T00:30:00+01:00', 'Europe/Berlin');
        self::assertSame(['2026-12-31 22:30:00', '2026-12-31 23:30:00'], [$winter->start_utc(), $winter->end_utc()]);
        $far = new OccurrenceWindow('2026-07-20T19:00:00+13:00', '2026-07-21T19:00:00+13:00', 'Pacific/Apia');
        self::assertSame('2026-07-20 06:00:00', $far->start_utc());
    }

    public function test_the_offset_tells_the_two_hours_of_an_autumn_night_apart(): void {
        $first = new OccurrenceWindow('2026-10-25T02:30:00+02:00', '2026-10-25T03:00:00+01:00', 'Europe/Berlin');
        $second = new OccurrenceWindow('2026-10-25T02:30:00+01:00', '2026-10-25T03:00:00+01:00', 'Europe/Berlin');
        self::assertSame('2026-10-25 00:30:00', $first->start_utc());
        self::assertSame('2026-10-25 01:30:00', $second->start_utc());
        // A date may begin in the first 02:30 and end in the second one.
        $across = new OccurrenceWindow('2026-10-25T02:30:00+02:00', '2026-10-25T02:30:00+01:00', 'Europe/Berlin');
        self::assertSame(['2026-10-25 00:30:00', '2026-10-25 01:30:00'], [$across->start_utc(), $across->end_utc()]);
    }

    public function test_what_does_not_exist_in_the_time_zone_is_refused(): void {
        $refused = [
            'an hour the clocks skip in spring' => ['2027-03-28T02:30:00+01:00', '2027-03-28T04:00:00+02:00', 'Europe/Berlin', 'This local time does not exist in the time zone.'],
            'the same hour with the summer offset' => ['2027-03-28T02:30:00+02:00', '2027-03-28T04:00:00+02:00', 'Europe/Berlin', 'This local time does not exist in the time zone.'],
            'the winter offset in summer' => ['2026-07-20T19:00:00+01:00', '2026-07-20T21:00:00+02:00', 'Europe/Berlin', 'This local time does not exist in the time zone.'],
            'the offset of another place' => ['2026-07-20T19:00:00-04:00', '2026-07-20T21:00:00-04:00', 'Europe/Berlin', 'This local time does not exist in the time zone.'],
            'a 31 February' => ['2026-02-31T10:00:00+01:00', '2026-03-04T10:00:00+01:00', 'Europe/Berlin', 'This local time does not exist in the time zone.'],
            'an hour 25' => ['2026-07-20T25:00:00+02:00', '2026-07-21T21:00:00+02:00', 'Europe/Berlin', 'This local time does not exist in the time zone.'],
            'an end that is the start' => ['2026-07-20T19:00:00+02:00', '2026-07-20T19:00:00+02:00', 'Europe/Berlin', 'A date has to end after it begins.'],
            'an end before the start' => ['2026-07-20T19:00:00+02:00', '2026-07-20T18:59:59+02:00', 'Europe/Berlin', 'A date has to end after it begins.'],
            'an end before the start across the autumn night' => ['2026-10-25T02:30:00+01:00', '2026-10-25T02:45:00+02:00', 'Europe/Berlin', 'A date has to end after it begins.'],
            'no offset' => ['2026-07-20T19:00:00', '2026-07-20T21:00:00', 'Europe/Berlin', 'A local time with its offset is required.'],
            'the letter Z for an offset' => ['2026-07-20T19:00:00Z', '2026-07-20T21:00:00Z', 'UTC', 'A local time with its offset is required.'],
            'a blank for the T' => ['2026-07-20 19:00:00+02:00', '2026-07-20 21:00:00+02:00', 'Europe/Berlin', 'A local time with its offset is required.'],
            'words' => ['tomorrow', 'next week', 'Europe/Berlin', 'A local time with its offset is required.'],
            'a line break after the time' => ["2026-07-20T19:00:00+02:00\n", '2026-07-20T21:00:00+02:00', 'Europe/Berlin', 'A local time with its offset is required.'],
            'a place that is no time zone' => ['2026-07-20T19:00:00+02:00', '2026-07-20T21:00:00+02:00', 'Europe/NotReal', 'Unknown time zone.'],
            'an offset for a time zone' => ['2026-07-20T19:00:00+02:00', '2026-07-20T21:00:00+02:00', '+02:00', 'Unknown time zone.'],
            'an abbreviation for a time zone' => ['2026-07-20T19:00:00+02:00', '2026-07-20T21:00:00+02:00', 'CEST', 'Unknown time zone.'],
            'a time zone in lower case' => ['2026-07-20T19:00:00+02:00', '2026-07-20T21:00:00+02:00', 'europe/berlin', 'Unknown time zone.'],
            'no time zone' => ['2026-07-20T19:00:00+02:00', '2026-07-20T21:00:00+02:00', '', 'Unknown time zone.'],
            'a year before 2000' => ['1999-12-31T23:00:00+00:00', '2000-01-01T01:00:00+00:00', 'UTC', 'The date is outside the years 2000 to 2199.'],
            'a year after 2199' => ['2199-12-31T23:00:00+00:00', '2200-01-01T01:00:00+00:00', 'UTC', 'The date is outside the years 2000 to 2199.'],
            'a year typed without its century' => ['0026-07-20T19:00:00+00:00', '0026-07-20T21:00:00+00:00', 'UTC', 'The date is outside the years 2000 to 2199.'],
        ];
        foreach ($refused as $what => [$start, $end, $zone, $message]) {
            try { new OccurrenceWindow($start, $end, $zone); self::fail('Accepted: ' . $what); }
            catch (InvalidArgumentException $error) { self::assertSame($message, $error->getMessage(), $what); }
        }
        // The limits themselves are inside.
        $first = new OccurrenceWindow('2000-01-01T00:00:00+00:00', '2000-01-01T00:00:01+00:00', 'UTC');
        $last = new OccurrenceWindow('2199-12-31T23:59:58+00:00', '2199-12-31T23:59:59+00:00', 'UTC');
        self::assertSame(['2000-01-01 00:00:00', '2199-12-31 23:59:59'], [$first->start_utc(), $last->end_utc()]);
    }

    public function test_a_stored_time_reads_as_the_local_time_of_the_event(): void {
        self::assertSame('2026-07-20T19:00:00+02:00', OccurrenceWindow::local('2026-07-20 17:00:00', 'Europe/Berlin'));
        self::assertSame('2026-10-25T02:30:00+02:00', OccurrenceWindow::local('2026-10-25 00:30:00', 'Europe/Berlin'));
        self::assertSame('2026-10-25T02:30:00+01:00', OccurrenceWindow::local('2026-10-25 01:30:00', 'Europe/Berlin'));
        self::assertSame('2026-07-20T17:00:00+00:00', OccurrenceWindow::local('2026-07-20 17:00:00', 'UTC'));
        // What was stored comes back as entered.
        $window = new OccurrenceWindow('2027-03-28T03:00:00+02:00', '2027-03-28T04:00:00+02:00', 'Europe/Berlin');
        self::assertSame([$window->start, $window->end], [OccurrenceWindow::local($window->start_utc(), 'Europe/Berlin'), OccurrenceWindow::local($window->end_utc(), 'Europe/Berlin')]);
        foreach ([['2026-07-20 17:00:00', 'Europe/NotReal'], ['2026-07-20T17:00:00', 'UTC'], ['2026-02-31 17:00:00', 'UTC'], ['2026-07-20 25:00:00', 'UTC'], ['', 'UTC'], ["2026-07-20 17:00:00\n", 'UTC']] as [$utc, $zone]) {
            self::assertNull(OccurrenceWindow::local($utc, $zone), $utc . ' ' . $zone);
        }
    }

    public function test_one_rule_says_what_a_time_zone_is(): void {
        foreach (['Europe/Berlin', 'UTC', 'America/Argentina/Buenos_Aires', 'Pacific/Apia'] as $zone) {
            self::assertTrue(EventZone::is_current($zone), $zone);
            self::assertTrue(EventZone::is_known($zone), $zone);
        }
        foreach (['', 'Berlin', 'europe/berlin', 'CEST', 'CET ', '+02:00', 'UTC+2', 'Europe/NotReal', "Europe/Berlin\n", ' Europe/Berlin'] as $zone) {
            self::assertFalse(EventZone::is_current($zone), $zone);
            self::assertFalse(EventZone::is_known($zone), $zone);
        }
        // An older name stays readable where the server knows it; a new event does not get one.
        foreach (array_diff(\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), \DateTimeZone::listIdentifiers()) as $older) {
            self::assertTrue(EventZone::is_known($older), $older);
            self::assertFalse(EventZone::is_current($older), $older);
        }
    }
}
