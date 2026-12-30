<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Configuration\Section\CleanupConfiguration;
use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\PhotoCleanupException;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\CleanupClock;
use Photobooth\Utility\EventList;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\GuestPhotos;
use Photobooth\Utility\PrivateJsonFile;
use Photobooth\Utility\VisitCheck;

/**
 * Deletes the photos of guests after a number of days. See the contract in docs/workflow.md. Photos of events stay.
 *
 * The waiting start page calls run() with the outbox (api/outbox.php), because the booth has no scheduler.
 *
 * - Nothing is deleted without the answer of the owner. It is kept with its number of days in var/cleanup. That
 *   folder is not part of a backup. If the number in the settings is another one, for example after an import or a
 *   change of the file, the cleanup waits until the owner answers again on the page.
 * - Two ages have to be reached: the one by the clock of the computer and the one by CleanupClock.
 * - Some dates cannot be right: in the future, much older than a photo before it in the gallery, or old enough
 *   to be deleted long ago, for example after photos were copied back from a backup. These photos count from
 *   the day when the booth found them ("unsure").
 * - Listing all photos happens at most once an hour, in a request that no guest waits for. The photos that are due
 *   go into a list in var/cleanup, and each run deletes a few of them. After a restart, the list goes on. Each
 *   photo is checked again right before it is deleted.
 * - Locks are only tried. A photo that is printed, filtered, or taken wins and is tried again later. The same goes
 *   for a photo with a file that is newer than a day, a waiting upload, and a file that Windows holds open.
 *
 * @phpstan-type State array{
 *     days: int|null,
 *     clock: array<mixed>|null,
 *     unsure: array<string, int>,
 *     later: array<string, int>,
 *     queue: array<string, list<string>>,
 *     left: int,
 *     unlogged: int,
 *     scanned: int|null,
 *     clean: int|null,
 *     last: array{at: int, photos: int}|null,
 *     problem: array{reason: string, file: string, at: int}|null
 * }
 * @phpstan-type Scan array{
 *     total: int,
 *     oldest: int|null,
 *     due: array<string, array{date: int, files: list<string>}>,
 *     waiting: int,
 *     isBlocked: bool,
 *     unsure: array<string, int>
 * }
 */
class PhotoCleanupService
{
    private const LOCK = 'cleanup';
    /** Photos of one run, and seconds after which it stops earlier */
    private const PHOTOS_AT_ONCE = 10;
    private const SECONDS_AT_ONCE = 1.0;
    private const MAX_QUEUE = 500;
    /** Between two looks at all photos, and before a photo is tried again */
    private const SCAN_SECONDS = 3600;
    /** Photos with a newer file are in use, for example by an unfinished strip or a new print. */
    private const IN_USE_SECONDS = 86400;
    /** The time is only saved so often, to spare the disk. */
    private const SAVE_SECONDS = 240;
    /** With so many waiting deletions on the FTP server, no new ones are added. */
    private const MAX_FTP_JOBS = 50;
    private const NEW_STATE = [
        'days' => null, 'clock' => null, 'unsure' => [], 'later' => [], 'queue' => [], 'left' => 0, 'unlogged' => 0,
        'scanned' => null, 'clean' => null, 'last' => null, 'problem' => null,
    ];

    private readonly string $file;
    private readonly NamedLogger $logger;
    private readonly \Closure $clock;
    private readonly \Closure $uptime;
    /** @var array{enabled: bool, days: int} */
    private array $settings;

    /**
     * @param (\Closure(): int)|null $clock Only for tests, like $uptime
     * @param (\Closure(): int)|null $uptime Seconds since the computer was started
     */
    public function __construct(?\Closure $clock = null, ?\Closure $uptime = null)
    {
        $this->file = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'cleanup' . DIRECTORY_SEPARATOR . 'state.php';
        $this->logger = LoggerService::getInstance()->getLogger('main');
        $this->clock = $clock ?? time(...);
        $this->uptime = $uptime ?? static fn (): int => intdiv((int) hrtime(true), 1_000_000_000);
        $this->settings = ConfigurationService::getInstance()->getConfiguration()['cleanup'];
    }

    /**
     * Everything that the page shows.
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        $this->readSettings();
        $state = $this->readState();
        $isConfirmed = $this->isConfirmed($state);
        $clock = $this->tick($state);
        $scan = $this->scan(['clock' => $clock->toArray()] + $state, $this->settings['days']);
        $shift = $state['clock'] === null ? 0 : $clock->getShift();

        return [
            'enabled' => $this->settings['enabled'],
            'days' => $this->settings['days'],
            'confirmed' => $isConfirmed,
            'now' => $this->now(),
            'photos' => $scan['total'],
            'oldest' => $scan['oldest'],
            'due' => $isConfirmed ? count($scan['due']) : null,
            'waiting' => $isConfirmed ? $scan['waiting'] : 0,
            'unsure' => $isConfirmed ? count($scan['unsure']) : 0,
            // Days that older photos stay longer, because the clock was changed or the booth was off for long
            'longer' => $isConfirmed && $shift !== 0 ? max(1, (int) ceil(abs($shift) / 86400)) : null,
            'last' => $state['last'],
            'problem' => $state['problem'],
        ];
    }

    /**
     * After how many days photos of the shop are deleted now, or null while nothing is deleted: the cleanup is off, or
     * the owner did not agree yet. Fast, because it does not look at the photos.
     */
    public function getActiveDays(): ?int
    {
        return $this->settings['enabled'] && $this->isConfirmed($this->readState()) ? $this->settings['days'] : null;
    }

    /**
     * What turnOn() with this number of days would delete now.
     *
     * @return array{days: int, now: int, count: int, from: int|null, to: int|null, unsure: int, waiting: int, ftp: bool}
     */
    public function preview(int $days): array
    {
        self::checkDays($days);
        $this->readSettings();
        $scan = $this->scan($this->confirm($this->readState(), $days), $days);
        $dates = array_column($scan['due'], 'date');

        return [
            'days' => $days,
            'now' => $this->now(),
            'count' => count($dates),
            'from' => $dates === [] ? null : min($dates),
            'to' => $dates === [] ? null : max($dates),
            'unsure' => count($scan['unsure']),
            'waiting' => $scan['waiting'],
            'ftp' => self::deletesOnFtp(),
        ];
    }

    /**
     * @param int|null $asked The number of photos that the owner agreed to, or null if there was no question
     * @throws PhotoCleanupException
     */
    public function turnOn(int $days, ?int $asked): void
    {
        self::checkDays($days);
        $lock = FileLock::acquire(self::LOCK);
        $this->readSettings();
        $state = $this->readState();
        if ($asked === null) {
            if (!$this->isConfirmed($state) || $days < $state['days']) {
                throw new PhotoCleanupException(PhotoCleanupException::QUESTION);
            }
            // Fewer photos than the owner agreed to
            $state = ['days' => $days, 'queue' => [], 'left' => 0, 'scanned' => null, 'clean' => null] + $state;
        } else {
            $state = $this->confirm($state, $days);
            $scan = $this->scan($state, $days);
            if (count($scan['due']) > $asked) {
                throw new PhotoCleanupException(PhotoCleanupException::MORE);
            }
            $state['unsure'] = $scan['unsure'];
        }
        $wasOn = $this->settings;
        // The answer last: settings without an answer delete nothing.
        $this->saveSettings(['enabled' => true, 'days' => $days]);
        $this->writeState($state);
        $this->logger->info('Photo cleanup is on.', ['days' => $days]);
        if (!$wasOn['enabled'] || $wasOn['days'] !== $days) {
            ActivityLogService::add($wasOn['enabled'] ? ActivityLogService::CLEANUP_DAYS : ActivityLogService::CLEANUP_ON);
        }
        $lock->release();
    }

    public function turnOff(): void
    {
        $lock = FileLock::acquire(self::LOCK);
        $this->readSettings();
        // First, so nothing is deleted if the settings cannot be saved.
        $this->forgetAnswer($this->readState());
        $this->saveSettings(['enabled' => false, 'days' => $this->settings['days']]);
        $this->logger->info('Photo cleanup is off.');
        ActivityLogService::add(ActivityLogService::CLEANUP_OFF);
        $lock->release();
    }

    /**
     * Keeps the clock going and deletes a few photos. Never throws, because the uploads of guests do not depend on it.
     *
     * @param bool $isWaiting The start page waits for the next guest. Without it, nothing is deleted.
     * @return array{more: bool, deleted: list<string>} Whether photos are left for the next run, and what is gone from the gallery
     */
    public function run(bool $isWaiting): array
    {
        try {
            if (is_file($this->file) && ($lock = FileLock::tryAcquire(self::LOCK)) !== null) {
                $state = $this->readState();
                if (!$this->isConfirmed($state)) {
                    // The page may have saved them since this request started.
                    $this->readSettings();
                }
                if (!$this->settings['enabled']) {
                    // Also if the settings were changed without the page. Turning it on again needs a new answer.
                    $this->forgetAnswer($state);
                } elseif ($this->isConfirmed($state)) {
                    $result = $this->work($state, $isWaiting, ActivityLogService::BOOTH);

                    return ['more' => $result['left'] > 0, 'deleted' => $result['deleted']];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Photo cleanup failed.', ['error' => $e->getMessage()]);
        }

        return ['more' => false, 'deleted' => []];
    }

    /**
     * For "Delete now": the same as run(), without waiting for the start page and for the next look at all photos.
     *
     * @return array{state: string, deleted: int, left: int} "state" is "done", "more", or "busy" (a guest or another request)
     * @throws PhotoCleanupException
     */
    public function runNow(bool $isFirst): array
    {
        $lock = FileLock::acquire(self::LOCK);
        $this->readSettings();
        $state = $this->readState();
        if (!$this->isConfirmed($state)) {
            throw new PhotoCleanupException(PhotoCleanupException::QUESTION);
        }
        if ($this->isVisit()) {
            return ['state' => 'busy', 'deleted' => 0, 'left' => count($state['queue']) + $state['left']];
        }
        if ($isFirst) {
            $state = ['later' => [], 'queue' => [], 'scanned' => null] + $state;
        }
        $result = $this->work($state, true);
        $lock->release();

        return ['state' => $result['left'] > 0 ? 'more' : 'done', 'deleted' => $result['photos'], 'left' => $result['left']];
    }

    /**
     * The caller holds the lock.
     *
     * @param State $state
     * @param string|null $by As in ActivityLogService::add()
     * @return array{left: int, photos: int, deleted: list<string>}
     */
    private function work(array $state, bool $isWaiting, ?string $by = null): array
    {
        $saved = $state;
        $savedAt = $state['clock']['now'] ?? 0;
        $clock = $this->tick($state);
        $state['clock'] = $clock->toArray();
        $now = $this->now();
        $result = ['left' => 0, 'photos' => 0, 'deleted' => []];

        if ($isWaiting && !$this->isVisit()) {
            $isScanDue = $state['scanned'] === null || abs($now - $state['scanned']) >= self::SCAN_SECONDS;
            if ($state['queue'] === [] && ($isScanDue || $state['left'] > 0)) {
                $state = $this->fillQueue($state, $clock);
                // Before the first photo is deleted, so the rest of its work is not forgotten in a power cut.
                $this->writeState($state);
                $saved = $state;
            }
            if ($state['queue'] !== []) {
                [$state, $result['photos'], $result['deleted']] = $this->deleteSome($state, $clock);
            }
            $result['left'] = count($state['queue']) + $state['left'];
            if ($result['left'] === 0) {
                $state = self::logDeleted($state, $by);
            }
        }

        if (abs($now - $savedAt) >= self::SAVE_SECONDS || array_diff_key($state, ['clock' => 1]) !== array_diff_key($saved, ['clock' => 1])) {
            $this->writeState($state);
        }

        return $result;
    }

    /**
     * @param State $state
     * @return State
     */
    private function fillQueue(array $state, CleanupClock $clock): array
    {
        $now = $this->now();
        $scan = $this->scan($state, $this->settings['days']);
        $state['unsure'] = $scan['unsure'];
        $state['later'] = array_filter($state['later'], static fn (int $time): bool => abs($now - $time) < self::SCAN_SECONDS);
        $due = array_diff_key($scan['due'], $state['later']);
        $queue = array_slice($due, 0, self::MAX_QUEUE, true);
        $state['queue'] = array_map(static fn (array $photo): array => $photo['files'], $queue);
        $state['left'] = count($due) - count($queue);
        $state['scanned'] = $now;
        if ($scan['due'] === [] && $scan['waiting'] === 0 && !$scan['isBlocked']) {
            // From now on, an old photo that shows up was not there before.
            $state['clean'] = $clock->getTime();
            $state['problem'] = null;
        }
        $links = $this->createPhotos()->getLinkedFolders();
        if ($links !== []) {
            $state['problem'] = ['reason' => 'link', 'file' => $links[0], 'at' => $now];
        }

        return $state;
    }

    /**
     * @param State $state
     * @return array{State, int, list<string>} The number of deleted photos, and the names that are gone from the gallery
     */
    private function deleteSome(array $state, CleanupClock $clock): array
    {
        $end = microtime(true) + self::SECONDS_AT_ONCE;
        $now = $this->now();
        $outbox = OutboxService::getInstance();
        $isOnFtp = self::deletesOnFtp();
        if ($isOnFtp && $outbox->countPending() > self::MAX_FTP_JOBS) {
            return [$state, 0, []];
        }
        $photos = $this->createPhotos();
        $waiting = $this->getWaitingKeys($photos);
        $gone = [];
        $finished = [];
        $deleted = 0;
        foreach (array_slice($state['queue'], 0, self::PHOTOS_AT_ONCE, true) as $key => $files) {
            if (microtime(true) >= $end || $this->isVisit()) {
                break;
            }
            $outcome = $this->deletePhoto($key, $files, $photos, isset($waiting[$key]), $state, $clock);
            if ($outcome === 'printing') {
                break;
            }
            foreach ($outcome === 'later' ? [] : $files as $file) {
                if (GuestPhotos::isImage($file) && $photos->getModified($file) === null) {
                    $gone[] = $file;
                    if ($isOnFtp) {
                        $outbox->addDeletion(GuestPhotos::getName($file));
                    }
                }
            }
            if ($outcome === 'deleted' || $outcome === 'gone') {
                $deleted += $outcome === 'deleted' ? 1 : 0;
                unset($state['unsure'][$key]);
                $finished[$key] = true;
                continue;
            }
            if ($outcome !== 'later') {
                $state['problem'] = ['reason' => 'file', 'file' => $outcome, 'at' => $now];
                $this->logger->error('A photo could not be deleted. It is tried again later.', ['file' => $outcome]);
            }
            $state['later'][$key] = $now;
            unset($state['queue'][$key]);
        }

        if ($deleted > 0) {
            // All of one day together
            $before = $state['last'] !== null && date('Y-m-d', $state['last']['at']) === date('Y-m-d', $now) ? $state['last']['photos'] : 0;
            $state['last'] = ['at' => $now, 'photos' => $before + $deleted];
            $state['unlogged'] += $deleted;
            $this->logger->info('Photo cleanup deleted old photos.', ['photos' => $deleted]);
        }
        $names = array_map(GuestPhotos::getName(...), $gone);
        try {
            $this->removeFromGallery($gone, $names);
            // Only now. Until then, the list knows which names the gallery still has.
            $state['queue'] = array_diff_key($state['queue'], $finished);
        } catch (\Throwable $e) {
            $state['problem'] = ['reason' => 'gallery', 'file' => '', 'at' => $now];
            $this->logger->error('Deleted photos are still in the gallery list. It is tried again.', ['error' => $e->getMessage()]);
        }

        return [$state, $deleted, $names];
    }

    /**
     * Its locks end with this method.
     *
     * @param list<string> $files
     * @param State $state
     * @return string "deleted", "gone" (it was not there any more), "later", "printing", or the file that could not be deleted
     */
    private function deletePhoto(string $key, array $files, GuestPhotos $photos, bool $isWaiting, array $state, CleanupClock $clock): string
    {
        // A print reads the photo and its sheet.
        $printLock = FileLock::tryAcquire(PrintManagerService::LOCK);
        if ($printLock === null) {
            return 'printing';
        }
        $photoLock = FileLock::tryAcquireForPhoto($key . '.jpg');
        if ($photoLock === null) {
            return 'later';
        }
        $dates = array_filter(array_map($photos->getModified(...), $files), is_int(...));
        $date = $photos->getDate($files);
        if ($dates === [] || $date === null) {
            // Deleted right before a power cut. Only the gallery still needs its turn.
            return 'gone';
        }
        if ($isWaiting || abs($this->now() - max($dates)) < self::IN_USE_SECONDS || !$this->isDue($key, $date, $state, $clock)) {
            return 'later';
        }

        return $photos->delete($files) ?? 'deleted';
    }

    /**
     * @param list<string> $files
     * @param list<string> $names
     */
    private function removeFromGallery(array $files, array $names): void
    {
        if ($names === []) {
            return;
        }
        foreach (self::getLists() as $list) {
            $list->deleteContentsFromDB($names);
        }
        $thumbs = array_map(static fn (string $name): string => 'data/thumbs/' . $name, $names);
        ImageMetadataCacheService::getInstance()->removeAll(array_map(GuestPhotos::getPath(...), [...$files, ...$thumbs]));
    }

    /**
     * @param State $state With the clock of now
     * @return Scan
     */
    private function scan(array $state, int $days): array
    {
        $clock = CleanupClock::fromArray($state['clock'] ?? []) ?? throw new \LogicException('The clock is missing.');
        $photos = $this->createPhotos();
        $groups = array_diff_key($photos->findAll(), $this->getUsedBySettings($photos));
        $dates = array_filter(array_map($photos->getDate(...), $groups), is_int(...));
        $taken = array_map($clock->getTaken(...), $dates);
        $doubtful = self::findDoubtful($photos, $taken);

        $seconds = $days * 86400;
        $unsure = array_intersect_key($state['unsure'], $dates);
        foreach ($taken as $key => $time) {
            $isNewButOld = $time !== null && $state['clean'] !== null && $time + $seconds <= $state['clean'];
            if ($time === null || $isNewButOld || isset($doubtful[$key])) {
                $unsure[$key] ??= $clock->getTime();
            }
        }
        $state['unsure'] = $unsure;

        $waiting = $this->getWaitingKeys($photos);
        $scan = ['total' => count($dates), 'oldest' => $dates === [] ? null : min($dates), 'due' => [], 'waiting' => 0, 'isBlocked' => false, 'unsure' => $unsure];
        asort($dates);
        foreach ($dates as $key => $date) {
            if ($this->isDue($key, $date, $state, $clock, $days)) {
                if (isset($waiting[$key])) {
                    $scan['waiting']++;
                } else {
                    $scan['due'][$key] = ['date' => $date, 'files' => $groups[$key]];
                }
            } elseif (!isset($unsure[$key]) && $clock->getTime() - (int) $taken[$key] >= $seconds) {
                $scan['isBlocked'] = true;
            }
        }

        return $scan;
    }

    /**
     * @param State $state
     */
    private function isDue(string $key, int $date, array $state, CleanupClock $clock, ?int $days = null): bool
    {
        $seconds = ($days ?? $this->settings['days']) * 86400;
        $taken = $state['unsure'][$key] ?? $clock->getTaken($date);
        if ($taken === null || $clock->getTime() - $taken < $seconds) {
            return false;
        }
        $age = $this->now() - $date;

        // A date in the future was written by a wrong clock and says nothing.
        return isset($state['unsure'][$key]) || $age < 0 || $age >= $seconds;
    }

    /**
     * New photos are added at the end of the gallery list. So a photo cannot be much older than one before it. If its
     * date says so, the clock was behind.
     *
     * @param array<string, int|null> $taken
     * @return array<string, true>
     */
    private static function findDoubtful(GuestPhotos $photos, array $taken): array
    {
        $doubtful = [];
        foreach (self::getLists() as $list) {
            $latest = 0;
            foreach ($list->getContentFromDB() as $name) {
                $key = is_string($name) ? $photos->getKey($name) : null;
                // The list may name photos that are gone.
                $time = $key === null ? null : $taken[$key] ?? null;
                if ($key === null || $time === null) {
                    continue;
                }
                if ($time < $latest - CleanupClock::MAX_GAP) {
                    $doubtful[$key] = true;
                }
                $latest = max($latest, $time);
            }
        }

        return $doubtful;
    }

    /**
     * @return array<string, int>
     */
    private function getWaitingKeys(GuestPhotos $photos): array
    {
        return array_flip(array_filter(array_map(
            static fn (string $file): ?string => $photos->getKey(GuestPhotos::getName($file)),
            OutboxService::getInstance()->getWaitingFiles()
        ), is_string(...)));
    }

    /**
     * A photo that the owner chose in the settings, for example as a background
     *
     * @return array<string, true>
     */
    private function getUsedBySettings(GuestPhotos $photos): array
    {
        $used = [];
        $config = ConfigurationService::getInstance()->getShopConfiguration();
        array_walk_recursive($config, static function (mixed $value) use ($photos, &$used): void {
            $value = is_string($value) ? str_replace('\\', '/', $value) : '';
            $key = str_contains($value, 'data/') ? $photos->getKey(GuestPhotos::getName($value)) : null;
            if ($key !== null) {
                $used[$key] = true;
            }
        });

        return $used;
    }

    private function createPhotos(): GuestPhotos
    {
        return new GuestPhotos(array_values(array_diff(array_map(strval(...), array_keys(self::getLists())), ['db'])));
    }

    /**
     * The gallery list of the shop and those of other names that were used before. Photos start with the name of their
     * list. The lists of events are left out, so their photos are never found here.
     *
     * @return array<int|string, DatabaseManagerService>
     */
    private static function getLists(): array
    {
        $current = DatabaseManagerService::forShop();
        $getName = static fn (string $path): string => substr(GuestPhotos::getName($path), 0, -4);
        $lists = [$getName($current->databaseFile) => $current];
        foreach (glob(FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . '*.txt') ?: [] as $file) {
            if (EventList::getIdOfList($getName($file)) !== null) {
                continue;
            }
            $content = json_decode((string) @file_get_contents($file), true);
            if (is_array($content) && array_is_list($content) && !isset($lists[$getName($file)])) {
                $lists[$getName($file)] = new DatabaseManagerService($getName($file));
            }
        }

        return $lists;
    }

    private function isVisit(): bool
    {
        return VisitCheck::getSecondsLeft($this->now(), [PrintManagerService::getInstance()->printDb]) > 0;
    }

    private static function deletesOnFtp(): bool
    {
        $config = ConfigurationService::getInstance()->getConfiguration()['ftp'];

        return $config['enabled'] && $config['delete'];
    }

    /**
     * @param State $state
     */
    private function tick(array $state): CleanupClock
    {
        $clock = CleanupClock::fromArray($state['clock'] ?? []);
        if ($clock === null) {
            return CleanupClock::start($this->now(), $this->getUptime());
        }
        $clock->tick($this->now(), $this->getUptime());

        return $clock;
    }

    /**
     * The owner agrees to a number of days and to today's date.
     *
     * @param State $state
     * @return State
     */
    private function confirm(array $state, int $days): array
    {
        $clock = CleanupClock::fromArray($state['clock'] ?? []) ?? CleanupClock::start($this->now(), $this->getUptime());
        $moved = $clock->confirm($this->now(), $this->getUptime());

        return [
            'days' => $days,
            'clock' => $clock->toArray(),
            'unsure' => array_map(static fn (int $time): int => $time + $moved, $state['unsure']),
            'unlogged' => $state['unlogged'],
            'last' => $state['last'],
        ] + self::NEW_STATE;
    }

    /**
     * @param State $state
     */
    private function forgetAnswer(array $state): void
    {
        if ($state['days'] !== null) {
            $state = self::logDeleted($state, ActivityLogService::BOOTH);
            $this->writeState(['days' => null, 'queue' => [], 'left' => 0, 'problem' => null] + $state);
        }
    }

    /**
     * One entry in the activity log for all photos of a run, not one for each request.
     *
     * @param State $state
     * @return State
     */
    private static function logDeleted(array $state, ?string $by): array
    {
        if ($state['unlogged'] > 0) {
            ActivityLogService::add(ActivityLogService::CLEANUP_DELETED, ['count' => $state['unlogged']], $by);
            $state['unlogged'] = 0;
        }

        return $state;
    }

    /**
     * @param State $state
     * @phpstan-assert-if-true array{days: int} $state
     */
    private function isConfirmed(array $state): bool
    {
        return $this->settings['enabled'] && $state['days'] === $this->settings['days'] && CleanupClock::fromArray($state['clock'] ?? []) !== null;
    }

    private static function checkDays(int $days): void
    {
        if ($days < CleanupConfiguration::MIN_DAYS || $days > CleanupConfiguration::MAX_DAYS) {
            throw new PhotoCleanupException(PhotoCleanupException::DAYS);
        }
    }

    private function readSettings(): void
    {
        $this->settings = (new ConfigurationService())->getConfiguration()['cleanup'];
    }

    /**
     * @param array{enabled: bool, days: int} $settings
     */
    private function saveSettings(array $settings): void
    {
        $configuration = new ConfigurationService();
        $data = ['cleanup' => $settings] + $configuration->getProcessedConfiguration();
        if (!$configuration->update($data, $configuration->getConfigurationRevision())) {
            throw new PhotoCleanupException(PhotoCleanupException::CHANGED);
        }
        $this->settings = $settings;
    }

    /**
     * Without it, or if it is damaged, there is no answer of the owner, so nothing is deleted.
     *
     * @return State
     */
    private function readState(): array
    {
        try {
            $state = PrivateJsonFile::read($this->file);
        } catch (\RuntimeException $e) {
            $this->logger->error('The answer of the owner for the photo cleanup cannot be read.', ['error' => $e->getMessage()]);
            $state = [];
        }

        /** @phpstan-ignore return.type */
        return array_intersect_key($state, self::NEW_STATE) + self::NEW_STATE;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        PrivateJsonFile::write($this->file, $state);
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private function getUptime(): int
    {
        return ($this->uptime)();
    }
}
