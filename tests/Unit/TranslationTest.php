<?php
namespace UOP\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * D1-6, F6-17: the interface is German and English. English is written in the code; the German text of every
 * sentence is in languages/uop-core-de_DE.l10n.php. This test keeps the two together without any tool.
 */
final class TranslationTest extends TestCase {
    private const DOMAIN = 'uop-core';
    /** Functions the German file can serve: one text, no plural forms and no context. */
    private const SIMPLE = ['__', 'esc_html__', 'esc_attr__', '_e', 'esc_html_e', 'esc_attr_e'];
    /** Functions that need plural forms or a context; the file format has to be extended before the first use. */
    private const OTHER = ['_x', '_ex', 'esc_html_x', 'esc_attr_x', '_n', '_nx', '_n_noop', '_nx_noop', 'translate'];

    private static function root(): string { return dirname(__DIR__, 2); }

    /** @return list<string> Every file of the plugin that can show a text. */
    private static function sources(): array {
        $files = [self::root() . '/uop-core.php', self::root() . '/uninstall.php'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' === $file->getExtension()) $files[] = $file->getPathname();
        }
        sort($files);
        return $files;
    }

    /** @return array<string, list<string>> English text => places, for every call of a translation function. */
    private function texts(): array {
        $texts = [];
        foreach (self::sources() as $path) {
            $tokens = token_get_all((string) file_get_contents($path));
            $place = substr($path, strlen(self::root()) + 1);
            foreach ($tokens as $index => $token) {
                if (!is_array($token) || T_STRING !== $token[0] || !in_array($token[1], [...self::SIMPLE, ...self::OTHER], true)) continue;
                $next = $index + 1;
                while (is_array($tokens[$next] ?? null) && T_WHITESPACE === $tokens[$next][0]) ++$next;
                $before = $index - 1;
                while (is_array($tokens[$before] ?? null) && T_WHITESPACE === $tokens[$before][0]) --$before;
                // Only calls of the WordPress functions count, not methods or declarations with the same name.
                if ('(' !== ($tokens[$next] ?? null) || (is_array($tokens[$before] ?? null) && in_array($tokens[$before][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR], true))) continue;
                self::assertContains($token[1], self::SIMPLE, $place . ':' . $token[2] . ' uses ' . $token[1] . '(). Plural forms and contexts are not in the German file yet; extend the file format and this test first.');
                $arguments = [[]];
                $depth = 0;
                for ($at = $next; isset($tokens[$at]); ++$at) {
                    $part = $tokens[$at];
                    if (in_array($part, ['(', '['], true)) { if (0 === $depth++) continue; }
                    if (in_array($part, [')', ']'], true)) { if (0 === --$depth) break; }
                    if (',' === $part && 1 === $depth) { $arguments[] = []; continue; }
                    if (is_array($part) && in_array($part[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
                    $arguments[count($arguments) - 1][] = $part;
                }
                $literal = static fn(array $argument): ?string => 1 === count($argument) && is_array($argument[0]) && T_CONSTANT_ENCAPSED_STRING === $argument[0][0] ? self::value($argument[0][1]) : null;
                self::assertCount(2, $arguments, $place . ':' . $token[2] . ' needs exactly a text and the text domain.');
                $text = $literal($arguments[0]);
                self::assertNotNull($text, $place . ':' . $token[2] . ' builds its text; only a fixed text can be translated.');
                self::assertSame(self::DOMAIN, $literal($arguments[1]), $place . ':' . $token[2] . ' names another text domain.');
                $texts[$text][] = $place . ':' . $token[2];
            }
        }
        return $texts;
    }

    /** The text a quoted PHP string stands for. */
    private static function value(string $quoted): string {
        $inner = substr($quoted, 1, -1);
        return "'" === $quoted[0] ? strtr($inner, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($inner);
    }

    /** @return array<string, string> */
    private static function german(): array {
        $file = include self::root() . '/languages/uop-core-de_DE.l10n.php';
        self::assertIsArray($file);
        self::assertSame(['domain', 'language', 'plural-forms', 'messages'], array_keys($file));
        self::assertSame([self::DOMAIN, 'de_DE'], [$file['domain'], $file['language']]);
        return $file['messages'];
    }

    /** @return list<string> Placeholders such as %s or %2$d, sorted. */
    private static function placeholders(string $text): array {
        preg_match_all('/%(?:\d+\$)?[sdf]/', $text, $found);
        sort($found[0]);
        return $found[0];
    }

    public function test_every_text_of_the_plugin_has_a_german_translation(): void {
        $texts = $this->texts();
        self::assertGreaterThan(40, count($texts), 'The search for texts no longer finds them.');
        // The description in the plugin list is translated by WordPress from the header of the main file.
        self::assertSame(1, preg_match('/^ \* Description: (.+)$/m', (string) file_get_contents(self::root() . '/uop-core.php'), $header));
        $texts[$header[1]][] = 'uop-core.php: header';
        $german = self::german();
        foreach ($texts as $text => $places) {
            self::assertArrayHasKey($text, $german, 'No German text for "' . $text . '" (' . $places[0] . ').');
            $translation = $german[$text];
            self::assertIsString($translation);
            self::assertNotSame('', trim($translation), 'Empty German text for "' . $text . '".');
            self::assertNotSame($text, $translation, 'The German text repeats the English one: "' . $text . '".');
            self::assertSame(self::placeholders($text), self::placeholders($translation), 'The German text for "' . $text . '" fills other placeholders.');
            self::assertSame(str_ends_with($text, ' '), str_ends_with($translation, ' '), 'A text that is continued keeps its closing blank: "' . $text . '".');
        }
        self::assertSame([], array_values(array_diff(array_keys($german), array_keys($texts))), 'German texts for sentences the plugin no longer shows.');
    }

    public function test_the_german_file_names_no_text_twice(): void {
        // PHP keeps the last of two equal array keys without a word; count them in the source instead.
        $source = (string) file_get_contents(self::root() . '/languages/uop-core-de_DE.l10n.php');
        self::assertSame(count(self::german()), preg_match_all('/^\t\t\'(?:[^\'\\\\]|\\\\.)*\'\s+=>/m', $source), 'A text is listed twice, or an entry is not on a line of its own.');
    }

    public function test_the_plugin_tells_wordpress_where_its_translations_are(): void {
        $main = (string) file_get_contents(self::root() . '/uop-core.php');
        self::assertStringContainsString(" * Text Domain: uop-core\n * Domain Path: /languages\n", $main);
        self::assertStringContainsString("load_plugin_textdomain( 'uop-core', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );", $main);
        self::assertLessThan(strpos($main, "version_compare( PHP_VERSION, '8.3', '<' )"), strpos($main, 'load_plugin_textdomain('), 'The refusal on an old PHP is translated too.');
    }
}
