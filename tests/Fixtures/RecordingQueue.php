<?php
namespace UOP\Tests\Fixtures;

use RuntimeException;
use UOP\Infrastructure\Queue\JobQueue;

/** Test-only in-memory queue with the same "already waiting" rule as the real one. Never in release artifacts. */
final class RecordingQueue implements JobQueue {
    /** @var list<array{0: string, 1: list<int|string>}> */
    public array $jobs = [];
    /** @var array<string, int> */
    public array $recurring = [];

    public function __construct(public bool $available = true, public bool $broken = false, public string $version = '4.2.0') {}

    public function available(): bool { return $this->available; }

    public function enqueue(string $hook, array $args): bool {
        if ($this->broken) throw new RuntimeException('Queue storage failed.');
        if (!$this->available) return false;
        if (!in_array([$hook, $args], $this->jobs, true)) $this->jobs[] = [$hook, $args];
        return true;
    }

    public function next_run(string $hook): ?int { return $this->recurring[$hook] ?? null; }

    public function schedule_recurring(int $first, int $interval, string $hook): bool { $this->recurring[$hook] = $first; return true; }

    public function unschedule(string $hook): void {
        unset($this->recurring[$hook]);
        $this->jobs = array_values(array_filter($this->jobs, static fn(array $job): bool => $job[0] !== $hook));
    }

    public function describe(): array {
        return ['loaded' => '' !== $this->version, 'initialized' => $this->available, 'version' => $this->version, 'bundled' => true];
    }
}
