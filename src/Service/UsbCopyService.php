<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\UsbCopyException;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PrivateJsonFile;
use Photobooth\Utility\UsbDrives;

/**
 * Copies the photos of an event to a USB stick for the host. See the contract in docs/workflow.md.
 *
 * - The page calls step() again and again. Each call copies for about a second, and nothing runs in between. The state
 *   is in var/usb-copy, so a copy goes on after a restart.
 * - It only adds. A file is written under a temporary name, flushed, read back, and compared with the photo byte by
 *   byte. Only then it gets its name. The only files that are ever deleted are those with the temporary names.
 * - If a file with the name exists, it is compared, too. The same content is skipped. With other content, the next
 *   free number is taken, and the next copy finds that file again.
 * - A drive counts as the same as long as its serial number is the same. Windows is asked at the start and every
 *   few seconds, and the volume is checked before each file.
 * - Logs only hold reasons, never the names of hosts, drives, or folders.
 *
 * @phpstan-import-type Drive from UsbDrives
 * @phpstan-import-type Drives from UsbDrives
 * @phpstan-type Current array{phase: string, offset: int, number: int, tries: int}
 * @phpstan-type Job array{
 *     id: string,
 *     state: string,
 *     reason: string|null,
 *     event: string,
 *     name: string,
 *     drive: string,
 *     label: string,
 *     serial: string,
 *     path: string,
 *     volume: string,
 *     folder: string,
 *     strips: bool,
 *     photos: bool,
 *     files: list<array{string, string}>,
 *     next: int,
 *     current: Current|null,
 *     isClean: bool,
 *     copied: int,
 *     skipped: int,
 *     missing: list<string>,
 *     bytes: int,
 *     bytesDone: int,
 *     startedAt: int,
 *     endedAt: int|null,
 *     remembered: bool
 * }
 */
class UsbCopyService
{
    public const NONE = 'none';
    public const COPYING = 'copying';
    public const STOPPED = 'stopped';
    public const DONE = 'done';

    /** Why a copy stopped, next to those of UsbCopyException and UsbDrives */
    public const GONE = 'gone';
    public const CHANGED = 'changed';
    public const WRITE_FAILED = 'write_failed';
    /** What was read back is not the photo. The stick may be broken. */
    public const VERIFY_FAILED = 'verify_failed';
    /** A file or a link has the name of a folder that is needed. */
    public const FOLDER = 'folder';

    private const LOCK = 'usb-copy';
    private const STRIPS = 'Strips';
    private const PHOTOS = 'Photos';
    private const TEMPORARY = '/^booth-copy-[0-9a-f]{16}\.tmp$/D';
    private const CHUNK = 262144;
    /** Windows takes the bytes much faster than a slow stick, so it has to catch up often. */
    private const BYTES_AT_ONCE = 2097152;
    /** Between two looks for a visit, and between two questions to Windows about the drives */
    private const VISIT_CHECK_SECONDS = 0.2;
    private const DRIVE_CHECK_SECONDS = 20;
    /** The same as for the photo cleanup */
    private const VISIT_SECONDS = 120;
    private const MAX_TRIES = 3;
    private const MAX_NUMBER = 999;
    /** Large sticks use blocks of this size, so small files need more space than they have bytes. */
    private const BLOCK = 131072;
    private const MAX_FOLDER_LENGTH = 100;

    private readonly string $file;
    private readonly NamedLogger $logger;
    private readonly \Closure $findDrives;
    private readonly \Closure $findActivity;
    private readonly \Closure $findVolume;
    private readonly \Closure $findFreeSpace;

    /**
     * @param \Closure(string): (array<string, mixed>|null) $findEvent
     * @param \Closure(string): array{strips: list<string>, photos: list<string>} $findPhotos
     * @param \Closure(string, array{strips: list<string>, photos: list<string>}): mixed $rememberCopy The names that are on the stick now
     * @param (\Closure(int): Drives)|null $findDrives Only for tests, like the others
     * @param (\Closure(): (string|null))|null $findActivity
     * @param (\Closure(string): (string|null))|null $findVolume
     * @param (\Closure(string): (int|null))|null $findFreeSpace
     */
    final public function __construct(
        private readonly \Closure $findEvent,
        private readonly \Closure $findPhotos,
        private readonly \Closure $rememberCopy,
        ?\Closure $findDrives = null,
        ?\Closure $findActivity = null,
        ?\Closure $findVolume = null,
        ?\Closure $findFreeSpace = null,
        private readonly float $seconds = 1.0
    ) {
        $this->file = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'usb-copy' . DIRECTORY_SEPARATOR . 'copy.php';
        $this->logger = LoggerService::getInstance()->getLogger('main');
        $this->findDrives = $findDrives ?? static fn (int $maxAge): array => (new UsbDrives())->find($maxAge);
        $this->findActivity = $findActivity ?? self::getActivity(...);
        $this->findVolume = $findVolume ?? self::getVolume(...);
        $this->findFreeSpace = $findFreeSpace ?? static function (string $path): ?int {
            $free = @disk_free_space($path);

            return $free === false ? null : (int) $free;
        };
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $events = EventService::getInstance();
            $GLOBALS[self::class] = new self($events->get(...), $events->getPhotos(...), $events->rememberCopy(...));
        }

        return $GLOBALS[self::class];
    }

    /**
     * @return array{drives: list<array{letter: string, label: string, free: int, total: int, fileSystem: string, readOnly: bool}>, reason: string|null}
     */
    public function getDrives(): array
    {
        $found = ($this->findDrives)(3);

        return [
            'drives' => array_map(static fn (array $drive): array => [
                'letter' => $drive['letter'],
                'label' => $drive['label'],
                'free' => $drive['free'],
                'total' => $drive['total'],
                'fileSystem' => $drive['fileSystem'],
                'readOnly' => $drive['readOnly'],
            ], $found['drives']),
            'reason' => $found['reason'],
        ];
    }

    /**
     * Takes the place of an earlier copy. What that one already copied is found and skipped.
     *
     * @return array<string, mixed> Like getStatus()
     * @throws UsbCopyException
     */
    public function start(string $eventId, string $letter, bool $withStrips, bool $withPhotos): array
    {
        if (!$withStrips && !$withPhotos) {
            throw new UsbCopyException(UsbCopyException::CHOICE);
        }
        $event = ($this->findEvent)($eventId);
        if ($event === null) {
            throw new UsbCopyException(UsbCopyException::EVENT);
        }
        $lock = FileLock::acquire(self::LOCK);
        $startedAt = time();
        $photos = ($this->findPhotos)($eventId);
        $files = [];
        $sizes = [];
        $isThere = false;
        foreach ([self::STRIPS => $withStrips ? $photos['strips'] : [], self::PHOTOS => $withPhotos ? $photos['photos'] : []] as $folder => $names) {
            foreach ($names as $name) {
                // What cannot be found counts as missing in the end, so staff know about it.
                $files[] = [$folder, $name];
                $source = $this->findSource($name);
                $sizes[] = $source[1] ?? 0;
                $isThere = $isThere || $source !== null;
            }
        }
        if (!$isThere) {
            throw new UsbCopyException(UsbCopyException::NOTHING);
        }

        $found = ($this->findDrives)(0);
        if ($found['reason'] === UsbDrives::FAILED) {
            throw new UsbCopyException(UsbCopyException::DRIVES_FAILED);
        }
        $drive = array_column($found['drives'], null, 'letter')[strtoupper($letter)] ?? null;
        $volume = $drive === null ? null : ($this->findVolume)($drive['path']);
        if ($drive === null || $volume === null) {
            throw new UsbCopyException(UsbCopyException::DRIVE);
        }
        if ($drive['readOnly']) {
            throw new UsbCopyException(UsbCopyException::READ_ONLY);
        }

        $job = [
            'id' => bin2hex(random_bytes(4)),
            'state' => self::COPYING,
            'reason' => null,
            'event' => $eventId,
            'name' => self::toText($event['name'] ?? ''),
            'drive' => $drive['letter'],
            'label' => self::toText($drive['label']),
            'serial' => $drive['serial'],
            'path' => $drive['path'],
            'volume' => $volume,
            'folder' => self::getFolderName(self::toText($event['date'] ?? ''), self::toText($event['name'] ?? '')),
            'strips' => $withStrips,
            'photos' => $withPhotos,
            'files' => $files,
            'next' => 0,
            'current' => null,
            'isClean' => false,
            'copied' => 0,
            'skipped' => 0,
            'missing' => [],
            'bytes' => array_sum($sizes),
            'bytesDone' => 0,
            'startedAt' => $startedAt,
            'endedAt' => null,
            'remembered' => false,
        ];
        $before = $this->readJob();
        if ($before !== null) {
            $this->removeTemporary($before);
        }
        $this->checkSpace($job, $sizes);
        $this->writeJob($job);
        $lock->release();

        return $this->describe($job, null);
    }

    /**
     * Copies for about a second. Call it until the state is "done" or "stopped".
     *
     * @return array<string, mixed> Like getStatus()
     */
    public function step(): array
    {
        $lock = FileLock::tryAcquire(self::LOCK);
        $job = $this->readJob();
        if ($job === null || $job['state'] !== self::COPYING) {
            return $this->describe($job, null);
        }
        if ($lock === null) {
            // Another page does the same.
            return $this->describe($job, 'busy');
        }
        $activity = ($this->findActivity)();
        if ($activity !== null) {
            return $this->describe($job, $activity);
        }
        $found = ($this->findDrives)(self::DRIVE_CHECK_SECONDS);
        $drive = array_column($found['drives'], null, 'letter')[$job['drive']] ?? null;
        $reason = match (true) {
            $found['reason'] === UsbDrives::FAILED => UsbCopyException::DRIVES_FAILED,
            $drive === null => self::GONE,
            $drive['serial'] !== $job['serial'] => self::CHANGED,
            default => $this->checkVolume($job),
        };
        if ($reason === null) {
            [$job, $reason, $activity] = $this->work($job);
        }
        if ($reason !== null) {
            if ($reason !== self::GONE && $reason !== self::CHANGED) {
                $this->removeTemporary($job);
            }
            $job['state'] = self::STOPPED;
            $job['reason'] = $reason;
            $job['current'] = null;
            $job['endedAt'] = time();
            $this->logger->error('The copy to a USB drive stopped.', ['reason' => $reason]);
        } elseif ($job['next'] >= count($job['files'])) {
            $job = $this->finish($job);
        }
        $this->writeJob($job);
        $lock->release();

        return $this->describe($job, $job['state'] === self::COPYING ? $activity : null);
    }

    /**
     * "state" is none, copying, waiting (for "waiting": visit, print, or busy), stopped (for "reason"), or done.
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        $job = $this->readJob();

        return $this->describe($job, $job !== null && $job['state'] === self::COPYING ? ($this->findActivity)() : null);
    }

    /**
     * Files that are already copied stay on the stick.
     *
     * @return array<string, mixed> Like getStatus()
     */
    public function cancel(): array
    {
        $lock = FileLock::acquire(self::LOCK);
        $job = $this->readJob();
        if ($job !== null) {
            $this->removeTemporary($job);
        }
        if (is_file($this->file) && !@unlink($this->file)) {
            throw new \RuntimeException('The state of the copy could not be deleted.');
        }
        $lock->release();

        return $this->describe(null, null);
    }

    /**
     * "<date> <name>" as Windows allows it.
     */
    public static function getFolderName(string $date, string $name): string
    {
        $text = mb_scrub(trim($date . ' ' . $name), 'UTF-8');
        $text = (string) preg_replace('/[<>:"\/\\\\|?*]/', '-', $text);
        // Control characters, and those that turn the direction of the text around
        $text = (string) preg_replace('/[\p{Cc}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', $text);
        $text = (string) preg_replace('/[\p{Z}\s]+/u', ' ', $text);
        // Windows counts UTF-16 units. An emoji or a letter with its accents stays whole.
        $short = '';
        $length = 0;
        preg_match_all('/\X/u', $text, $match);
        foreach ($match[0] as $character) {
            $length += intdiv(strlen(mb_convert_encoding($character, 'UTF-16LE', 'UTF-8')), 2);
            if ($length > self::MAX_FOLDER_LENGTH) {
                break;
            }
            $short .= $character;
        }
        $short = trim($short, ' ');
        $short = rtrim($short, '. ');
        if ($short === '') {
            return 'Photos';
        }

        return preg_match('/^(?:CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|(?:COM|LPT)[0-9\x{B9}\x{B2}\x{B3}])\s*(?:\.|$)/iu', $short) === 1 ? '_' . $short : $short;
    }

    /**
     * @param Job $job
     * @return array{Job, string|null, string|null} The job, why it has to stop, and what it waits for
     */
    private function work(array $job): array
    {
        $end = microtime(true) + $this->seconds;
        $nextCheck = microtime(true) + self::VISIT_CHECK_SECONDS;
        foreach ($job['isClean'] ? [] : $this->getFolders($job) as $folder) {
            $reason = $this->prepareFolder($job, $folder);
            if ($reason !== null) {
                return [$job, $reason, null];
            }
            $this->cleanFolder(self::join($job['path'], $folder));
        }
        $job['isClean'] = true;
        $isFirst = true;

        while ($job['next'] < count($job['files'])) {
            $reason = $this->checkVolume($job) ?? $this->prepareFolder($job, $job['folder'] . '/' . $job['files'][$job['next']][0]);
            $isFinished = false;
            while ($reason === null && !$isFinished) {
                if (!$isFirst && microtime(true) >= $end) {
                    return [$job, null, null];
                }
                if (microtime(true) >= $nextCheck) {
                    $activity = ($this->findActivity)();
                    if ($activity !== null) {
                        return [$job, null, $activity];
                    }
                    $nextCheck = microtime(true) + self::VISIT_CHECK_SECONDS;
                }
                $isFirst = false;
                [$job, $reason, $isFinished] = $this->copyPart($job, min($end, $nextCheck));
            }
            if ($reason !== null) {
                return [$job, $reason, null];
            }
        }

        return [$job, null, null];
    }

    /**
     * Goes on with the current file until the time is over or its next phase begins.
     *
     * @param Job $job
     * @return array{Job, string|null, bool} The job, why it has to stop, and whether this file is finished
     */
    private function copyPart(array $job, float $end): array
    {
        [$folder, $name] = $job['files'][$job['next']];
        $job['current'] ??= ['phase' => 'find', 'offset' => 0, 'number' => 1, 'tries' => 0];
        $phase = $job['current']['phase'];
        $number = $job['current']['number'];
        $tries = $job['current']['tries'];
        $found = $this->findSource($name);
        if ($found === null) {
            // It was deleted on the booth in the meantime.
            $this->removeTemporary($job);
            $job['missing'][] = $name;

            return [self::finishFile($job, 0), null, true];
        }
        [$source, $size] = $found;
        $directory = $job['folder'] . '/' . $folder . '/';
        $target = self::join($job['path'], $directory . self::getNumberedName($name, $number));
        $temporary = self::join($job['path'], $directory . self::getTemporaryName($job));

        if ($phase === 'find') {
            $status = self::getFileStatus($target);
            if ($status === null) {
                $job['current']['phase'] = 'write';
            } elseif (($status['mode'] & 0170000) === 0100000 && $status['size'] === $size) {
                $job['current']['phase'] = 'compare';
            } else {
                $job['current']['number']++;
            }
            $job['current']['offset'] = 0;

            return [$job, $number > self::MAX_NUMBER ? self::WRITE_FAILED : null, false];
        }

        if ($phase === 'write') {
            $reason = $this->write($job['path'], $job['current'], $source, $temporary, $size, $end);

            return [$job, $reason === null ? null : $this->explain($job, $reason, $size - $job['current']['offset']), false];
        }

        $isSame = $this->compare($job['current'], $source, $phase === 'compare' ? $target : $temporary, $size, $end);
        if ($isSame === null) {
            return [$job, null, false];
        }
        if ($phase === 'compare') {
            if ($isSame) {
                $job['skipped']++;

                return [self::finishFile($job, $size), null, true];
            }
            // Also if it cannot be read. The stick may have been pulled out, or the file is damaged.
            $job['current'] = ['phase' => 'find', 'offset' => 0, 'number' => $number + 1, 'tries' => $tries];

            return [$job, $this->checkVolume($job), false];
        }

        $problem = $isSame ? null : self::VERIFY_FAILED;
        // Windows would replace a file that has the name by now.
        if ($isSame && self::getFileStatus($target) === null && $this->checkVolume($job) === null) {
            // The date of the photo is only nice to have. FAT32 keeps it with 2 seconds, and some drives not at all.
            @touch($temporary, (int) @filemtime($source));
            if ($this->rename($temporary, $target)) {
                $job['copied']++;

                return [self::finishFile($job, $size), null, true];
            }
            $problem = self::WRITE_FAILED;
        }
        $job['current'] = ['phase' => 'find', 'offset' => 0, 'number' => 1, 'tries' => $tries + ($problem === null ? 0 : 1)];
        $this->removeTemporary($job);

        return [$job, $this->checkVolume($job) ?? ($job['current']['tries'] >= self::MAX_TRIES ? $problem : null), false];
    }

    /**
     * @param Current $current
     * @return string|null Why it failed
     */
    private function write(string $root, array &$current, string $source, string $temporary, int $size, float $end): ?string
    {
        $free = ($this->findFreeSpace)($root);
        if ($free !== null && $free < $size - $current['offset']) {
            return UsbCopyException::FULL;
        }
        if ($current['offset'] > 0 && (self::getFileStatus($temporary)['size'] ?? 0) < $current['offset']) {
            // The computer was switched off before the stick had everything.
            $current['offset'] = 0;
        }
        if ($current['offset'] === 0) {
            // Left over if a request ended in the middle of a file
            self::removeFile($temporary);
        }
        $input = @fopen($source, 'rb');
        if ($input === false) {
            return $this->countTry($current);
        }
        $output = $this->open($temporary, $current['offset'] === 0 ? 'xb' : 'r+b');
        if ($output === false) {
            fclose($input);

            return UsbCopyException::READ_ONLY;
        }
        $stop = $current['offset'] + self::BYTES_AT_ONCE;
        try {
            if (fseek($input, $current['offset']) !== 0 || fseek($output, $current['offset']) !== 0) {
                return self::WRITE_FAILED;
            }
            do {
                $data = stream_get_contents($input, self::CHUNK);
                if ($data === false) {
                    return $this->countTry($current);
                }
                if ($data === '') {
                    $current['phase'] = 'verify';
                    break;
                }
                if (!$this->put($output, $data)) {
                    return self::WRITE_FAILED;
                }
                $current['offset'] += strlen($data);
            } while ($current['offset'] < $stop && microtime(true) < $end);
            if (!fflush($output) || !@fsync($output)) {
                return self::WRITE_FAILED;
            }
        } finally {
            fclose($input);
            @fclose($output);
        }
        if ($current['phase'] === 'verify') {
            $current['offset'] = 0;
        }

        return null;
    }

    /**
     * The photo cannot be read at the moment, for example because a virus scanner has it.
     *
     * @param Current $current
     */
    private function countTry(array &$current): ?string
    {
        $current = ['phase' => 'find', 'offset' => 0, 'number' => 1, 'tries' => $current['tries'] + 1];
        usleep(50000);

        return $current['tries'] >= self::MAX_TRIES ? self::VERIFY_FAILED : null;
    }

    /**
     * @param Current $current
     * @return bool|null Null if there is more to compare
     */
    private function compare(array &$current, string $source, string $copy, int $size, float $end): ?bool
    {
        if ((self::getFileStatus($copy)['size'] ?? -1) !== $size) {
            return false;
        }
        $first = @fopen($source, 'rb');
        $second = @fopen($copy, 'rb');
        try {
            if ($first === false || $second === false || fseek($first, $current['offset']) !== 0 || fseek($second, $current['offset']) !== 0) {
                return false;
            }
            do {
                $expected = @stream_get_contents($first, self::CHUNK);
                if ($expected === false || $expected !== @stream_get_contents($second, self::CHUNK)) {
                    return false;
                }
                $current['offset'] += strlen($expected);
                if ($expected === '' || $current['offset'] >= $size) {
                    return $current['offset'] === $size;
                }
            } while (microtime(true) < $end);
        } finally {
            foreach ([$first, $second] as $handle) {
                if ($handle !== false) {
                    fclose($handle);
                }
            }
        }

        return null;
    }

    /**
     * @param Job $job
     * @return Job
     */
    private static function finishFile(array $job, int $size): array
    {
        $job['bytesDone'] = min($job['bytes'], $job['bytesDone'] + $size);
        $job['next']++;
        $job['current'] = null;

        return $job;
    }

    /**
     * @param Job $job
     * @return Job
     */
    private function finish(array $job): array
    {
        $job['state'] = self::DONE;
        $job['endedAt'] = time();
        // Only what is really on the stick. Photos that were taken later do not count.
        $names = ['strips' => [], 'photos' => []];
        $missing = array_flip($job['missing']);
        foreach ($job['files'] as [$folder, $name]) {
            if (!isset($missing[$name])) {
                $names[$folder === self::STRIPS ? 'strips' : 'photos'][] = $name;
            }
        }
        try {
            ($this->rememberCopy)($job['event'], $names);
            $job['remembered'] = true;
        } catch (\Throwable $e) {
            $this->logger->error('The event could not remember its copy.', ['error' => $e::class]);
        }
        $this->logger->info('The copy to a USB drive is finished.', ['copied' => $job['copied'], 'skipped' => $job['skipped'], 'missing' => count($job['missing'])]);
        ActivityLogService::add(ActivityLogService::USB_COPIED, ['event' => $job['event'], 'count' => count($names['strips']) + count($names['photos'])]);

        return $job;
    }

    /**
     * Files that are there with the right size need no space. If their content is another one, the check in write()
     * notices a full stick.
     *
     * @param Job $job
     * @param list<int> $sizes
     */
    private function checkSpace(array $job, array $sizes): void
    {
        $needed = 0;
        foreach ($job['files'] as $index => [$folder, $name]) {
            $status = self::getFileStatus(self::join($job['path'], $job['folder'] . '/' . $folder . '/' . $name));
            if (($status['size'] ?? -1) !== $sizes[$index]) {
                $needed += (int) ceil($sizes[$index] / self::BLOCK) * self::BLOCK;
            }
        }
        $free = ($this->findFreeSpace)($job['path']);
        if ($free !== null && $needed > $free) {
            throw new UsbCopyException(UsbCopyException::FULL, $needed, $free);
        }
    }

    /**
     * Windows gives the same error for many problems, so the drive is looked at again.
     *
     * @param Job $job
     */
    private function explain(array $job, string $reason, int $needed): string
    {
        $free = ($this->findFreeSpace)($job['path']);

        return $this->checkVolume($job) ?? ($free !== null && $free < max($needed, self::BLOCK) ? UsbCopyException::FULL : $reason);
    }

    /**
     * @param Job $job
     */
    private function checkVolume(array $job): ?string
    {
        $volume = ($this->findVolume)($job['path']);

        return $volume === $job['volume'] ? null : ($volume === null ? self::GONE : self::CHANGED);
    }

    /**
     * @param Job $job
     * @return list<string>
     */
    private function getFolders(array $job): array
    {
        return array_values(array_unique(array_map(static fn (array $file): string => $job['folder'] . '/' . $file[0], $job['files'])));
    }

    /**
     * Makes the folder and the one around it. A link or a junction could lead to another drive, so it is refused.
     *
     * @param Job $job
     * @return string|null Why it failed
     */
    private function prepareFolder(array $job, string $folder): ?string
    {
        foreach ([dirname($folder), $folder] as $part) {
            $path = self::join($job['path'], $part);
            if (self::getFileStatus($path) === null && !$this->makeFolder($path) && self::getFileStatus($path) === null) {
                return $this->explain($job, UsbCopyException::READ_ONLY, 0);
            }
            if (!$this->isRealFolder($job['path'], $part)) {
                return $this->checkVolume($job) ?? self::FOLDER;
            }
        }

        return null;
    }

    private function isRealFolder(string $root, string $folder): bool
    {
        $path = self::join($root, $folder);
        $status = self::getFileStatus($path);
        if ($status === null || ($status['mode'] & 0170000) !== 0040000 || is_link($path)) {
            return false;
        }
        $realRoot = realpath($root);
        $realPath = realpath($path);
        if ($realRoot === false || $realPath === false) {
            return false;
        }
        $expected = self::join(str_replace('\\', '/', $realRoot), $folder);

        return mb_strtolower(str_replace('\\', '/', $realPath)) === mb_strtolower($expected)
            && ($this->findVolume)($path) === ($this->findVolume)($root);
    }

    /**
     * Removes temporary files that an earlier copy left, for example because the stick was pulled out.
     */
    private function cleanFolder(string $folder): void
    {
        foreach (@scandir($folder) ?: [] as $name) {
            if (preg_match(self::TEMPORARY, $name) === 1) {
                self::removeFile($folder . '/' . $name);
            }
        }
    }

    /**
     * @param Job $job
     */
    private function removeTemporary(array $job): void
    {
        $file = $job['files'][$job['next']] ?? null;
        if ($file !== null && $this->checkVolume($job) === null && $this->isRealFolder($job['path'], $job['folder'])
            && $this->isRealFolder($job['path'], $job['folder'] . '/' . $file[0])) {
            self::removeFile(self::join($job['path'], $job['folder'] . '/' . $file[0] . '/' . self::getTemporaryName($job)));
        }
    }

    /** The path of a drive ends with a backslash. */
    private static function join(string $root, string $path): string
    {
        return rtrim($root, '/\\') . '/' . $path;
    }

    private static function removeFile(string $path): void
    {
        $status = self::getFileStatus($path);
        if ($status !== null && ($status['mode'] & 0170000) === 0100000) {
            @unlink($path);
        }
    }

    /**
     * @param Job $job
     */
    private static function getTemporaryName(array $job): string
    {
        return sprintf('booth-copy-%s%08x.tmp', $job['id'], $job['next']);
    }

    private static function getNumberedName(string $name, int $number): string
    {
        if ($number === 1) {
            return $name;
        }
        $dot = strrpos($name, '.');

        return $dot === false ? $name . ' (' . $number . ')' : substr($name, 0, $dot) . ' (' . $number . ')' . substr($name, $dot);
    }

    /**
     * Single photos of a strip can be in the folder for captures only. Null if the name is no photo in these folders.
     *
     * @return array{string, int}|null Path and size
     */
    private function findSource(string $name): ?array
    {
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D', $name) !== 1 || str_ends_with($name, '.')) {
            return null;
        }
        foreach ([FolderEnum::IMAGES, FolderEnum::TEMP] as $folder) {
            $path = $folder->absolute() . DIRECTORY_SEPARATOR . $name;
            $status = self::getFileStatus($path);
            if ($status !== null && ($status['mode'] & 0170000) === 0100000) {
                return [$path, $status['size']];
            }
        }

        return null;
    }

    /**
     * Of the file itself, also if it is a link.
     *
     * @return array{mode: int, size: int}|null
     * @phpstan-impure
     */
    private static function getFileStatus(string $path): ?array
    {
        clearstatcache(true, $path);
        $status = @lstat($path);

        return $status === false ? null : ['mode' => $status['mode'], 'size' => $status['size']];
    }

    /**
     * On Windows, PHP gives the serial number of the volume as the number of the device.
     */
    private static function getVolume(string $path): ?string
    {
        clearstatcache(true, $path);
        $status = @stat($path);

        return $status === false ? null : (string) $status['dev'];
    }

    /**
     * Every photo and every print leaves a trace, like in PhotoCleanupService.
     */
    private static function getActivity(): ?string
    {
        // The lock ends right here, so a print never waits for the copy.
        if (FileLock::tryAcquire(PrintManagerService::LOCK) === null) {
            return 'print';
        }
        foreach ([FolderEnum::VAR->absolute() . '/captures', PrintManagerService::getInstance()->printDb] as $path) {
            clearstatcache(true, $path);
            $time = @filemtime($path);
            if ($time !== false && abs(time() - $time) < self::VISIT_SECONDS) {
                return 'visit';
            }
        }

        return null;
    }

    private static function toText(mixed $value): string
    {
        return is_string($value) ? mb_scrub($value, 'UTF-8') : '';
    }

    /**
     * @param Job|null $job
     * @return array<string, mixed>
     */
    private function describe(?array $job, ?string $waiting): array
    {
        if ($job === null) {
            return ['state' => self::NONE];
        }

        return [
            'state' => $waiting === null ? $job['state'] : 'waiting',
            'waiting' => $waiting,
            'reason' => $job['reason'],
            'event' => $job['event'],
            'name' => $job['name'],
            'drive' => $job['drive'],
            'label' => $job['label'],
            'folder' => $job['folder'],
            'strips' => $job['strips'],
            'photos' => $job['photos'],
            'files' => count($job['files']),
            'copied' => $job['copied'],
            'skipped' => $job['skipped'],
            'missing' => count($job['missing']),
            'bytes' => $job['bytes'],
            'bytesDone' => $job['bytesDone'],
            'startedAt' => $job['startedAt'],
            'endedAt' => $job['endedAt'],
            'remembered' => $job['remembered'],
        ];
    }

    /**
     * @return Job|null
     */
    private function readJob(): ?array
    {
        try {
            $job = PrivateJsonFile::read($this->file);
        } catch (\RuntimeException) {
            // Nothing is lost. The next copy skips what is on the stick.
            $this->logger->error('The state of the copy to a USB drive cannot be read.');
            $job = [];
        }

        /** @phpstan-ignore return.type */
        return isset($job['id'], $job['files'], $job['path'], $job['folder'], $job['state']) ? $job : null;
    }

    /**
     * @param Job $job
     */
    private function writeJob(array $job): void
    {
        PrivateJsonFile::write($this->file, $job);
    }

    /** The next four are the only ones that write to the stick. Tests replace them to fail. */
    protected function makeFolder(string $path): bool
    {
        return @mkdir($path, 0775);
    }

    /**
     * @return resource|false
     */
    protected function open(string $path, string $mode)
    {
        return @fopen($path, $mode);
    }

    /**
     * @param resource $handle
     */
    protected function put($handle, string $data): bool
    {
        return @fwrite($handle, $data) === strlen($data);
    }

    protected function rename(string $from, string $to): bool
    {
        return @rename($from, $to);
    }
}
