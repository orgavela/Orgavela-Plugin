<?php
namespace UOP\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UOP\Domain\Consents\ConsentRules;
use UOP\Domain\PlainText;

/**
 * ADR 320 no. 4 and 5 with the additions of the second review of 0.3-F (S-15 to S-17): what a line is, what
 * shows something, and what the text of a consent may hold. Text is refused, never repaired.
 */
final class PlainTextTest extends TestCase {
    public function test_a_line_is_text_as_people_write_it(): void {
        foreach ([
            'plain' => 'Summer camp 2031',
            'umlauts and punctuation' => 'Größe, Gewicht & „Sonstiges“ (freiwillig)?',
            'markup as text' => '<b>bold</b> &amp; &#8211;',
            'combining marks' => "Cafe\u{0301} Zoe\u{0308}",
            'Arabic with zero-width non-joiner' => "می\u{200C}خواهم",
            'Hebrew' => 'שלום עולם',
            'emoji with joiners' => "👨\u{200D}👩\u{200D}👧 Familie",
            'flag with tags' => "\u{1F3F4}\u{E0067}\u{E0062}\u{E0073}\u{E0063}\u{E0074}\u{E007F} Scotland",
            'no-break space inside' => "10\u{00A0}km",
            'direction mark' => "abc\u{200F}def",
        ] as $what => $line) {
            self::assertTrue(PlainText::is_line($line), $what);
            self::assertTrue(PlainText::shows($line), $what);
        }
        foreach ([
            'no UTF-8' => "abc\xff", 'overlong' => "\xC0\xAF", 'null byte' => "a\x00b", 'bell' => "a\x07b", 'tab' => "a\tb", 'line feed' => "a\nb",
            'carriage return' => "a\rb", 'delete' => "a\x7Fb", 'next line' => "a\u{0085}b", 'C1 control' => "a\u{009B}b",
            'line separator' => "a\u{2028}b", 'paragraph separator' => "a\u{2029}b",
            'override' => "a\u{202E}b", 'embedding' => "a\u{202A}b", 'isolate' => "a\u{2066}b", 'pop isolate' => "a\u{2069}b",
            'space in front' => ' a', 'space behind' => 'a ', 'no-break space in front' => "\u{00A0}a", 'no-break space behind' => "a\u{00A0}",
            'em space behind' => "a\u{2003}", 'ideographic space in front' => "\u{3000}a", 'line feed behind' => "a\n",
        ] as $what => $line) {
            self::assertFalse(PlainText::is_line($line), $what);
        }
    }

    public function test_something_shows_only_with_a_letter_digit_mark_or_symbol(): void {
        foreach (['a', '7', '?', '€', '☂', '中', "e\u{0301}", "\u{200B}a\u{200B}", '🙂'] as $text) {
            self::assertTrue(PlainText::shows($text), bin2hex($text));
        }
        foreach ([
            'nothing' => '', 'spaces' => '   ', 'zero-width space' => "\u{200B}", 'joiners' => "\u{200D}\u{200C}", 'direction marks' => "\u{200E}\u{200F}",
            'Hangul filler' => "\u{3164}", 'Hangul choseong filler' => "\u{115F}", 'Hangul jungseong filler' => "\u{1160}", 'halfwidth Hangul filler' => "\u{FFA0}",
            'blank Braille pattern' => "\u{2800}", 'combining mark alone' => "\u{0301}", 'grapheme joiner' => "\u{034F}", 'variation selector' => "\u{FE0F}",
            'fillers together' => "\u{3164}\u{2800} \u{200B}\u{0301}", 'soft hyphen' => "\u{00AD}",
        ] as $what => $text) {
            self::assertFalse(PlainText::shows($text), $what);
        }
    }

    public function test_the_text_of_a_consent_holds_paragraphs_and_nothing_hidden(): void {
        $base = 'I agree that photos of the camp may be shown.';
        foreach ([
            'plain' => $base,
            'paragraphs' => $base . "\n\n" . $base,
            'umlauts, quotes, dashes' => 'Ich willige ein – „freiwillig“ –, dass Fotos gezeigt werden dürfen.',
            'direction mark' => $base . " \u{200F}(عربي)",
            'emoji' => $base . ' 🙂',
        ] as $what => $text) {
            ConsentRules::validate_text($text);
            self::assertTrue(true, $what);
        }
        foreach ([
            'too short' => 'I agree.', 'angle bracket' => $base . ' <b>', 'tab' => "I agree\tthat photos may be shown.", 'carriage return' => "I agree\r\nthat photos may be shown.",
            'null byte' => $base . "\x00", 'no UTF-8' => $base . "\xff", 'space behind' => $base . ' ', 'line feed in front' => "\n" . $base,
            'next line' => "I agree\u{0085}that photos may be shown.", 'C1 control' => "I agree\u{009B}that photos may be shown.",
            'line separator' => "I agree\u{2028}that photos may be shown.", 'paragraph separator' => "I agree\u{2029}that photos may be shown.",
            'override' => "I agree \u{202E}that photos may be shown.", 'isolate' => "I agree \u{2067}that photos\u{2069} may be shown.",
            'hidden tag characters' => $base . "\u{E0061}\u{E0062}\u{E0063}",
            'nothing that shows' => str_repeat("\u{3164}", 30),
        ] as $what => $text) {
            try {
                ConsentRules::validate_text($text);
                self::fail('Accepted: ' . $what);
            } catch (InvalidArgumentException $refusal) {
                self::assertSame('Invalid consent text.', $refusal->getMessage(), $what);
            }
        }
    }
}
