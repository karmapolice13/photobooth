<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Utility\CountStore;

/**
 * Counts strips, printed sheets, and retakes of each event as a whole, from its first start, also past midnight.
 *
 * Numbers and names of designs only, like the daily summary, which goes on at the same time. Each event has its own
 * file in data/counts. It stays when the photos of the event are deleted.
 *
 * @phpstan-type EventCounts array{strips: int, sheets: int, retakes: int, designs: list<array{id: string, name: string, strips: int}>, incomplete: bool}
 */
final class EventCountService
{
    /**
     * Count a finished strip. Never throws, like all methods that count.
     *
     * @param array<string, mixed>|null $design Null if it was made with collage.layout
     */
    public function addStrip(string $event, ?array $design): void
    {
        $this->change($event, static function (array $data) use ($design): array {
            $data['strips'] = (int) ($data['strips'] ?? 0) + 1;
            if ($design !== null) {
                $strips = (int) ($data['designs'][$design['id']]['strips'] ?? 0) + 1;
                $data['designs'][$design['id']] = ['name' => $design['name'], 'strips' => $strips];
            }

            return $data;
        });
    }

    public function addRetake(string $event): void
    {
        $this->change($event, static fn (array $data): array => ['retakes' => (int) ($data['retakes'] ?? 0) + 1] + $data);
    }

    /**
     * @return bool False if the count was lost
     */
    public function addSheets(string $event, int $copies): bool
    {
        return $this->change($event, static fn (array $data): array => ['sheets' => max(0, (int) ($data['sheets'] ?? 0) + $copies)] + $data);
    }

    /**
     * @phpstan-impure
     * @return EventCounts "incomplete" is true if the file was damaged once
     */
    public function get(string $event): array
    {
        $data = CountStore::change(static fn (): ?array => CountStore::read(self::getFile($event)));
        $designs = [];
        foreach ((array) ($data['designs'] ?? []) as $id => $design) {
            $designs[] = ['id' => (string) $id, 'name' => (string) ($design['name'] ?? $id), 'strips' => (int) ($design['strips'] ?? 0)];
        }
        usort($designs, static fn (array $a, array $b): int => $b['strips'] <=> $a['strips'] ?: strcmp($a['name'], $b['name']));

        return [
            'strips' => (int) ($data['strips'] ?? 0),
            'sheets' => (int) ($data['sheets'] ?? 0),
            'retakes' => (int) ($data['retakes'] ?? 0),
            'designs' => $designs,
            'incomplete' => $data === null || ($data['incomplete'] ?? false) === true,
        ];
    }

    public function delete(string $event): void
    {
        CountStore::change(static function () use ($event): void {
            foreach ([CountStore::getPath(self::getFile($event)), ...(glob(CountStore::getPath(self::getFile($event) . '.damaged-*')) ?: [])] as $path) {
                if (is_file($path) && !@unlink($path) && is_file($path)) {
                    throw new \RuntimeException('Failed to delete ' . $path);
                }
            }
        });
    }

    private static function getFile(string $event): string
    {
        return 'event-' . $event;
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $callback
     */
    private function change(string $event, callable $callback): bool
    {
        return CountStore::count('event', static function () use ($event, $callback): bool {
            $file = self::getFile($event);
            $data = CountStore::read($file);
            if ($data === null) {
                // Kept for a repair by hand
                $copy = $file . '.damaged-' . date('Ymd-His');
                if (!@rename(CountStore::getPath($file), CountStore::getPath($copy))) {
                    throw new \RuntimeException('Failed to set aside the damaged file ' . $file);
                }
                LoggerService::getInstance()->getLogger('main')->error('The counts of an event were damaged.', ['file' => $copy . '.php']);
                $data = ['incomplete' => true];
            }
            CountStore::write($file, $callback($data));

            return true;
        }) ?? false;
    }
}
