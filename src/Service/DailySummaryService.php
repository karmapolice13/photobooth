<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Utility\CountStore;

/**
 * Counts strips, printed sheets, retakes, and designs for each day in the time zone of the booth.
 *
 * Numbers and names of designs only, nothing about photos or guests. Each month has its own small file,
 * so counting stays fast after years, and a damaged file costs one month at most.
 *
 * @phpstan-type DesignCount array{id: string, name: string, strips: int}
 * @phpstan-type Day array{day: string, strips: int, sheets: int, retakes: int, designs: list<DesignCount>}
 * @phpstan-type Summary array{from: string, to: string, days: list<Day>, totals: array{strips: int, sheets: int, retakes: int, designs: list<DesignCount>}, damagedMonths: list<string>}
 */
final class DailySummaryService
{
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    public function getToday(): string
    {
        return ($this->clock)()->format('Y-m-d');
    }

    /**
     * Count a finished strip. Never throws.
     *
     * @param array<string, mixed>|null $design Null if it was made with collage.layout
     * @return bool False if the count was lost
     */
    public function addStrip(?array $design): bool
    {
        return $this->change($this->getToday(), static function (array $day) use ($design): array {
            $day['strips'] = (int) ($day['strips'] ?? 0) + 1;
            if ($design !== null) {
                $strips = (int) ($day['designs'][$design['id']]['strips'] ?? 0) + 1;
                $day['designs'][$design['id']] = ['name' => $design['name'], 'strips' => $strips];
            }

            return $day;
        });
    }

    /**
     * Count a single photo that was taken again. Never throws.
     */
    public function addRetake(): void
    {
        $this->change($this->getToday(), static fn (array $day): array => ['retakes' => (int) ($day['retakes'] ?? 0) + 1] + $day);
    }

    /**
     * Never throws.
     *
     * @return string|null The day they were counted for, which removeSheets() needs. Null if the count was lost.
     */
    public function addSheets(int $copies): ?string
    {
        $today = $this->getToday();
        $isCounted = $this->change($today, static fn (array $day): array => ['sheets' => (int) ($day['sheets'] ?? 0) + $copies] + $day);

        return $isCounted ? $today : null;
    }

    /**
     * Take back a print that never reached the printer, also after midnight. Never throws.
     */
    public function removeSheets(string $day, int $copies): void
    {
        $this->change($day, static fn (array $data): array => ['sheets' => max(0, (int) ($data['sheets'] ?? 0) - $copies)] + $data);
    }

    /**
     * Days without any count are left out.
     *
     * @return Summary
     */
    public function getSummary(string $from, string $to): array
    {
        self::checkRange($from, $to);

        return CountStore::change(static function () use ($from, $to): array {
            $days = [];
            $damaged = [];
            foreach (self::getMonths($from, $to) as $month => $copies) {
                $data = CountStore::read($month);
                if ($data === null || $copies !== []) {
                    $damaged[] = $month;
                }
                foreach ((array) ($data['days'] ?? []) as $day => $counts) {
                    if ($day >= $from && $day <= $to && is_array($counts)) {
                        $days[(string) $day] = self::toDay((string) $day, $counts);
                    }
                }
            }
            ksort($days);
            $days = array_values(array_filter($days, static fn (array $day): bool => $day['strips'] + $day['sheets'] + $day['retakes'] > 0));

            return ['from' => $from, 'to' => $to, 'days' => $days, 'totals' => self::add($days), 'damagedMonths' => $damaged];
        });
    }

    /**
     * @return int The number of days that were deleted
     */
    public function delete(string $from, string $to): int
    {
        self::checkRange($from, $to);
        $today = $this->getToday();

        return CountStore::change(static function () use ($from, $to, $today): int {
            $deleted = 0;
            foreach (self::getMonths($from, $to) as $month => $copies) {
                $lastDay = (new \DateTimeImmutable($month . '-01'))->format('Y-m-t');
                $isWhole = $from <= $month . '-01' && $to >= ($today > $month . '-01' ? min($lastDay, $today) : $lastDay);
                $data = CountStore::read($month);
                $days = (array) ($data['days'] ?? []);
                $kept = array_filter($days, static fn (string|int $day): bool => $day < $from || $day > $to, ARRAY_FILTER_USE_KEY);
                // Nobody knows which days are in a damaged file, so it goes with its whole month.
                $files = $isWhole ? $copies : [];
                if ($data === null ? $isWhole : $kept === []) {
                    $files[] = CountStore::getPath($month);
                } elseif ($data !== null && count($kept) < count($days)) {
                    CountStore::write($month, ['days' => $kept]);
                }
                foreach ($files as $file) {
                    if (is_file($file) && !@unlink($file)) {
                        throw new \RuntimeException('Failed to delete ' . $file);
                    }
                }
                $deleted += count($days) - count($kept);
            }

            return $deleted;
        });
    }

    /**
     * One row for each day and one column for each design. Excel needs the byte order mark for names like "Talâ".
     *
     * @param Summary $summary
     */
    public static function toCsv(array $summary): string
    {
        $designs = $summary['totals']['designs'];
        $names = array_count_values(array_column($designs, 'name'));
        $columns = [];
        foreach ($designs as $design) {
            $columns[] = self::toCell($names[$design['name']] > 1 ? $design['name'] . ' (' . $design['id'] . ')' : $design['name']);
        }
        $rows = [['Day', 'Strips', 'Printed sheets', 'Photos taken again', ...$columns, 'Strips without a design']];
        foreach ($summary['days'] as $day) {
            $strips = array_column($day['designs'], 'strips', 'id');
            $rows[] = [
                $day['day'],
                $day['strips'],
                $day['sheets'],
                $day['retakes'],
                ...array_map(static fn (array $design): int => $strips[$design['id']] ?? 0, $designs),
                max(0, $day['strips'] - array_sum($strips)),
            ];
        }

        $handle = fopen('php://temp', 'w+b');
        if ($handle === false) {
            throw new \RuntimeException('Failed to write the CSV.');
        }
        fwrite($handle, "\u{FEFF}");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '', "\r\n");
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Excel runs text that starts like a formula, also after spaces and with the wide signs of Asian keyboards.
     */
    private static function toCell(string $text): string
    {
        $text = (string) preg_replace('/\p{Cc}+/u', ' ', $text);

        return preg_match('/^[\s\p{Z}\p{Cf}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $text) === 1 ? "'" . $text : $text;
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $callback
     */
    private function change(string $day, callable $callback): bool
    {
        return CountStore::count('summary', static function () use ($day, $callback): bool {
            $month = substr($day, 0, 7);
            $data = CountStore::read($month);
            if ($data === null) {
                // Kept for a repair by hand, and as a sign that this month is not complete.
                $copy = $month . '.damaged-' . date('Ymd-His');
                if (!@rename(CountStore::getPath($month), CountStore::getPath($copy))) {
                    throw new \RuntimeException('Failed to set aside the damaged file of ' . $month);
                }
                LoggerService::getInstance()->getLogger('main')->error('The daily summary of a month was damaged.', ['file' => $copy . '.php']);
                $data = [];
            }
            $days = (array) ($data['days'] ?? []);
            $days[$day] = $callback((array) ($days[$day] ?? []));
            CountStore::write($month, ['days' => $days]);

            return true;
        }) ?? false;
    }

    private static function checkRange(string $from, string $to): void
    {
        foreach ([$from, $to] as $day) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts) !== 1 || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new \InvalidArgumentException('A day must look like 2026-12-31.');
            }
        }
        if ($from > $to) {
            throw new \InvalidArgumentException('The first day is after the last day.');
        }
    }

    /**
     * @return array<string, list<string>> The months with counts, each with its damaged files that were set aside
     */
    private static function getMonths(string $from, string $to): array
    {
        $months = [];
        $files = glob(CountStore::getPath('[0-9][0-9][0-9][0-9]-[0-9][0-9]*')) ?: [];
        foreach ($files as $file) {
            $month = substr(basename($file), 0, 7);
            if ($month < substr($from, 0, 7) || $month > substr($to, 0, 7)) {
                continue;
            }
            $months[$month] ??= [];
            if (basename($file) !== $month . '.php') {
                $months[$month][] = $file;
            }
        }
        ksort($months);

        return $months;
    }

    /**
     * @param array<string, mixed> $counts
     * @return Day
     */
    private static function toDay(string $day, array $counts): array
    {
        $designs = [];
        foreach ((array) ($counts['designs'] ?? []) as $id => $design) {
            $designs[] = ['id' => (string) $id, 'name' => (string) ($design['name'] ?? $id), 'strips' => (int) ($design['strips'] ?? 0)];
        }

        return [
            'day' => $day,
            'strips' => (int) ($counts['strips'] ?? 0),
            'sheets' => (int) ($counts['sheets'] ?? 0),
            'retakes' => (int) ($counts['retakes'] ?? 0),
            'designs' => self::sort($designs),
        ];
    }

    /**
     * @param list<Day> $days
     * @return array{strips: int, sheets: int, retakes: int, designs: list<DesignCount>}
     */
    private static function add(array $days): array
    {
        $designs = [];
        foreach ($days as $day) {
            foreach ($day['designs'] as $design) {
                // The last name counts if a design was renamed.
                $designs[$design['id']] = ['strips' => ($designs[$design['id']]['strips'] ?? 0) + $design['strips']] + $design;
            }
        }

        return [
            'strips' => array_sum(array_column($days, 'strips')),
            'sheets' => array_sum(array_column($days, 'sheets')),
            'retakes' => array_sum(array_column($days, 'retakes')),
            'designs' => self::sort(array_values($designs)),
        ];
    }

    /**
     * @param list<DesignCount> $designs
     * @return list<DesignCount> The most chosen first
     */
    private static function sort(array $designs): array
    {
        usort($designs, static fn (array $a, array $b): int => $b['strips'] <=> $a['strips'] ?: strcmp($a['name'], $b['name']));

        return $designs;
    }
}
