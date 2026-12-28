<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Utility\CountStore;

/**
 * Counts the 4x6 inch sheets that are left in the printer. One copy is one sheet.
 *
 * The booth cannot ask the printer, so staff enter the number. PrintManagerService subtracts the prints.
 *
 * @phpstan-type Status array{state: 'off'|'ok'|'low'|'empty', sheets: int|null, warning: int, damaged: bool}
 * @phpstan-type Taken array{load: string, sheets: int}
 */
final class PaperCounterService
{
    public const MAX_SHEETS = 100000;

    private const FILE = 'paper';
    private const DEFAULT_WARNING = 20;

    /**
     * @return Status
     */
    public function getStatus(): array
    {
        return CountStore::change(fn (): array => self::toStatus(CountStore::read(self::FILE)));
    }

    /**
     * For the mark on the lock of the start page, which guests can see. Never throws.
     */
    public function needsStaff(): bool
    {
        return CountStore::count('paper', static function (): bool {
            $status = self::toStatus(CountStore::read(self::FILE));

            return $status['damaged'] || in_array($status['state'], ['low', 'empty'], true);
        }) ?? false;
    }

    /**
     * @return Status
     */
    public function setSheets(int $sheets): array
    {
        // A print from before this moment must not give its sheets back to the new number.
        return $this->save(['sheets' => $sheets, 'load' => bin2hex(random_bytes(8))]);
    }

    /**
     * @return Status
     */
    public function setWarning(int $warning): array
    {
        return $this->save(['warning' => $warning]);
    }

    /**
     * Keeps the warning number for the next time.
     *
     * @return Status
     */
    public function turnOff(): array
    {
        return $this->save(['sheets' => null, 'load' => null]);
    }

    /**
     * Subtract a print. Never throws.
     *
     * @return Taken|null What giveBack() needs. Null if nothing was subtracted.
     */
    public function take(int $copies): ?array
    {
        return CountStore::count('paper', static function () use ($copies): ?array {
            $data = CountStore::read(self::FILE);
            if ($data === null) {
                throw new \RuntimeException('The paper counter is damaged.');
            }
            if (!isset($data['sheets'], $data['load'])) {
                return null;
            }
            $taken = min($copies, (int) $data['sheets']);
            if ($taken <= 0) {
                return null;
            }
            CountStore::write(self::FILE, ['sheets' => (int) $data['sheets'] - $taken] + $data);

            return ['load' => (string) $data['load'], 'sheets' => $taken];
        });
    }

    /**
     * Add the sheets of a print that never reached the printer. Never throws.
     *
     * @param Taken $taken
     */
    public function giveBack(array $taken): void
    {
        CountStore::count('paper', static function () use ($taken): void {
            $data = CountStore::read(self::FILE);
            if (isset($data['sheets'], $data['load']) && $data['load'] === $taken['load']) {
                CountStore::write(self::FILE, ['sheets' => (int) $data['sheets'] + $taken['sheets']] + $data);
            }
        });
    }

    /**
     * @param array<string, mixed> $change
     * @return Status
     */
    private function save(array $change): array
    {
        return CountStore::change(static function () use ($change): array {
            $data = CountStore::read(self::FILE);
            if ($data === null && !array_key_exists('sheets', $change)) {
                throw new \DomainException('The number of sheets is lost and has to be entered again.', 409);
            }
            $data = $change + ($data ?? []) + ['warning' => self::DEFAULT_WARNING];
            CountStore::write(self::FILE, $data);

            return self::toStatus($data);
        });
    }

    /**
     * @param array<string, mixed>|null $data
     * @return Status
     */
    private static function toStatus(?array $data): array
    {
        $sheets = isset($data['sheets']) ? max(0, (int) $data['sheets']) : null;
        $warning = (int) ($data['warning'] ?? self::DEFAULT_WARNING);

        return [
            'state' => match (true) {
                $sheets === null => 'off',
                $sheets === 0 => 'empty',
                $sheets <= $warning => 'low',
                default => 'ok',
            },
            'sheets' => $sheets,
            'warning' => $warning,
            'damaged' => $data === null,
        ];
    }
}
