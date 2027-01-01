<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\BackupException;
use Photobooth\Exception\BackupStop;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrivateJsonFile;
use Photobooth\Utility\UsbDrives;
use Photobooth\Utility\VisitCheck;

/**
 * Copies data, config, and private to a USB drive once a day. See the contract in docs/workflow.md.
 *
 * - The start page calls step() while it waits for guests. Each call works for some seconds and stops for a visit.
 * - The folders look like those of Backup Booth, so Restore Booth finds them. A folder that is not finished has
 *   another name and is never offered there.
 * - The drive keeps the last backups. The next one takes the oldest folder and changes only what is different, so a
 *   photo that was deleted on the booth also leaves the drive after some backups.
 * - Only folders with the mark of this booth are ever changed or deleted. Links on the drive are not followed.
 * - Nothing is remembered about a backup that was interrupted. The next one looks what is there already.
 * - Logs only hold reasons, never names of drives or files.
 *
 * @phpstan-import-type Drives from UsbDrives
 * @phpstan-type Settings array{id: string, enabled: bool, since: int, time: string, serial: string, letter: string, label: string}
 * @phpstan-type Job array{path: string, volume: string, folder: string, round: int, scannedAt: int, next: int, count: int, files: int, total: int, copied: int, bytes: int, bytesDone: int, unread: list<string>}
 * @phpstan-type Problem array{reason: string, at: int, needed?: int, free?: int, file?: string}
 * @phpstan-type State array{job: Job|null, last: array{at: int, files: int, bytes: int, folder: string, count: int}|null, problem: Problem|null}
 */
final class BackupService
{
    public const OFF = 'off';
    public const READY = 'ready';
    public const RUNNING = 'running';
    public const PROBLEM = 'problem';

    /** Why a backup stopped, next to those of UsbDrives */
    public const GONE = 'gone';
    public const READ_ONLY = 'read_only';
    public const FULL = 'full';
    public const WRITE_FAILED = 'write_failed';
    /** A file of the booth is in use for a long time or broken. */
    public const READ_FAILED = 'read_failed';
    /** Something else, see the log */
    public const FAILED = 'failed';

    /** So many backups stay on the drive. */
    public const KEEP = 3;
    /** The closed Monday and one more day are normal. */
    public const OLD_SECONDS = 3 * 86400;
    public const DEFAULT_TIME = '19:00';

    private const SOURCES = ['config', 'private', 'data'];
    private const LOCK = 'backup';
    private const NAME = '/^booth-backup-\d{4}-\d{2}-\d{2}_\d{6}$/D';
    private const MARK = 'booth-auto-backup.json';
    /** Restore Booth takes a backup with this file for complete. */
    private const VERSION = 'booth-version.json';
    private const TEMPORARY = 'booth-backup-part.tmp';
    private const CHUNK = 1048576;
    private const VISIT_CHECK_SECONDS = 0.2;
    private const DRIVE_CHECK_SECONDS = 60;
    private const RETRY_SECONDS = 900;
    private const MAX_ROUNDS = 5;
    private const MAX_DEPTH = 20;
    /** Large drives use blocks of this size, so small files need more space than they have bytes. */
    private const BLOCK = 131072;
    private const RESERVE = 50_000_000;
    /** FAT32 only keeps every second second. */
    private const DATE_SLACK = 2;
    private const NEW_STATE = ['job' => null, 'last' => null, 'problem' => null];

    private readonly string $folder;
    private readonly NamedLogger $logger;
    private readonly \Closure $findDrives;
    private readonly \Closure $isVisit;
    private readonly \Closure $findVolume;
    private readonly \Closure $findFreeSpace;
    private readonly \Closure $clock;

    /**
     * @param (\Closure(int): Drives)|null $findDrives Only for tests, like the others
     * @param (\Closure(): bool)|null $isVisit
     * @param (\Closure(string): (string|null))|null $findVolume
     * @param (\Closure(string): (int|null))|null $findFreeSpace
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        ?\Closure $findDrives = null,
        ?\Closure $isVisit = null,
        ?\Closure $findVolume = null,
        ?\Closure $findFreeSpace = null,
        ?\Closure $clock = null,
        private readonly float $seconds = 3.0
    ) {
        $this->folder = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'backup' . DIRECTORY_SEPARATOR;
        $this->logger = LoggerService::getInstance()->getLogger('main');
        $this->findDrives = $findDrives ?? static fn (int $maxAge): array => (new UsbDrives())->find($maxAge);
        $this->isVisit = $isVisit ?? self::isBoothInUse(...);
        // On Windows, PHP gives the serial number of the volume as the number of the device.
        $this->findVolume = $findVolume ?? static function (string $path): ?string {
            clearstatcache(true, $path);
            $status = @stat($path);

            return $status === false ? null : (string) $status['dev'];
        };
        $this->findFreeSpace = $findFreeSpace ?? static function (string $path): ?int {
            $free = @disk_free_space($path);

            return $free === false ? null : (int) $free;
        };
        $this->clock = $clock ?? time(...);
    }

    public static function getInstance(): self
    {
        return $GLOBALS[self::class] ??= new self();
    }

    // ---------------------------------------------------------------- settings

    /**
     * @return array{drives: list<array{letter: string, label: string, free: int, total: int, readOnly: bool, chosen: bool}>, reason: string|null}
     */
    public function getDrives(): array
    {
        $found = ($this->findDrives)(3);
        $serial = $this->readSettings()['serial'];

        return [
            'drives' => array_map(static fn (array $drive): array => [
                'letter' => $drive['letter'],
                'label' => mb_scrub($drive['label'], 'UTF-8'),
                'free' => $drive['free'],
                'total' => $drive['total'],
                'readOnly' => $drive['readOnly'],
                'chosen' => $drive['serial'] === $serial,
            ], $found['drives']),
            'reason' => $found['reason'],
        ];
    }

    /**
     * @param string $time Like "19:00"
     * @param string $letter Empty keeps the drive
     * @throws BackupException
     */
    public function turnOn(string $time, string $letter): void
    {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) !== 1) {
            throw new BackupException(BackupException::TIME);
        }
        $lock = FileLock::acquire(self::LOCK);
        $settings = $this->readSettings();
        $state = $this->readState();
        $before = $settings['serial'];
        if ($letter !== '') {
            $found = ($this->findDrives)(0);
            if ($found['reason'] === UsbDrives::FAILED) {
                throw new BackupException(BackupException::DRIVES_FAILED);
            }
            $drive = array_column($found['drives'], null, 'letter')[strtoupper($letter)] ?? throw new BackupException(BackupException::DRIVE);
            if ($drive['readOnly']) {
                throw new BackupException(BackupException::READ_ONLY);
            }
            $settings = ['serial' => $drive['serial'], 'letter' => $drive['letter'], 'label' => mb_scrub($drive['label'], 'UTF-8')] + $settings;
        }
        if ($settings['serial'] === '') {
            throw new BackupException(BackupException::DRIVE);
        }
        $isNew = !$settings['enabled'];
        if ($isNew || $settings['serial'] !== $before) {
            // What is on another drive says nothing about this one.
            $state = ['job' => null, 'last' => $settings['serial'] === $before ? $state['last'] : null, 'problem' => null];
            $settings['since'] = ($this->clock)();
        }
        $settings['enabled'] = true;
        $settings['time'] = $time;
        $settings['id'] = $settings['id'] !== '' ? $settings['id'] : bin2hex(random_bytes(8));
        $this->write('state', $state);
        $this->write('settings', $settings);
        $lock->release();
        if ($isNew) {
            ActivityLogService::add(ActivityLogService::BACKUP_ON);
        }
    }

    /** The backups stay on the drive. */
    public function turnOff(): void
    {
        $lock = FileLock::acquire(self::LOCK);
        $settings = $this->readSettings();
        $wasOn = $settings['enabled'];
        $this->write('settings', ['enabled' => false] + $settings);
        $this->write('state', ['job' => null, 'problem' => null] + $this->readState());
        $lock->release();
        if ($wasOn) {
            ActivityLogService::add(ActivityLogService::BACKUP_OFF);
        }
    }

    /**
     * Fast, because the drive is not looked at.
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        $settings = $this->readSettings();
        $state = $this->readState();
        $job = $state['job'];

        return [
            'state' => match (true) {
                !$settings['enabled'] => self::OFF,
                $job !== null => self::RUNNING,
                $state['problem'] !== null => self::PROBLEM,
                default => self::READY,
            },
            'time' => $settings['time'],
            'drive' => $settings['serial'] === '' ? null : ['letter' => $settings['letter'], 'label' => $settings['label']],
            'last' => $state['last'],
            'due' => $settings['enabled'] && $this->isDue($settings, $state),
            'old' => $this->isOld(),
            'problem' => $state['problem'],
            'progress' => $job === null ? null : ['round' => $job['round'], 'bytes' => $job['bytes'], 'bytesDone' => min($job['bytes'], $job['bytesDone'])],
        ];
    }

    public function isOn(): bool
    {
        return $this->readSettings()['enabled'];
    }

    /** Whether the owner has to be told that the last backup is too long ago. */
    public function isOld(): bool
    {
        $settings = $this->readSettings();

        return $settings['enabled'] && abs(($this->clock)() - ($this->readState()['last']['at'] ?? $settings['since'])) > self::OLD_SECONDS;
    }

    // ---------------------------------------------------------------- backup

    /**
     * Works for some seconds.
     *
     * @param bool $isAsked The owner wants a backup now, also if it is not time yet
     * @return array{more: bool, waiting: string|null} Whether to call it again soon. "waiting" is "visit" or "busy".
     */
    public function step(bool $isAsked = false): array
    {
        $done = ['more' => false, 'waiting' => null];
        $settings = $this->readSettings();
        if (!$settings['enabled']) {
            return $done;
        }
        $lock = FileLock::tryAcquire(self::LOCK);
        if ($lock === null) {
            return ['more' => true, 'waiting' => 'busy'];
        }
        $settings = $this->readSettings();
        $state = $this->readState();
        $now = ($this->clock)();
        $job = $state['job'];
        if (!$settings['enabled'] || ($job === null && !$isAsked && (!$this->isDue($settings, $state)
            || ($state['problem'] !== null && abs($now - $state['problem']['at']) < self::RETRY_SECONDS)))) {
            return $done;
        }
        if (($this->isVisit)()) {
            return ['more' => true, 'waiting' => 'visit'];
        }

        $problem = null;
        $isFinished = false;
        try {
            $path = $this->findDrive($settings, $job === null ? 0 : self::DRIVE_CHECK_SECONDS);
            if ($job === null || $job['path'] !== $path) {
                $job = $this->start($settings, $path);
            }
            [$job, $isFinished] = $this->work($settings, $job);
            $last = $isFinished ? $this->finish($settings, $job) : $state['last'];
        } catch (\Throwable $e) {
            $problem = $e instanceof BackupStop ? $e->problem : ['reason' => self::FAILED];
            // Windows gives the same error for many problems, so the drive is looked at again.
            if ($job !== null && ($this->findVolume)($job['path']) !== $job['volume']) {
                $problem = ['reason' => self::GONE];
            }
            $isFinished = false;
            $last = $state['last'];
            $this->logger->error('The automatic backup stopped.', ['reason' => $problem['reason'], 'error' => $e::class, 'line' => $e->getLine()]);
        }
        $this->write('state', [
            'job' => $problem !== null || $isFinished ? null : $job,
            'last' => $last,
            'problem' => $problem === null ? null : $problem + ['at' => ($this->clock)()],
        ]);
        $lock->release();
        if ($isFinished) {
            $this->logger->info('The automatic backup is finished.', ['files' => $job['files'], 'copied' => $job['copied']]);
            ActivityLogService::add(ActivityLogService::BACKUP_DONE, ['count' => $job['files']], ActivityLogService::BOOTH);
        }

        return ['more' => $problem === null && !$isFinished, 'waiting' => null];
    }

    /**
     * @param Settings $settings
     * @param State $state
     */
    private function isDue(array $settings, array $state): bool
    {
        if ($state['job'] !== null) {
            return true;
        }
        $now = ($this->clock)();
        $last = $state['last']['at'] ?? null;
        $planned = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->setTime((int) substr($settings['time'], 0, 2), (int) substr($settings['time'], 3));
        if ($planned->getTimestamp() > $now) {
            $planned = $planned->modify('-1 day');
        }

        // A date in the future comes from a wrong clock.
        return $last === null || $last < $planned->getTimestamp() || $last > $now + 86400;
    }

    /**
     * By its serial number, so another drive with the same letter is never used.
     *
     * @param Settings $settings
     * @throws BackupStop
     */
    private function findDrive(array $settings, int $maxAge): string
    {
        $found = ($this->findDrives)($maxAge);
        if ($found['reason'] === UsbDrives::FAILED || $found['reason'] === UsbDrives::PLATFORM) {
            throw new BackupStop(['reason' => $found['reason']]);
        }
        $drive = array_column($found['drives'], null, 'serial')[$settings['serial']] ?? throw new BackupStop(['reason' => self::GONE]);
        if ($drive['readOnly']) {
            throw new BackupStop(['reason' => self::READ_ONLY]);
        }

        return $drive['path'];
    }

    /**
     * Finds the folder to work in: one that was interrupted, a new one, or the oldest.
     *
     * @param Settings $settings
     * @return Job
     * @throws BackupStop
     */
    private function start(array $settings, string $path): array
    {
        $volume = ($this->findVolume)($path) ?? throw new BackupStop(['reason' => self::GONE]);
        $name = 'booth-unfinished-' . $settings['id'];
        $folder = self::join($path, $name);
        $type = self::getType($folder);
        if ($type === null) {
            $own = $this->findOwn($settings, $path);
            $free = ($this->findFreeSpace)($path);
            $needed = self::RESERVE + array_sum(array_map(self::getSpace(...), array_filter($this->listSource(), static fn (array $file): bool => $file['size'] !== null)));
            // One complete backup always stays.
            if (count($own) >= self::KEEP || ($free !== null && $free < $needed && count($own) > 1)) {
                $this->rename(self::join($path, $own[0]), $folder);
            } elseif ($free !== null && $free < $needed) {
                throw new BackupStop(['reason' => self::FULL, 'needed' => $needed, 'free' => $free]);
            } elseif (!@mkdir($folder)) {
                throw new BackupStop(['reason' => self::WRITE_FAILED]);
            }
        } elseif ($type !== 'dir') {
            throw new BackupStop(['reason' => self::WRITE_FAILED]);
        }
        $this->put($folder . '/' . self::MARK, json_encode(['booth' => $settings['id']], JSON_THROW_ON_ERROR));
        self::remove($folder . '/' . self::VERSION);

        return [
            'path' => $path, 'volume' => $volume, 'folder' => $name, 'round' => 0, 'scannedAt' => 0, 'next' => 0, 'count' => 0,
            'files' => 0, 'total' => 0, 'copied' => 0, 'bytes' => 0, 'bytesDone' => 0, 'unread' => [],
        ];
    }

    /**
     * Complete backups of this booth, the oldest first. A folder of Backup Booth has no mark, so it is not one of them.
     *
     * @param Settings $settings
     * @return list<string>
     */
    private function findOwn(array $settings, string $path): array
    {
        $names = [];
        foreach (@scandir($path) ?: [] as $name) {
            $folder = self::join($path, $name);
            if (preg_match(self::NAME, $name) === 1 && self::getType($folder) === 'dir' && self::getType($folder . '/' . self::MARK) === 'file') {
                $mark = json_decode((string) @file_get_contents($folder . '/' . self::MARK), true);
                if (is_array($mark) && ($mark['booth'] ?? null) === $settings['id']) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * @param Settings $settings
     * @param Job $job
     * @return array{Job, bool} And whether everything is on the drive
     * @throws BackupStop
     */
    private function work(array $settings, array $job): array
    {
        $end = microtime(true) + $this->seconds;
        $nextCheck = microtime(true) + self::VISIT_CHECK_SECONDS;
        $isFirst = true;
        $queue = $job['round'] === 0 ? [] : $this->readQueue($job);
        while (true) {
            if ($job['next'] >= count($queue)) {
                if ($job['round'] >= self::MAX_ROUNDS) {
                    if ($job['unread'] !== []) {
                        throw new BackupStop(['reason' => self::READ_FAILED, 'file' => mb_scrub($job['unread'][0], 'UTF-8')]);
                    }

                    return [$job, true];
                }
                [$job, $queue] = $this->scan($settings, $job);
                if ($queue === []) {
                    return [$job, true];
                }
            }
            // At least one file, so it always gets on
            if (!$isFirst && microtime(true) >= $end) {
                return [$job, false];
            }
            $isFirst = false;
            if (microtime(true) >= $nextCheck) {
                if (($this->isVisit)()) {
                    return [$job, false];
                }
                $nextCheck = microtime(true) + self::VISIT_CHECK_SECONDS;
            }
            if (($this->findVolume)($job['path']) !== $job['volume']) {
                throw new BackupStop(['reason' => self::GONE]);
            }
            [$name, $size] = $queue[$job['next']];
            $isRead = $this->copy($name, self::join($job['path'], $job['folder']));
            if ($isRead) {
                $job['copied']++;
            } else {
                $job['unread'][] = $name;
            }
            $job['next']++;
            $job['bytesDone'] += $size;
        }
    }

    /**
     * Compares the booth with the folder, deletes what the booth does not have any more, and lists what to copy.
     * Files can change while they are copied, so this is repeated until nothing is left.
     *
     * @param Settings $settings
     * @param Job $job
     * @return array{Job, list<array{string, int}>}
     * @throws BackupStop
     */
    private function scan(array $settings, array $job): array
    {
        $scannedAt = time();
        $source = $this->listSource();
        $folder = self::join($job['path'], $job['folder']);
        $target = [];
        foreach (self::SOURCES as $name) {
            $type = self::getType($folder . '/' . $name);
            if ($type !== null) {
                $target += [$name => $type === 'dir' ? self::DIRECTORY : self::getFile($folder . '/' . $name)];
                $target += $type === 'dir' ? self::list($folder, $name, false) : [];
            }
        }
        // What is inside a folder goes first.
        foreach (array_reverse($target, true) as $name => $file) {
            $name = (string) $name;
            if (!isset($source[$name]) || ($source[$name]['size'] === null) !== ($file['size'] === null)) {
                self::remove($folder . '/' . $name);
                unset($target[$name]);
            }
        }
        self::remove($folder . '/' . self::TEMPORARY);

        $queue = [];
        $needed = 0;
        $unread = array_flip($job['unread']);
        foreach ($source as $name => $file) {
            $name = (string) $name;
            $copy = $target[$name] ?? null;
            if ($file['size'] === null) {
                if ($copy === null && !@mkdir($folder . '/' . $name)) {
                    throw new BackupStop(['reason' => self::WRITE_FAILED]);
                }
                continue;
            }
            // Some drives do not keep the date. Then only a newer file counts, or it would never end.
            $isSame = $copy !== null && $copy['size'] === $file['size'] && !isset($unread[$name])
                && (abs($copy['date'] - $file['date']) <= self::DATE_SLACK || ($job['round'] > 0 && $file['date'] < $job['scannedAt'] - self::DATE_SLACK));
            if (!$isSame) {
                $queue[] = [$name, $file['size']];
                $needed += self::getSpace($file);
            }
        }
        $own = $this->findOwn($settings, $job['path']);
        while (($free = ($this->findFreeSpace)($job['path'])) !== null && $free < $needed) {
            if (count($own) < 2) {
                throw new BackupStop(['reason' => self::FULL, 'needed' => $needed, 'free' => $free]);
            }
            self::remove(self::join($job['path'], (string) array_shift($own)));
        }

        $files = array_filter($source, static fn (array $file): bool => $file['size'] !== null);
        $this->write('files', $queue);
        $job = [
            'round' => $job['round'] + 1, 'scannedAt' => $scannedAt, 'next' => 0, 'count' => count($queue), 'files' => count($files),
            'total' => (int) array_sum(array_column($files, 'size')), 'bytes' => (int) array_sum(array_column($queue, 1)), 'bytesDone' => 0, 'unread' => [],
        ] + $job;

        return [$job, $queue];
    }

    /**
     * @param Job $job
     * @return list<array{string, int}>
     */
    private function readQueue(array $job): array
    {
        $queue = $this->read('files');

        // Without the list, the next look at the drive finds what is missing.
        /** @phpstan-ignore return.type */
        return count($queue) === $job['count'] && array_is_list($queue) ? $queue : [];
    }

    /**
     * @return bool False if the booth cannot read the file now
     * @throws BackupStop
     */
    private function copy(string $name, string $folder): bool
    {
        $source = PathUtility::getAbsolutePath($name);
        clearstatcache(true, $source);
        $input = @fopen($source, 'rb');
        if ($input === false) {
            // Deleted in the meantime
            return !file_exists($source);
        }
        $temporary = $folder . '/' . self::TEMPORARY;
        $target = $folder . '/' . $name;
        $hash = hash_init('xxh128');
        self::remove($temporary);
        $output = @fopen($temporary, 'xb');
        try {
            if ($output === false) {
                throw new BackupStop(['reason' => self::WRITE_FAILED]);
            }
            $date = (int) (fstat($input)['mtime'] ?? 0);
            while (!feof($input)) {
                $data = @fread($input, self::CHUNK);
                if ($data === false) {
                    return false;
                }
                hash_update($hash, $data);
                if ($data !== '' && @fwrite($output, $data) !== strlen($data)) {
                    throw new BackupStop(['reason' => (($this->findFreeSpace)($folder) ?? self::BLOCK) < self::BLOCK ? self::FULL : self::WRITE_FAILED]);
                }
            }
            if (!fflush($output) || !@fsync($output)) {
                throw new BackupStop(['reason' => self::WRITE_FAILED]);
            }
        } finally {
            fclose($input);
            if ($output !== false) {
                @fclose($output);
            }
        }
        if (@hash_file('xxh128', $temporary) !== hash_final($hash)) {
            throw new BackupStop(['reason' => self::WRITE_FAILED]);
        }
        @touch($temporary, $date);
        // The name could be a link by now, but renaming only replaces the link itself.
        $this->rename($temporary, $target);

        return true;
    }

    /**
     * @param Settings $settings
     * @param Job $job
     * @return array{at: int, files: int, bytes: int, folder: string, count: int}
     */
    private function finish(array $settings, array $job): array
    {
        $now = ($this->clock)();
        $folder = self::join($job['path'], $job['folder']);
        for ($at = $now; file_exists(self::join($job['path'], $name = 'booth-backup-' . date('Y-m-d_His', $at))); $at++) {
        }
        $this->put($folder . '/' . self::VERSION, (string) file_get_contents(PathUtility::getAbsolutePath('package.json')));
        $this->rename($folder, self::join($job['path'], $name));

        return ['at' => $now, 'files' => $job['files'], 'bytes' => $job['total'], 'folder' => $name, 'count' => count($this->findOwn($settings, $job['path']))];
    }

    // ---------------------------------------------------------------- files

    private const DIRECTORY = ['size' => null, 'date' => 0];

    /**
     * @return array<string, array{size: int|null, date: int}> By the path below the booth. A folder has no size.
     * @throws BackupStop
     */
    private function listSource(): array
    {
        $files = [];
        foreach (self::SOURCES as $name) {
            $folder = PathUtility::getAbsolutePath($name);
            if (is_dir($folder) || is_link($folder)) {
                // The photo folder can be a link to another drive.
                $files += [$name => self::DIRECTORY] + self::list(rtrim(PathUtility::getRootPath(), '/\\'), $name, true);
            }
        }

        return $files;
    }

    /**
     * Folders come before what is in them.
     *
     * @param list<string> $parents Real paths, so a link that leads back does not go on forever
     * @return array<string, array{size: int|null, date: int}>
     * @throws BackupStop
     */
    private static function list(string $root, string $folder, bool $withLinks, array $parents = []): array
    {
        $files = [];
        $real = realpath($root . '/' . $folder);
        if (in_array($real, $parents, true) || count($parents) >= self::MAX_DEPTH) {
            return [];
        }
        $names = @scandir($root . '/' . $folder);
        if ($names === false && $withLinks) {
            // It must not look empty, or its copy would be deleted.
            throw new BackupStop(['reason' => self::READ_FAILED, 'file' => mb_scrub($folder, 'UTF-8')]);
        }
        foreach ($names ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $folder . '/' . $name;
            $isLink = is_link($root . '/' . $path);
            if (is_dir($root . '/' . $path) && ($withLinks || !$isLink)) {
                $files[$path] = self::DIRECTORY;
                $files += self::list($root, $path, $withLinks, [...$parents, (string) $real]);
            } elseif ($withLinks ? is_file($root . '/' . $path) : true) {
                $files[$path] = self::getFile($root . '/' . $path);
            }
        }

        return $files;
    }

    /**
     * @return array{size: int, date: int}
     */
    private static function getFile(string $path): array
    {
        clearstatcache(true, $path);
        $status = @stat($path);

        return ['size' => $status['size'] ?? 0, 'date' => $status['mtime'] ?? 0];
    }

    /**
     * @param array{size: int|null, date: int} $file
     */
    private static function getSpace(array $file): int
    {
        return (int) ceil(($file['size'] ?? 0) / self::BLOCK) * self::BLOCK;
    }

    /**
     * Of the entry itself, also if it is a link.
     */
    private static function getType(string $path): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            return 'link';
        }
        $type = @filetype($path);

        return $type === false ? null : $type;
    }

    /**
     * Also folders with everything in them. Of a link, only the link itself goes.
     *
     * @throws BackupStop
     */
    private static function remove(string $path): void
    {
        $type = self::getType($path);
        if ($type === 'dir') {
            foreach (@scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    self::remove($path . '/' . $name);
                }
            }
        }
        // Windows removes a link to a folder like a folder.
        if ($type !== null && !($type === 'dir' ? @rmdir($path) : (@unlink($path) || @rmdir($path)))) {
            throw new BackupStop(['reason' => self::WRITE_FAILED]);
        }
    }

    private function put(string $path, string $content): void
    {
        self::remove($path);
        $file = @fopen($path, 'xb');
        $isDone = $file !== false && @fwrite($file, $content) === strlen($content) && fflush($file) && @fsync($file);
        if ($file !== false) {
            fclose($file);
        }
        if (!$isDone) {
            throw new BackupStop(['reason' => self::WRITE_FAILED]);
        }
    }

    /**
     * A virus scanner can have a new file for a moment.
     */
    private function rename(string $from, string $to): void
    {
        for ($try = 0; !@rename($from, $to); $try++) {
            if ($try >= 5) {
                throw new BackupStop(['reason' => self::WRITE_FAILED]);
            }
            usleep(100000);
        }
    }

    /** The path of a drive ends with a backslash. */
    private static function join(string $root, string $path): string
    {
        return rtrim($root, '/\\') . '/' . $path;
    }

    private static function isBoothInUse(): bool
    {
        // The lock ends right here, so a print never waits for the backup.
        return FileLock::tryAcquire(PrintManagerService::LOCK) === null
            || VisitCheck::getSecondsLeft(time(), [PrintManagerService::getInstance()->printDb]) > 0;
    }

    // ---------------------------------------------------------------- state

    /**
     * @return Settings
     */
    private function readSettings(): array
    {
        /** @phpstan-ignore return.type */
        return $this->read('settings') + ['id' => '', 'enabled' => false, 'since' => 0, 'time' => self::DEFAULT_TIME, 'serial' => '', 'letter' => '', 'label' => ''];
    }

    /**
     * @return State
     */
    private function readState(): array
    {
        /** @phpstan-ignore return.type */
        return $this->read('state') + self::NEW_STATE;
    }

    /**
     * @return array<mixed>
     */
    private function read(string $name): array
    {
        try {
            return PrivateJsonFile::read($this->folder . $name . '.php');
        } catch (\RuntimeException) {
            $this->logger->error('A file of the automatic backup cannot be read.', ['file' => $name]);

            return [];
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function write(string $name, array $data): void
    {
        PrivateJsonFile::write($this->folder . $name . '.php', $data);
    }
}
