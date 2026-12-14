<?php
namespace UOP\Tests\Integration;

use Closure;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use UOP\Core\Bootstrap;

/**
 * Base of every integration test: each test starts like a new request, without a started plugin.
 *
 * These tests start the plugin many times in one PHP process. WordPress keeps the hooks of every start until
 * the process ends; deactivating the plugin does not take them back. Without this reset a test also runs the
 * receivers of all starts before it. 25 starts left 50 callbacks on every queue run, the load test took twenty
 * times as long, and the recurring sweep planned by an earlier start took part of its backlog.
 *
 * What the plugin registers once per process (behind a static flag or include_once) holds no object and stays.
 */
abstract class IntegrationTestCase extends TestCase {
    /** Runs before setUp() of the test class. */
    #[Before(priority: 100)]
    protected function start_without_a_started_plugin(): void {
        Bootstrap::deactivate();
        self::remove_hooks_of_earlier_starts();
    }

    /**
     * Remove every hook callback that holds an object of this plugin: as the object of a method, as $this of
     * a closure or as a variable a closure took along. Returns the number of removed callbacks.
     */
    protected static function remove_hooks_of_earlier_starts(): int {
        global $wp_filter;
        $removed = 0;
        foreach ($wp_filter as $hook_name => $hook) {
            foreach ($hook->callbacks as $priority => $callbacks) {
                foreach ($callbacks as $callback) {
                    if (self::holds_plugin_object($callback['function']) && remove_filter($hook_name, $callback['function'], $priority)) ++$removed;
                }
            }
        }
        return $removed;
    }

    private static function holds_plugin_object(mixed $value, int $depth = 0): bool {
        if (is_array($value)) $value = $value[0] ?? null;
        if ($value instanceof Closure) {
            if ($depth > 3) return false;
            $closure = new ReflectionFunction($value);
            foreach ([$closure->getClosureThis(), ...array_values($closure->getClosureUsedVariables())] as $held) {
                if (is_object($held) && self::holds_plugin_object($held, $depth + 1)) return true;
            }
            return false;
        }
        return is_object($value) && str_starts_with(get_class($value), 'UOP\\');
    }
}
