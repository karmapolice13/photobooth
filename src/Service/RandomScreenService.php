<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ProtectedJsonFile;

/**
 * Remembers which screen of a theme guests see while "Randomize theme" is on, see docs/workflow.md.
 *
 * There is one booth, so there is one record. The next screen is drawn from those that were not shown in this
 * round, so each one comes once, and an own screen that is new or gone never breaks the round.
 *
 * Without a record, or with a damaged one, guests see the chosen screen. Nothing here may stop a page or a photo.
 *
 * @phpstan-type Mix array{theme: string, screens: non-empty-list<string>, chosen: string}
 * @phpstan-type Record array{theme: string, look: string, shown: list<string>, since: int, visited: bool}
 */
class RandomScreenService
{
    /** Without a visit, the next screen comes after this time. */
    public const IDLE_SECONDS = 600;

    private const LOCK = 'random-screen';

    private readonly string $path;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    /** @var \Closure(int): int */
    private readonly \Closure $random;

    /**
     * @param (\Closure(): int)|null $clock Only given by tests
     * @param (\Closure(int): int)|null $random From 0 to the given number, only given by tests
     */
    public function __construct(?\Closure $clock = null, ?\Closure $random = null)
    {
        $this->path = PathUtility::getAbsolutePath('var/run/random_screen.php');
        $this->clock = $clock ?? time(...);
        $this->random = $random ?? static fn (int $max): int => random_int(0, $max);
    }

    /**
     * The screen of now. Any page may ask, because it changes nothing.
     *
     * @param Mix $mix
     */
    public function getCurrent(array $mix): string
    {
        return $this->check($this->read(), $mix)['look'];
    }

    /**
     * Call this only for the start page of the booth while it waits. The next screen comes if there was a visit, or
     * after IDLE_SECONDS. A second request at the same time finds it done.
     *
     * @param Mix $mix
     */
    public function moveOn(array $mix): void
    {
        $this->update(function (?array $record) use ($mix): array {
            $now = ($this->clock)();
            $record = $this->check($record, $mix);
            if ($record['visited'] || $now - $record['since'] >= self::IDLE_SECONDS) {
                return $this->draw($record, $mix, $now);
            }

            // If the clock went back, the time starts again.
            return ['since' => min($record['since'], $now)] + $record;
        });
    }

    /**
     * Call this for each photo that the booth takes. The screen then changes once the start page waits again.
     *
     * @param Mix $mix
     */
    public function rememberVisit(array $mix): void
    {
        $this->update(fn (?array $record): array => ['visited' => true] + $this->check($record, $mix));
    }

    /**
     * Starts again with the chosen screen.
     */
    public function restart(): void
    {
        $this->update(static fn (): array => []);
    }

    /**
     * @param Record $record
     * @param Mix $mix
     * @return Record
     */
    private function draw(array $record, array $mix, int $now): array
    {
        $shown = $record['shown'];
        $next = array_values(array_diff($mix['screens'], $shown));
        if ($next === []) {
            // A new round, but not with the screen that guests just saw
            $shown = [];
            $next = array_values(array_diff($mix['screens'], [$record['look']]));
        }
        if ($next === []) {
            return ['since' => $now, 'visited' => false] + $record;
        }
        $look = $next[($this->random)(count($next) - 1)];

        return ['theme' => $mix['theme'], 'look' => $look, 'shown' => [...$shown, $look], 'since' => $now, 'visited' => false];
    }

    /**
     * The record if it still counts. Otherwise the theme begins with the chosen screen, or the first one if that is gone.
     *
     * @param Record|null $record
     * @param Mix $mix
     * @return Record
     */
    private function check(?array $record, array $mix): array
    {
        $isSameTheme = $record !== null && $record['theme'] === $mix['theme'];
        if ($isSameTheme && in_array($record['look'], $mix['screens'], true)) {
            return $record;
        }
        $look = in_array($mix['chosen'], $mix['screens'], true) ? $mix['chosen'] : $mix['screens'][0];

        return [
            'theme' => $mix['theme'],
            'look' => $look,
            'shown' => array_values(array_unique([...($isSameTheme ? $record['shown'] : []), $look])),
            'since' => ($this->clock)(),
            'visited' => $isSameTheme && $record['visited'],
        ];
    }

    /**
     * @return Record|null Null without a record, and if it is damaged
     */
    private function read(): ?array
    {
        try {
            $record = (new ProtectedJsonFile($this->path))->read();
        } catch (\RuntimeException) {
            return null;
        }
        $isUsable = is_string($record['theme'] ?? null)
            && is_string($record['look'] ?? null)
            && is_array($record['shown'] ?? null)
            && array_values(array_filter($record['shown'], is_string(...))) === $record['shown']
            && is_int($record['since'] ?? null)
            && is_bool($record['visited'] ?? null);
        if (!$isUsable) {
            return null;
        }
        /** @var Record $record */
        return $record;
    }

    /**
     * @param \Closure(Record|null): array<string, mixed> $change
     */
    private function update(\Closure $change): void
    {
        try {
            $lock = FileLock::acquire(self::LOCK);
            try {
                $data = $change($this->read());
                $file = new ProtectedJsonFile($this->path);
                try {
                    $file->update(static fn (): array => $data);
                } catch (\RuntimeException) {
                    // A power cut damaged it.
                    @unlink($this->path);
                    $file->update(static fn (): array => $data);
                }
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            LoggerService::getInstance()->getLogger('main')->error('The random screen could not be saved.', ['error' => $e->getMessage()]);
        }
    }
}
