<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * The time that has really passed for the photo cleanup, also if the clock of the computer is wrong.
 *
 * The clock of the computer and the time since it was started are compared at every step. While the computer
 * runs, the second one tells how much time has passed. While it is off, nobody knows, so only MAX_GAP is believed:
 * enough for a night, the closed Monday, and a normal weekend. A longer gap can be a holiday or an empty battery.
 * It does not count, so photos stay longer. Only the owner can say that the date is right, see confirm().
 *
 * Between two such jumps, the clock and the real time run side by side. Each such period keeps the difference
 * ("shift"), so a photo that was taken while the clock was years behind or ahead still gets its real age.
 *
 * All values are seconds. "Real time" is a Unix time that is never ahead by more than MAX_GAP.
 *
 * @phpstan-type Period array{from: int, to: int, shift: int}
 */
final class CleanupClock
{
    public const MAX_GAP = 172800;

    /** The clock and the uptime are read one after the other. */
    private const SLACK = 5;
    /** Older than the largest number of days, so photos of such a period are due anyway. */
    private const KEEP_SECONDS = 400 * 86400;

    /**
     * @param non-empty-list<Period> $periods The last one is now
     */
    private function __construct(private array $periods, private int $now, private int $uptime)
    {
    }

    /**
     * The owner has just seen today's date and agreed to it.
     */
    public static function start(int $now, int $uptime): self
    {
        return new self([['from' => 0, 'to' => $now, 'shift' => 0]], $now, $uptime);
    }

    /**
     * @param array<mixed> $data From toArray()
     */
    public static function fromArray(array $data): ?self
    {
        if (!is_int($data['now'] ?? null) || !is_int($data['uptime'] ?? null) || !is_array($data['periods'] ?? null)) {
            return null;
        }
        $periods = [];
        foreach ($data['periods'] as $period) {
            if (!is_array($period) || !is_int($period['from'] ?? null) || !is_int($period['to'] ?? null) || !is_int($period['shift'] ?? null)) {
                return null;
            }
            $periods[] = ['from' => $period['from'], 'to' => $period['to'], 'shift' => $period['shift']];
        }

        return $periods === [] ? null : new self($periods, $data['now'], $data['uptime']);
    }

    /**
     * @return array{now: int, uptime: int, periods: non-empty-list<Period>}
     */
    public function toArray(): array
    {
        return ['now' => $this->now, 'uptime' => $this->uptime, 'periods' => $this->periods];
    }

    public function tick(int $now, int $uptime): void
    {
        // After a restart, at least the time since then has passed.
        $elapsed = $uptime >= $this->uptime ? $uptime - $this->uptime : $uptime;
        $current = array_key_last($this->periods);
        if (abs($now - $this->now - $elapsed) > self::MAX_GAP) {
            $time = $this->getTime() + $elapsed;
            $this->periods[$current]['to'] = max($this->periods[$current]['to'], $this->now + $elapsed);
            $before = $this->findPeriod($now, $time);
            $others = array_values(array_filter($this->periods, static fn (int $key): bool => $key !== $before, ARRAY_FILTER_USE_KEY));
            $period = $before === null ? ['from' => $now - $elapsed, 'to' => $now, 'shift' => $time - $now] : $this->periods[$before];
            $this->periods = [...$others, $period];
            $current = count($this->periods) - 1;
        }
        $this->periods[$current]['from'] = min($this->periods[$current]['from'], $now);
        $this->periods[$current]['to'] = max($this->periods[$current]['to'], $now);
        $this->now = $now;
        $this->uptime = $uptime;
        $this->forgetOld();
    }

    /**
     * A wrong clock that was corrected continues the period from before.
     */
    private function findPeriod(int $now, int $time): ?int
    {
        foreach (array_reverse($this->periods, true) as $key => $period) {
            $gap = $now + $period['shift'] - $time;
            if ($gap >= -self::SLACK && $gap <= self::MAX_GAP) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The owner says that the date of the computer is right.
     *
     * @return int How far the real time was moved. Add it to every stored real time, so the ages stay the same.
     */
    public function confirm(int $now, int $uptime): int
    {
        $this->tick($now, $uptime);
        $moved = -$this->getShift();
        $others = array_filter(array_slice($this->periods, 0, -1), static fn (array $period): bool => $period['shift'] !== 0);
        $this->periods = [
            // Only later, never earlier: how long ago these photos were taken is not known better than before.
            ...array_map(static fn (array $period): array => ['shift' => $period['shift'] + max(0, $moved)] + $period, array_values($others)),
            ['from' => 0, 'to' => $now, 'shift' => 0],
        ];

        return $moved;
    }

    public function getTime(): int
    {
        return $this->now + $this->getShift();
    }

    /**
     * Not 0 means that the date of the computer may be wrong.
     */
    public function getShift(): int
    {
        return $this->periods[array_key_last($this->periods)]['shift'];
    }

    /**
     * The real time of a date that the computer wrote, or null if it is not known. If the clock had
     * this date more than once, the latest time counts.
     */
    public function getTaken(int $date): ?int
    {
        $times = [];
        foreach ($this->periods as $period) {
            if ($date >= $period['from'] - self::SLACK && $date <= $period['to'] + self::SLACK) {
                $times[] = $date + $period['shift'];
            }
        }

        return $times === [] ? null : min(max($times), $this->getTime());
    }

    private function forgetOld(): void
    {
        $oldest = $this->getTime() - self::KEEP_SECONDS;
        $last = array_key_last($this->periods);
        $this->periods = array_values(array_filter(
            $this->periods,
            static fn (array $period, int $key): bool => $key === $last || $period['to'] + $period['shift'] > $oldest,
            ARRAY_FILTER_USE_BOTH
        )) ?: $this->periods;
    }
}
