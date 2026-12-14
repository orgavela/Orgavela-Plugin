<?php
namespace UOP\Tests\Integration;

use PHPUnit\Framework\Attributes\Depends;
use UOP\Core\Bootstrap;
use UOP\Infrastructure\Queue\DailyMaintenance;
use UOP\Infrastructure\Queue\OutboxDispatcher;

/**
 * The tests start the plugin many times in one process. Nothing of one start may run in a later test.
 * Synthetic data only.
 */
final class StartIsolationTest extends IntegrationTestCase {
    /** @return array<string, int> Number of callbacks per hook. */
    private static function callbacks(): array {
        $counts = [];
        foreach ($GLOBALS['wp_filter'] as $hook_name => $hook) $counts[$hook_name] = array_sum(array_map('count', $hook->callbacks));
        ksort($counts);
        return $counts;
    }

    /** A hook added by a start and not removed here would run in every later test of the same process. */
    public function test_every_hook_of_a_plugin_start_is_removed_before_the_next_test(): void {
        // The first start also registers what the plugin registers once per process; that part stays.
        Bootstrap::boot('cli');
        self::assertNotNull(Bootstrap::kernel(), 'Plugin did not boot.');
        Bootstrap::deactivate();
        self::remove_hooks_of_earlier_starts();
        $clean = self::callbacks();
        self::assertArrayHasKey('pre_option', $clean, 'The option filter is registered once per process and must stay.');

        Bootstrap::boot('cli');
        self::assertNotNull(Bootstrap::kernel(), 'Plugin did not boot a second time.');
        $started = self::callbacks();
        foreach ([OutboxDispatcher::CONSUME_HOOK, OutboxDispatcher::SWEEP_HOOK, DailyMaintenance::HOOK, 'action_scheduler_before_process_queue', 'deleted_user', 'remove_user_from_blog'] as $hook_name) {
            self::assertGreaterThan($clean[$hook_name] ?? 0, $started[$hook_name] ?? 0, 'A started plugin listens on ' . $hook_name . '.');
        }

        Bootstrap::deactivate();
        self::assertGreaterThan(0, self::remove_hooks_of_earlier_starts());
        self::assertSame($clean, self::callbacks(), 'A hook of the started plugin survived. It would run in every later test; see IntegrationTestCase.');
        self::assertSame(0, self::remove_hooks_of_earlier_starts(), 'Nothing is left to remove.');

        // Left running on purpose: the next test must not find this start.
        Bootstrap::boot('cli');
        self::assertNotNull(Bootstrap::kernel());
    }

    /** The reset runs before each test without being called: the start the test above left running is gone. */
    #[Depends('test_every_hook_of_a_plugin_start_is_removed_before_the_next_test')]
    public function test_a_test_starts_without_receivers_of_earlier_starts(): void {
        self::assertNull(Bootstrap::kernel());
        // Hooks of the plugin itself; WordPress has receivers of its own on the others.
        $found = self::callbacks();
        foreach ([OutboxDispatcher::CONSUME_HOOK, OutboxDispatcher::SWEEP_HOOK, DailyMaintenance::HOOK] as $hook_name) {
            self::assertSame(0, $found[$hook_name] ?? 0, 'A receiver of an earlier start is still registered on ' . $hook_name . '.');
        }
        self::assertSame(0, self::remove_hooks_of_earlier_starts(), 'The reset before this test left a receiver behind.');
    }
}
