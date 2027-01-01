<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Environment;
use Photobooth\Utility\AdminKeypad;
use Photobooth\Utility\EventList;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ProtectedJsonFile;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The shop and each event have their own list, counter, lock, and guests. Those of the running event are used, so the
 * shop finds its own as they were when the event ends.
 */
class PrintManagerService
{
    /**
     * Name of the FileLock for everything that checks or changes the counters.
     */
    public const LOCK = 'print';

    private const SESSION_SECONDS = 172800;
    private const UNDO_SECONDS = 120;

    /**
     * Path to the print database file.
     */
    public string $printDb = '';

    /**
     * Path to the print counter file.
     */
    public string $printCounter = '';

    /**
     * Path to the print lock file.
     */
    public string $printLockFile = '';

    /**
     * Path to the prints of the current guests.
     */
    private readonly string $sessionsFile;

    private readonly ?string $event;

    /**
     * @param string|false|null $event The ID of an event, null for the shop, or false for what runs now
     */
    public function __construct(
        private readonly PaperCounterService $paper = new PaperCounterService(),
        private readonly DailySummaryService $summary = new DailySummaryService(),
        string|false|null $event = false,
        private readonly EventCountService $eventCounts = new EventCountService(),
    ) {
        $this->event = $event === false ? EventService::getInstance()->getRunning()['id'] ?? null : $event;
        $folder = $this->event === null ? FolderEnum::DATA->absolute() : self::getEventFolder($this->event);
        $this->printDb = $folder . DIRECTORY_SEPARATOR . 'printed.csv';
        $this->printCounter = $folder . DIRECTORY_SEPARATOR . 'print.count';
        $this->printLockFile = $folder . DIRECTORY_SEPARATOR . 'print.lock';
        $this->sessionsFile = PathUtility::getAbsolutePath('var/run/print_sessions' . ($this->event === null ? '' : '-' . $this->event) . '.php');
    }

    public static function forShop(): self
    {
        return new self(event: null);
    }

    public static function forEvent(string $id): self
    {
        return new self(event: $id);
    }

    /**
     * Next to the other counts, which are in every backup and stay in an update.
     */
    private static function getEventFolder(string $id): string
    {
        return FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'counts' . DIRECTORY_SEPARATOR . EventList::getName($id);
    }

    /**
     * Names the guest session of this browser. It stays the same when the page is reloaded.
     */
    public static function getSessionKey(): string
    {
        return hash('sha256', (string) session_id());
    }

    /**
     * How many copies the limits still allow. "remaining" is null without a limit,
     * and "reason" names the limit that ends first.
     *
     * @param array<string, mixed> $config  The print settings
     * @param string|null          $session Null for staff, who have no session limit
     * @param int|null             $paid    The prints that guests paid, in place of the session limit
     * @return array{count: int, locked: bool, remaining: int|null, reason: string|null}
     */
    public function getUsage(array $config, ?string $session, ?int $paid = null): array
    {
        $count = $this->getPrintCountFromDB() ?? 0;
        $locked = $this->isPrintLocked();
        $limit = (int) ($config['limit'] ?? 0);
        $sessionLimit = $paid ?? (int) ($config['session_limit'] ?? 0);
        $remaining = null;
        $reason = null;
        if ($locked) {
            $remaining = 0;
            $reason = 'locked';
        } elseif ($limit > 0) {
            // Staff unlock one more round each time the limit is reached.
            $remaining = $limit - $count % $limit;
            $reason = 'event_limit';
        }
        if ($session !== null && ($sessionLimit > 0 || $paid !== null)) {
            $sessionRemaining = max(0, $sessionLimit - $this->getSessionCount($session));
            if ($remaining === null || $sessionRemaining < $remaining) {
                $remaining = $sessionRemaining;
                $reason = 'session_limit';
            }
        }

        return ['count' => $count, 'locked' => $locked, 'remaining' => $remaining, 'reason' => $reason];
    }

    public function getSessionCount(string $session): int
    {
        return (int) ($this->readSessions()[$session]['count'] ?? 0);
    }

    /**
     * Count a print for the event, and for the guest unless staff printed. Locks printing
     * when the limit of the event is reached. Also counts the sheets for the paper counter and
     * the daily summary. The caller holds the lock.
     */
    public function recordPrint(string $filename, string $uniquename, int $copies, int $limit, string $session, bool $isGuest): bool
    {
        $isRecorded = true;
        if (!is_dir(dirname($this->printDb))) {
            // If this fails, the list below cannot be written, and the caller learns about it.
            @mkdir(dirname($this->printDb), 0775, true);
        }
        for ($i = 1; $i <= $copies; $i++) {
            $isRecorded = $this->addToPrintDb($filename, $uniquename . ($copies > 1 ? '-' . $i : '')) && $isRecorded;
        }

        $count = $this->getPrintCountFromDB() ?? 0;
        $isLocking = $limit > 0 && $count > 0 && $count % $limit === 0;
        if ($isLocking) {
            $isRecorded = $this->lockPrint() && $isRecorded;
        }
        $isRecorded = file_put_contents($this->printCounter, $count) !== false && $isRecorded;

        // Neither of them can fail the print. undoPrint() needs what they really counted.
        $counted = ['copies' => $copies, 'day' => $this->summary->addSheets($copies), 'paper' => $this->paper->take($copies)];
        if ($this->event !== null) {
            $counted['event'] = $this->eventCounts->addSheets($this->event, $copies);
        }

        try {
            $this->updateSessions(static function (array $sessions) use ($session, $isGuest, $copies, $uniquename, $isLocking, $counted): array {
                $sessions[$session] = [
                    'count' => ($sessions[$session]['count'] ?? 0) + ($isGuest ? $copies : 0),
                    'time' => time(),
                    'last' => ['id' => $uniquename, 'copies' => $isGuest ? $copies : 0, 'locked' => $isLocking, 'counted' => $counted],
                ];

                return $sessions;
            });
        } catch (\RuntimeException) {
            return false;
        }

        return $isRecorded;
    }

    /**
     * Take back the last print of this browser, which never reached the printer. It is taken back where it was
     * counted, also if an event was started or ended since.
     *
     * @phpstan-impure
     */
    public function undoPrint(string $uniquename, string $session): bool
    {
        if ($this->undoOwnPrint($uniquename, $session)) {
            return true;
        }
        $others = array_map(
            static fn (string $file): string => substr(basename($file, '.php'), strlen('print_sessions-')),
            glob(PathUtility::getAbsolutePath('var/run') . DIRECTORY_SEPARATOR . 'print_sessions-*.php') ?: []
        );
        foreach (array_diff([null, ...array_filter($others, EventList::isId(...))], [$this->event]) as $event) {
            if ((new self($this->paper, $this->summary, $event, $this->eventCounts))->undoOwnPrint($uniquename, $session)) {
                return true;
            }
        }

        return false;
    }

    private function undoOwnPrint(string $uniquename, string $session): bool
    {
        $lock = FileLock::acquire(self::LOCK);
        try {
            $entry = $this->readSessions()[$session] ?? [];
            $last = $entry['last'] ?? null;
            if ($last === null || $last['id'] !== $uniquename || ($entry['time'] ?? 0) < time() - self::UNDO_SECONDS) {
                return false;
            }

            $lines = is_file($this->printDb) ? file($this->printDb) : false;
            if ($lines === false) {
                return false;
            }
            $kept = array_filter($lines, static function (string $line) use ($uniquename): bool {
                $name = (string) (str_getcsv(rtrim($line, "\r\n"), ',', '"', '\\')[3] ?? '');

                return $name !== $uniquename && !str_starts_with($name, $uniquename . '-');
            });
            // The list is never left half written.
            $temporary = $this->printDb . '.tmp';
            if (file_put_contents($temporary, implode('', $kept)) === false || !rename($temporary, $this->printDb)) {
                return false;
            }
            file_put_contents($this->printCounter, $this->getPrintCountFromDB() ?? 0);
            if ($last['locked']) {
                $this->unlockPrint();
            }
            $this->updateSessions(static function (array $sessions) use ($session, $last): array {
                $sessions[$session]['count'] = max(0, $sessions[$session]['count'] - $last['copies']);
                unset($sessions[$session]['last']);

                return $sessions;
            });
            // Last, so a repeated request cannot give the sheets back twice.
            $counted = $last['counted'] ?? null;
            if (isset($counted['day'])) {
                $this->summary->removeSheets($counted['day'], $counted['copies']);
            }
            if (isset($counted['paper'])) {
                $this->paper->giveBack($counted['paper']);
            }
            if ($this->event !== null && ($counted['event'] ?? false) === true) {
                $this->eventCounts->addSheets($this->event, -(int) $counted['copies']);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * The guest is done. The next print counts for a new session.
     */
    public function endSession(string $session): void
    {
        // A print that still runs counts for the guest who is leaving.
        $lock = FileLock::acquire(self::LOCK);
        try {
            $this->updateSessions(static function (array $sessions) use ($session): array {
                unset($sessions[$session]);

                return $sessions;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * The same guest goes on with a new session, for example after the browser was started again.
     */
    public function moveSession(string $from, string $to): void
    {
        $lock = FileLock::acquire(self::LOCK);
        try {
            $this->updateSessions(static function (array $sessions) use ($from, $to): array {
                if (isset($sessions[$from]) && $from !== $to) {
                    $sessions[$to] = ['count' => ($sessions[$from]['count'] ?? 0) + ($sessions[$to]['count'] ?? 0)] + $sessions[$from];
                    unset($sessions[$from]);
                }

                return $sessions;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Start counting at 0 and unlock printing. The print list is kept under a new name.
     */
    public function resetCounter(): bool
    {
        $lock = FileLock::acquire(self::LOCK);
        try {
            if (is_file($this->printDb)) {
                $name = substr($this->printDb, 0, -4) . '-' . date('Y-m-d_His');
                $archive = $name . '.csv';
                for ($i = 2; file_exists($archive); $i++) {
                    $archive = $name . '-' . $i . '.csv';
                }
                // Fails on Windows while the list is open in another program. Then nothing is changed.
                if (!@rename($this->printDb, $archive)) {
                    return false;
                }
            }
            $this->clearCounters();

            return !$this->isPrintLocked() && !file_exists($this->printCounter);
        } finally {
            $lock->release();
        }
    }

    private function clearCounters(): void
    {
        $this->unlockPrint();
        $this->removePrintCounter();
        @unlink($this->sessionsFile);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readSessions(): array
    {
        try {
            return (new ProtectedJsonFile($this->sessionsFile))->read();
        } catch (\RuntimeException) {
            // Damaged by a power cut. Guests can still print.
            return [];
        }
    }

    private function updateSessions(callable $callback): void
    {
        $update = static fn (array $sessions): array => array_filter(
            $callback($sessions),
            static fn (array $entry): bool => $entry['time'] > time() - self::SESSION_SECONDS
        );
        $file = new ProtectedJsonFile($this->sessionsFile);
        try {
            $file->update($update);
        } catch (\RuntimeException) {
            @unlink($this->sessionsFile);
            $file->update($update);
        }
    }

    /**
     * Add a new entry to the print database.
     *
     * @param string $filename The filename associated with the print.
     * @param string $uniquename The unique name associated with the print.
     */
    public function addToPrintDb(string $filename, string $uniquename): bool
    {
        try {
            $csvData = [];
            $csvData[] = date('Y-m-d');
            $csvData[] = date('H:i:s');
            $csvData[] = $filename;
            $csvData[] = $uniquename;
            $handle = fopen($this->printDb, 'a');
            if (!$handle) {
                throw new \Exception('Failed to open print database.');
            }
            if (fputcsv($handle, $csvData, ',', '"', '\\') === false) {
                throw new \Exception('Failed to write to print database.');
            }
            fclose($handle);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get the total count of prints from the print database.
     */
    public function getPrintCountFromDB(): ?int
    {
        try {
            if (file_exists($this->printDb) && is_readable($this->printDb)) {
                $handle = fopen($this->printDb, 'r');
                if (!$handle) {
                    throw new \Exception('Failed to open print database.');
                }
                $linecount = 0;
                while (!feof($handle)) {
                    // fputcsv() ends lines with \n on Windows too.
                    $line = (string) fgets($handle, 4096);
                    $linecount += substr_count($line, "\n");
                }
                fclose($handle);
                return $linecount;
            }
            return intval(0);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get the total count of prints from either the print counter file or the print database.
     */
    public function getPrintCountFromCounter(): ?int
    {
        try {
            if (file_exists($this->printCounter)) {
                $counterContent = file_get_contents($this->printCounter);
                if ($counterContent === false) {
                    throw new \Exception('Failed to read print counter.');
                }
                return (int) $counterContent;
            }
        } catch (\Exception $e) {
            // do nothing
        }

        return $this->getPrintCountFromDB();
    }

    /**
     * Check if printing is currently locked.
     */
    public function isPrintLocked(): bool
    {
        return file_exists($this->printLockFile);
    }

    /**
     * Lock the printing system.
     */
    public function lockPrint(): bool
    {
        try {
            FileUtility::createDirectory(dirname($this->printLockFile));
            $handle = fopen($this->printLockFile, 'w');
            if (!$handle) {
                throw new \Exception('Failed to lock print.');
            }
            fclose($handle);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Unlock the printing system.
     */
    public function unlockPrint(): bool
    {
        try {
            if (file_exists($this->printLockFile) && unlink($this->printLockFile)) {
                return true;
            }
            throw new \Exception('Failed to unlock printing.');
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * @param list<string> $pins From StaffAccessService::getPrintPins(). Without one, no PIN is needed.
     * @throws \DomainException With the HTTP status as its code
     */
    public function unlockPrintWithPin(string $userPin, array $pins): bool
    {
        if ($pins === []) {
            return $this->unlockPrint();
        }
        if (!preg_match('/\A[0-9]{4}\z/', $userPin)) {
            throw new \DomainException('print_unlock_pin_invalid', 403);
        }

        $attemptsFile = @fopen(PathUtility::getAbsolutePath('var/run/print_unlock_attempts.json'), 'c+');
        if ($attemptsFile === false) {
            throw new \RuntimeException('Cannot open print unlock attempts.');
        }

        try {
            if (!flock($attemptsFile, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock print unlock attempts.');
            }

            $now = time();
            $attempts = json_decode((string)stream_get_contents($attemptsFile), true);
            if (!is_array($attempts) || $now >= ($attempts['expires'] ?? 0)) {
                $attempts = ['count' => 0, 'expires' => $now + 300];
            }
            if ($attempts['count'] >= 10) {
                throw new \DomainException('print_unlock_pin_throttled', 429);
            }
            if (array_any($pins, static fn (string $pin): bool => AdminKeypad::isValidPin($userPin, $pin))) {
                return $this->unlockPrint();
            }

            $attempts['count']++;
            $encoded = json_encode($attempts, JSON_THROW_ON_ERROR);
            if (!rewind($attemptsFile) || !ftruncate($attemptsFile, 0) || fwrite($attemptsFile, $encoded) !== strlen($encoded) || !fflush($attemptsFile)) {
                throw new \RuntimeException('Cannot save print unlock attempts.');
            }
            throw new \DomainException('print_unlock_pin_invalid', 403);
        } finally {
            fclose($attemptsFile);
        }
    }

    /**
     * Remove the print database file and the lists kept by earlier resets.
     */
    public function removePrintDb(): bool
    {
        try {
            foreach (glob(substr($this->printDb, 0, -4) . '-*.csv') ?: [] as $archive) {
                unlink($archive);
            }
            if (file_exists($this->printDb) && unlink($this->printDb)) {
                return true;
            }
            throw new \Exception('Failed to remove print database.');
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Remove the print counter file.
     */
    public function removePrintCounter(): bool
    {
        try {
            if (file_exists($this->printCounter) && unlink($this->printCounter)) {
                return true;
            }
            throw new \Exception('Failed to remove print counter.');
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Reset the print system by removing the print database, unlocking print, and removing the print counter.
     */
    public function resetPrint(): void
    {
        $lock = FileLock::acquire(self::LOCK);
        $this->removePrintDb();
        $this->clearCounters();
        $lock->release();
    }

    /**
     * Deletes everything of a deleted event here.
     */
    public function removeEvent(): void
    {
        if ($this->event === null) {
            throw new \LogicException('The shop is no event.');
        }
        $lock = FileLock::acquire(self::LOCK);
        try {
            (new Filesystem())->remove([self::getEventFolder($this->event), $this->sessionsFile]);
        } finally {
            $lock->release();
        }
    }

    public static function getPrinters(): array
    {
        if (!function_exists('exec')) {
            return [];
        }

        if (Environment::isWindows()) {
            exec('powershell.exe -NoProfile -NonInteractive -Command "[Console]::OutputEncoding = [System.Text.Encoding]::UTF8; ConvertTo-Json -InputObject @(Get-Printer -ErrorAction Stop | Select-Object -ExpandProperty Name) -Compress" 2>NUL', $output, $status);
            $names = $status === 0 ? json_decode(implode("\n", $output), true) : null;
            $names = is_array($names) ? array_filter($names, 'is_string') : [];
            return array_combine($names, $names);
        }

        exec('LC_ALL=C lpstat -p 2>/dev/null', $output, $status);
        if ($status !== 0) {
            return [];
        }

        preg_match_all('/^printer (\S+) /m', implode("\n", $output), $matches);
        return array_combine($matches[1], $matches[1]);
    }

    public static function getPrintCommand(string $printer, string $command): string
    {
        if (!str_contains($command, '{printer}')) {
            return $command;
        }
        if ($printer === '') {
            throw new \InvalidArgumentException('Select a printer for the {printer} placeholder.');
        }
        if (Environment::isWindows() && strpbrk($printer, '"%!') !== false) {
            throw new \InvalidArgumentException('The Windows print command cannot safely pass a printer name containing ", % or !.');
        }

        // sprintf still processes the filename and copy placeholders afterwards.
        return str_replace('{printer}', str_replace('%', '%%', escapeshellarg($printer)), $command);
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
