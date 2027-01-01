<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\EventException;
use Photobooth\Utility\EventList;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\GuestPhotos;
use Photobooth\Utility\MotionUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrinterPaper;
use Photobooth\Utility\StartPageUtility;
use Photobooth\Utility\VisitCheck;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Events with their own designs, screen, limits, and photos. docs/workflow.md (Contract: event mode) has the rules.
 *
 * In private/events:
 * - running.json: {"id", "since"} of the running event. Without it, or if anything here is damaged, the shop setup counts.
 * - <id>/event.json: what staff chose. Only this file has the names of the hosts.
 * - <id>/state.json: when the event was started and ended. <id>/copied.json: the photos that are on a USB stick.
 *
 * ConfigurationService lays the values of the running event over the settings of the shop. So this class must not
 * ask for the settings or write to a log while it reads the running event.
 *
 * The names of the hosts are for staff only. Never write them to a log, a file name, a link, or a page of the guests.
 *
 * @phpstan-import-type EventCounts from EventCountService
 * @phpstan-type EventData array{version: int, name: string, kind: string, date: string, designs: non-empty-list<string>, screen: string, animations: array<string, string>, print_limit: int, guest_limit: int, start_page: array{strip: bool, photo: bool, gallery: bool, lock: bool}, download: bool, shop_texts: bool, paid: bool, host_line: string}
 * @phpstan-type Event array{id: string, token: string, version: int, name: string, kind: string, date: string, designs: non-empty-list<string>, screen: string, animations: array<string, string>, print_limit: int, guest_limit: int, start_page: array{strip: bool, photo: bool, gallery: bool, lock: bool}, download: bool, shop_texts: bool, paid: bool, host_line: string, started_at: int|null, ended_at: int|null, since: int|null}
 * @phpstan-type Problem array{reason: string, field: string, detail: string}
 * @phpstan-type Photos array{strips: list<string>, photos: list<string>}
 * @phpstan-type Copied array{at: int, strips: int, photos: int, missing_strips: int, missing_photos: int}
 * @phpstan-type EventSummary array{strips: int, sheets: int, retakes: int, designs: list<array{id: string, name: string, strips: int}>, incomplete: bool, photos: array{strips: int, photos: int}, copied: Copied|null, remind: bool}
 */
final class EventService
{
    public const DIRECTORY = 'private/events';
    public const KINDS = ['wedding', 'baptism', 'birthday', 'other'];
    /** The switches of the start page that an event can change */
    public const START_PAGE = ['strip', 'photo', 'gallery', 'lock'];
    public const MAX_NAME = 60;
    public const MAX_HOST_LINE = 120;
    public const MAX_LIMIT = 9999;
    public const REMIND_DAYS = 30;
    /** This section is only in settings with an event over them. ConfigurationService refuses to save it. */
    public const SECTION = 'running_event';

    private const VERSION = 1;
    private const MAX_DESIGNS = 50;
    private const MAX_BYTES = 65536;
    private const LOCK = 'events';
    private const RUNNING = 'running.json';
    private const EVENT = 'event.json';
    private const STATE = 'state.json';
    private const COPIED = 'copied.json';
    private const SINGLE_PHOTO = '/^(event-[0-9a-f]{8}_\w+)-\d{1,3}\.jpg$/D';

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock Only given by tests
     */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    public static function getInstance(): self
    {
        return $GLOBALS[self::class] ??= new self();
    }

    /**
     * All events, the latest date first. A damaged one only has "id", "token", "reason" ("damaged"), and "running".
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $running = $this->getRunning()['id'] ?? null;
        $photos = $this->findPhotos();
        $events = [];
        foreach (self::scan($this->getDirectory()) as $id) {
            if (!EventList::isId($id) || !is_dir($this->getDirectory($id))) {
                continue;
            }
            $entry = ['reason' => null, 'running' => $id === $running];
            try {
                $event = $this->read($id);
                $events[] = $event + $entry + ['summary' => $this->summarize($event, $photos[$id] ?? ['strips' => [], 'photos' => []], $id === $running)];
            } catch (EventException $e) {
                $events[] = ['id' => $id, 'token' => self::getToken($this->getFile($id)), 'reason' => $e->reason] + $entry;
            }
        }
        usort($events, static fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')) ?: strcmp((string) $a['id'], (string) $b['id']));

        return $events;
    }

    /**
     * @return Event|null Null if it is missing or damaged
     */
    public function get(string $id): ?array
    {
        try {
            return $this->read($id);
        } catch (EventException) {
            return null;
        }
    }

    /**
     * The running event with "since", the time of its start, or null for the shop, also if something is missing or damaged.
     * Never throws.
     *
     * @return Event|null
     */
    public function getRunning(): ?array
    {
        return $this->readRunning()[0];
    }

    /**
     * Why an event that was started does not run: "running_damaged", "event_missing", or "event_damaged".
     */
    public function getRunningProblem(): ?string
    {
        return $this->readRunning()[1];
    }

    /**
     * Values for a new event, as the shop is now.
     *
     * @return array<string, mixed>
     */
    public function getDefaults(): array
    {
        $config = ConfigurationService::getInstance()->getShopConfiguration();
        $screen = $config['ui']['season'] ?? SeasonLookService::OFF;

        return [
            'version' => self::VERSION,
            'name' => '',
            'kind' => self::KINDS[0],
            'date' => $this->getToday(),
            'designs' => [],
            'screen' => $screen === SeasonLookService::AUTO ? SeasonLookService::getInstance()->getLook(array_replace_recursive($config, ['ui' => ['season_random' => false]])) ?? SeasonLookService::OFF : $screen,
            'animations' => [],
            'print_limit' => 0,
            'guest_limit' => min(self::MAX_LIMIT, max(0, (int) $config['print']['session_limit'])),
            'start_page' => array_combine(self::START_PAGE, array_map(static fn (string $switch): bool => StartPageUtility::isOn($config, $switch), self::START_PAGE)),
            'download' => DownloadService::getInstance()->isReady(),
            'shop_texts' => false,
            'paid' => false,
            'host_line' => '',
        ];
    }

    /**
     * Fields that are missing get a value of getDefaults(), except name, kind, date, and designs.
     *
     * @param array<string, mixed> $data
     * @param string|null $id Null for a new event
     * @param string|null $token "token" of the event as it was opened. Not used for a new event.
     * @return Event
     * @throws EventException
     */
    public function save(array $data, ?string $id, ?string $token): array
    {
        $data += array_diff_key($this->getDefaults(), array_flip(['name', 'kind', 'date', 'designs']));
        $data = self::normalize($data);

        return $this->locked(function () use ($data, $id, $token): array {
            $old = null;
            if ($id !== null) {
                $this->checkId($id);
                if (!hash_equals(self::getToken($this->getFile($id)), (string) $token)) {
                    throw new EventException(EventException::STALE);
                }
                // A damaged event can be repaired like this, too.
                $old = $this->get($id);
            }
            $designs = StripDesignService::getInstance();
            foreach (array_diff($data['designs'], $old['designs'] ?? []) as $design) {
                if ($designs->inspectOne($design) === null) {
                    throw new EventException(EventException::UNKNOWN, 'designs', ['id' => $design]);
                }
            }
            if (count($this->getPapers($data['designs'])) > 1) {
                throw new EventException(EventException::MIXED_PAPER, 'designs');
            }
            if ($data['screen'] !== ($old['screen'] ?? null) && !self::hasScreen($data['screen'])) {
                throw new EventException(EventException::UNKNOWN, 'screen', ['id' => $data['screen']]);
            }
            if ($data['download'] && !DownloadService::getInstance()->isTested()) {
                throw new EventException(EventException::DOWNLOAD, 'download');
            }
            $action = $id === null ? ActivityLogService::EVENT_CREATED : ActivityLogService::EVENT_CHANGED;
            $id ??= $this->createId();
            $this->write($id . '/' . self::EVENT, $data);
            self::log('An event was saved.', $id);
            ActivityLogService::add($action, ['event' => $id]);

            return $this->read($id);
        });
    }

    /**
     * A new event with the same choices, but without photos, counts, and dates of its start.
     *
     * @return Event
     * @throws EventException
     */
    public function copy(string $id): array
    {
        return $this->locked(function () use ($id): array {
            $event = $this->read($id);
            $data = self::normalize($event);
            $ending = ' (2)';
            $data['name'] = mb_substr($data['name'], 0, self::MAX_NAME - strlen($ending)) . $ending;
            $new = $this->createId();
            $this->write($new . '/' . self::EVENT, $data);
            self::log('An event was copied.', $new);
            ActivityLogService::add(ActivityLogService::EVENT_CREATED, ['event' => $new]);

            return $this->read($new);
        });
    }

    /**
     * Also deletes the counts. Only without photos, and not while it runs.
     *
     * @throws EventException
     */
    public function delete(string $id): void
    {
        $this->locked(function () use ($id): void {
            $this->checkId($id);
            if ($this->isMarkedAsRunning($id)) {
                throw new EventException(EventException::RUNNING);
            }
            $photos = $this->createPhotos($id);
            $groups = self::findGroups($photos, $id);
            $kept = array_filter($groups, static fn (array $files): bool => array_filter($files, GuestPhotos::isImage(...)) !== []);
            // Also files whose names the booth would not make
            $count = max(count($kept), array_sum(array_map(count(...), $this->getPhotos($id))));
            if ($count > 0) {
                throw new EventException(EventException::PHOTOS, '', ['count' => $count]);
            }
            // Photos of strips that were never finished
            foreach ($groups as $key => $files) {
                $lock = FileLock::tryAcquireForPhoto($key . '.jpg');
                if ($lock === null || $photos->delete($files) !== null) {
                    throw new EventException(EventException::PHOTOS, '', ['count' => 1]);
                }
                $lock->release();
            }
            try {
                (new EventCountService())->delete($id);
                PrintManagerService::forEvent($id)->removeEvent();
                $list = DatabaseManagerService::forEvent($id);
                $list->clearDB();
                (new Filesystem())->remove($this->getDirectory($id));
            } catch (\Exception $e) {
                throw new EventException(EventException::STORAGE, '', [], $e);
            }
            self::log('An event was deleted.', $id);
            ActivityLogService::add(ActivityLogService::EVENT_DELETED, ['event' => $id]);
        });
    }

    /**
     * What staff should know before they start the event: "design_missing", "design_broken", "screen_missing", "date"
     * (it is not today), "download_not_ready", or a wrong paper: "paper_full" and "paper_strips" say what the printer
     * needs, and "paper_unknown" that it needs the full sheet, but the booth does not know what it has. "detail" is an ID
     * or the date.
     *
     * @return list<Problem>
     * @throws EventException
     */
    public function getProblems(string $id): array
    {
        $event = $this->read($id);
        $problems = [];
        $add = static function (string $reason, string $field, string $detail) use (&$problems): void {
            $problems[] = ['reason' => $reason, 'field' => $field, 'detail' => $detail];
        };
        foreach ($event['designs'] as $design) {
            $inspection = StripDesignService::getInstance()->inspectOne($design);
            if ($inspection === null || $inspection['design'] === null) {
                $add($inspection === null ? 'design_missing' : 'design_broken', 'designs', $design);
            }
        }
        if (!self::hasScreen($event['screen'])) {
            $add('screen_missing', 'screen', $event['screen']);
        }
        if ($event['date'] !== $this->getToday()) {
            $add('date', 'date', $event['date']);
        }
        if ($event['download'] && !DownloadService::getInstance()->isTested()) {
            $add(EventException::DOWNLOAD, 'download', '');
        }
        $needed = $this->getPapers($event['designs'])[0] ?? PrinterPaper::STRIPS;
        $paper = PrinterPaper::get();
        if ($needed === PrinterPaper::FULL && $paper === null) {
            $add('paper_unknown', 'paper', '');
        } elseif ($paper !== null && $paper !== $needed) {
            $add('paper_' . $needed, 'paper', '');
        }

        return $problems;
    }

    /**
     * The paper that these designs need. Designs that cannot be used do not count.
     *
     * @param list<string> $designs
     * @return list<string> Constants of PrinterPaper, more than one if they do not fit together
     */
    private function getPapers(array $designs): array
    {
        $papers = [];
        foreach ($designs as $id) {
            $design = StripDesignService::getInstance()->inspectOne($id)['design'] ?? null;
            if ($design !== null) {
                $papers[] = $design['sheetMode'] === StripDesignService::FULL_SHEET ? PrinterPaper::FULL : PrinterPaper::STRIPS;
            }
        }

        return array_values(array_unique($papers));
    }

    /**
     * What staff have to change at the printer now, because it does not fit the running event or the shop. The shop
     * uses strips. Null if it fits, or if nobody has used the icon for the paper on this PC.
     */
    public function getPaperToSwitchTo(): ?string
    {
        $paper = PrinterPaper::get();
        $needed = $this->getPapers($this->getRunning()['designs'] ?? [])[0] ?? PrinterPaper::STRIPS;

        return $paper === null || $paper === $needed ? null : $needed;
    }

    /**
     * The booth uses the event from now on. Its photos and counts go on if it ran before.
     *
     * @param bool $confirmed Staff have seen the problems. A date that is not today is one of them.
     * @return Event
     * @throws EventException
     */
    public function start(string $id, bool $confirmed): array
    {
        return $this->locked(function () use ($id, $confirmed): array {
            $event = $this->read($id);
            $running = $this->getRunning();
            if ($running !== null) {
                return $running['id'] === $id ? $running : throw new EventException(EventException::OTHER_RUNNING, '', ['id' => $running['id']]);
            }
            $problems = $this->getProblems($id);
            $broken = array_filter($problems, static fn (array $problem): bool => $problem['field'] === 'designs');
            if (count($broken) === count($event['designs'])) {
                throw new EventException(EventException::NO_DESIGN, 'designs', ['problems' => $problems]);
            }
            if ($problems !== [] && !$confirmed) {
                throw new EventException(EventException::CONFIRM, '', ['problems' => $problems]);
            }
            $this->switchTo(function () use ($id, $event): void {
                $now = ($this->clock)();
                $this->write($id . '/' . self::STATE, ['started_at' => $event['started_at'] ?? $now, 'ended_at' => null]);
                // Last, because this is the moment when it counts.
                $this->write(self::RUNNING, ['id' => $id, 'since' => $now]);
            });
            self::log('An event was started.', $id);
            ActivityLogService::add(ActivityLogService::EVENT_STARTED, ['event' => $id]);

            return $this->getRunning() ?? throw new EventException(EventException::STORAGE);
        });
    }

    /**
     * Back to the setup of the shop. Also works if the event or running.json is damaged, or if no event runs.
     *
     * @throws EventException
     */
    public function end(): void
    {
        $this->locked(function (): void {
            $path = $this->getDirectory() . DIRECTORY_SEPARATOR . self::RUNNING;
            if (!file_exists($path)) {
                return;
            }
            $id = $this->getRunning()['id'] ?? null;
            $this->switchTo(function () use ($path, $id): void {
                self::retry(static fn (): bool => @unlink($path) || !file_exists($path));
                if ($id !== null) {
                    $this->write($id . '/' . self::STATE, ['ended_at' => ($this->clock)()] + $this->readFile($id . '/' . self::STATE));
                }
            });
            self::log('An event was ended.', $id ?? 'damaged');
            ActivityLogService::add(ActivityLogService::EVENT_ENDED, ['event' => $id]);
        });
    }

    /**
     * The names of all photos of the event, sorted. "strips" are in data/images. So are "photos", except for the single
     * photos of a strip: without collage.keep_single_images, the booth only has them as they came from the camera, in
     * data/tmp. getPhotoPath() finds the file for both.
     *
     * @return Photos
     */
    public function getPhotos(string $id): array
    {
        return $this->findPhotos()[$id] ?? ['strips' => [], 'photos' => []];
    }

    /**
     * Where a photo from getPhotos() is, or null if it is gone.
     */
    public function getPhotoPath(string $file): ?string
    {
        if (EventList::getIdOfFile($file) === null || preg_match('/^[\w.-]+$/D', $file) !== 1) {
            return null;
        }
        foreach ([FolderEnum::IMAGES, FolderEnum::TEMP] as $folder) {
            $path = $folder->absolute() . DIRECTORY_SEPARATOR . $file;
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @return EventSummary "strips" to "incomplete" are the counts, which stay when the photos are deleted. "photos"
     *                      are the files that are there now. "remind" is true if they are there for a long time.
     * @phpstan-impure
     * @throws EventException
     */
    public function getSummary(string $id): array
    {
        $event = $this->read($id);

        return $this->summarize($event, $this->getPhotos($id), ($this->getRunning()['id'] ?? null) === $id);
    }

    /**
     * Deletes all photos of the event with their copies. The counts stay, and so do strips that are online.
     *
     * @return array{deleted: int, waiting: int, left: int} Strips and photos. "waiting" still have to be uploaded, and
     *                                                      "left" are in use. Both can be deleted later.
     * @throws EventException
     */
    public function deletePhotos(string $id, bool $confirmed): array
    {
        return $this->locked(function () use ($id, $confirmed): array {
            $summary = $this->getSummary($id);
            $isRunning = $this->isMarkedAsRunning($id);
            if ($isRunning) {
                $this->checkVisit();
            }
            if (!$confirmed) {
                throw new EventException(EventException::CONFIRM, '', ['photos' => $summary['photos'], 'copied' => $summary['copied']]);
            }
            $photos = $this->createPhotos($id);
            $outbox = OutboxService::getInstance();
            $waiting = array_flip(array_filter(array_map(static fn (string $file): ?string => $photos->getKey($file), $outbox->getWaitingFiles()), is_string(...)));
            $ftp = ConfigurationService::getInstance()->getConfiguration()['ftp'];
            $result = ['deleted' => 0, 'waiting' => 0, 'left' => 0];
            $gone = [];
            foreach (self::findGroups($photos, $id) as $key => $files) {
                if (isset($waiting[$key])) {
                    $result['waiting']++;
                    continue;
                }
                $lock = FileLock::tryAcquireForPhoto($key . '.jpg');
                $isDeleted = $lock !== null && $photos->delete($files) === null;
                $lock?->release();
                $images = array_filter($files, static fn (string $file): bool => GuestPhotos::isImage($file) && $photos->getModified($file) === null);
                array_push($gone, ...array_values($images));
                if (!$isDeleted) {
                    $result['left']++;
                } elseif ($images !== []) {
                    $result['deleted']++;
                }
            }
            $names = array_map(GuestPhotos::getName(...), $gone);
            if ($names !== []) {
                try {
                    DatabaseManagerService::forEvent($id)->deleteContentsFromDB($names);
                } catch (\Exception $e) {
                    throw new EventException(EventException::STORAGE, '', [], $e);
                }
                $thumbs = array_map(static fn (string $name): string => FolderEnum::THUMBS->value . '/' . $name, $names);
                ImageMetadataCacheService::getInstance()->removeAll(array_map(GuestPhotos::getPath(...), [...$gone, ...$thumbs]));
                foreach ($ftp['enabled'] && $ftp['delete'] ? $names : [] as $name) {
                    $outbox->addDeletion($name);
                }
            }
            self::log('The photos of an event were deleted.', $id, $result);
            ActivityLogService::add(ActivityLogService::EVENT_PHOTOS_DELETED, ['event' => $id, 'count' => $result['deleted']]);

            return $result;
        });
    }

    /**
     * Call this when photos are on the USB stick. Photos that come later count as not copied.
     *
     * @param array<string, mixed> $what "strips" and "photos": the names that are on the stick, or true for all that are there now
     * @throws EventException
     */
    public function rememberCopy(string $id, array $what): void
    {
        $this->locked(function () use ($id, $what): void {
            $this->read($id);
            $current = $this->getPhotos($id);
            $copied = $this->readFile($id . '/' . self::COPIED);
            foreach (['strips', 'photos'] as $kind) {
                $value = $what[$kind] ?? [];
                $names = is_array($value) ? array_intersect($current[$kind], $value) : ($value === true ? $current[$kind] : []);
                $copied[$kind] = array_values(array_unique([...array_filter((array) ($copied[$kind] ?? []), is_string(...)), ...$names]));
            }
            $copied['at'] = ($this->clock)();
            $this->write($id . '/' . self::COPIED, $copied);
        });
    }

    /**
     * Raises the print limit of the running event, for api/printLimit.php.
     *
     * @throws EventException
     */
    public function addToPrintLimit(string $id, int $sheets): void
    {
        $this->locked(function () use ($id, $sheets): void {
            $event = $this->read($id);
            $data = self::normalize($event);
            if ($data['print_limit'] === 0) {
                // No limit
                return;
            }
            $data['print_limit'] = min(self::MAX_LIMIT, $data['print_limit'] + $sheets);
            $this->write($id . '/' . self::EVENT, $data);
        });
    }

    /**
     * The settings of the shop with the values of an event over them. Only what is listed here can differ.
     *
     * @param array<string, mixed> $config
     * @param Event $event
     * @return array<string, mixed>
     */
    public static function applyTo(array $config, array $event): array
    {
        $hadStrips = StartPageUtility::isOn($config, 'strip');
        foreach (self::START_PAGE as $switch) {
            [$section, $name] = StartPageUtility::SWITCHES[$switch];
            $config[$section][$name] = $event['start_page'][$switch];
        }
        if ($event['start_page']['strip'] && !$hadStrips) {
            // As in api/screens.php, because the layout may have changed while strips were off
            $limit = Collage::calculateLimit($config['collage'], new NullLogger());
            $config['collage']['limit'] = $limit['limit'];
            $config['collage']['placeholder'] = $limit['placeholderEnabled'];
        }
        if (!$event['paid']) {
            $config['cash']['enabled'] = false;
        }
        if (!$event['shop_texts']) {
            // Title, subtitle, names, and QR code of the shop. Guests only see the event.
            $config['event']['enabled'] = false;
            foreach (['title_visible', 'subtitle_visible', 'qr_visible'] as $name) {
                $config['start_screen'][$name] = false;
            }
        }
        $config['ui']['season'] = SeasonLookService::isValue('season', $event['screen']) ? $event['screen'] : SeasonLookService::OFF;
        // An event has one screen.
        $config['ui']['season_random'] = false;
        foreach ($event['animations'] as $moment => $value) {
            $config['ui'][MotionUtility::PREFIX . $moment] = $value;
        }
        $config['print']['limit'] = $event['print_limit'];
        $config['print']['session_limit'] = $event['guest_limit'];
        $config['database']['file'] = EventList::getName($event['id']);

        // An open start page loads again when this changes. The names of the hosts are no part of it.
        $shown = array_diff_key($event, array_flip(['token', 'version', 'name', 'kind', 'date', 'started_at', 'ended_at', 'since']));
        $config[self::SECTION] = [
            'id' => $event['id'],
            'host_line' => $event['host_line'],
            'version' => substr(hash('sha256', json_encode($shown, JSON_THROW_ON_ERROR)), 0, 12),
        ];

        return $config;
    }

    /**
     * @return array{Event|null, string|null} The event and the problem
     */
    private function readRunning(): array
    {
        $path = $this->getDirectory() . DIRECTORY_SEPARATOR . self::RUNNING;
        if (!is_file($path)) {
            return [null, null];
        }
        try {
            $running = $this->readFile(self::RUNNING);
        } catch (EventException) {
            // It may have been ended since the check above.
            clearstatcache(true, $path);

            return [null, is_file($path) ? 'running_damaged' : null];
        }
        clearstatcache(true, $path);
        if ($running === [] && !is_file($path)) {
            return [null, null];
        }
        $id = $running['id'] ?? null;
        if (!EventList::isId($id) || !is_int($running['since'] ?? null)) {
            return [null, 'running_damaged'];
        }
        try {
            return [['since' => $running['since']] + $this->read($id), null];
        } catch (EventException $e) {
            return [null, $e->reason === EventException::NOT_FOUND ? 'event_missing' : 'event_damaged'];
        }
    }

    /**
     * True also if the event is damaged, so it cannot be deleted before it is ended.
     */
    private function isMarkedAsRunning(string $id): bool
    {
        try {
            return ($this->readFile(self::RUNNING)['id'] ?? null) === $id;
        } catch (EventException) {
            return false;
        }
    }

    /**
     * Nobody may use the booth while the setup changes.
     *
     * @param \Closure(): void $change
     */
    private function switchTo(\Closure $change): void
    {
        $this->checkVisit();
        // First, because it waits for the photo of a strip, and that may wait for a print.
        (new UnfinishedStripService(ConfigurationService::getInstance()->getConfiguration()))->discard();
        $lock = FileLock::tryAcquire(PrintManagerService::LOCK) ?? throw new EventException(EventException::PRINTING);
        try {
            $this->checkVisit();
            $change();
        } finally {
            $lock->release();
        }
    }

    private function checkVisit(): void
    {
        $lists = [PrintManagerService::forShop()->printDb];
        $running = $this->getRunning();
        if ($running !== null) {
            $lists[] = PrintManagerService::forEvent($running['id'])->printDb;
        }
        $seconds = VisitCheck::getSecondsLeft(($this->clock)(), $lists);
        if ($seconds > 0) {
            throw new EventException(EventException::VISIT, '', ['seconds' => $seconds]);
        }
    }

    /**
     * @param Event $event
     * @param Photos $photos
     * @return EventSummary
     */
    private function summarize(array $event, array $photos, bool $isRunning): array
    {
        $id = $event['id'];
        try {
            $copied = $this->readFile($id . '/' . self::COPIED);
        } catch (EventException) {
            // Better to copy once more than to lose photos.
            $copied = [];
        }
        $count = static fn (string $kind): int => count(array_intersect($photos[$kind], (array) ($copied[$kind] ?? [])));
        $hasPhotos = $photos['strips'] !== [] || $photos['photos'] !== [];
        $end = $event['ended_at'] ?? $event['started_at'];

        return (new EventCountService())->get($id) + [
            'photos' => ['strips' => count($photos['strips']), 'photos' => count($photos['photos'])],
            'copied' => is_int($copied['at'] ?? null) ? [
                'at' => $copied['at'],
                'strips' => $count('strips'),
                'photos' => $count('photos'),
                'missing_strips' => count($photos['strips']) - $count('strips'),
                'missing_photos' => count($photos['photos']) - $count('photos'),
            ] : null,
            'remind' => $hasPhotos && !$isRunning && $end !== null && ($this->clock)() - $end >= self::REMIND_DAYS * 86400,
        ];
    }

    /**
     * @return array<string, Photos> By event
     */
    private function findPhotos(): array
    {
        $isOfEvent = static fn (string $name): bool => EventList::getIdOfFile($name) !== null && preg_match('/\.(?:jpe?g|png|gif|webp|mp4)$/iD', $name) === 1;
        $images = array_filter(self::scan(FolderEnum::IMAGES->absolute()), $isOfEvent);
        $singles = [];
        foreach ([...$images, ...array_filter(self::scan(FolderEnum::TEMP->absolute()), $isOfEvent)] as $name) {
            if (preg_match(self::SINGLE_PHOTO, $name, $match) === 1) {
                $singles[$match[1] . '.jpg'][$name] = true;
            }
        }
        $result = [];
        foreach ($images as $name) {
            $id = (string) EventList::getIdOfFile($name);
            $result[$id] ??= ['strips' => [], 'photos' => []];
            $isStrip = preg_match(self::SINGLE_PHOTO, $name) !== 1 && (isset($singles[$name]) || self::isStrip($name));
            if ($isStrip) {
                $result[$id]['strips'][] = $name;
                array_push($result[$id]['photos'], ...array_map(strval(...), array_keys($singles[$name] ?? [])));
            } else {
                $result[$id]['photos'][] = $name;
            }
        }

        return array_map(static function (array $photos): array {
            // The single photos of a strip can be in both folders.
            $photos['photos'] = array_unique($photos['photos']);
            sort($photos['strips']);
            sort($photos['photos']);

            return $photos;
        }, $result);
    }

    /**
     * For a strip without its single photos. The booth keeps a record of each strip as long as it is there. After
     * photos came back from a backup, only the shape is left.
     */
    private static function isStrip(string $name): bool
    {
        if (StripDesignService::getInstance()->hasRecord($name)) {
            return true;
        }
        $size = @getimagesize(FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $name);

        return $size !== false && $size[0] > 0 && $size[1] > 0 && abs(max($size[0], $size[1]) / min($size[0], $size[1]) - 3) < 0.03;
    }

    private function createPhotos(string $id): GuestPhotos
    {
        return new GuestPhotos([EventList::getName($id)]);
    }

    /**
     * GuestPhotos also finds those of the shop.
     *
     * @return array<string, list<string>>
     */
    private static function findGroups(GuestPhotos $photos, string $id): array
    {
        return array_filter($photos->findAll(), static fn (string $key): bool => str_starts_with($key, EventList::getPrefix($id)), ARRAY_FILTER_USE_KEY);
    }

    private static function hasScreen(string $screen): bool
    {
        $own = ScreenDesignService::getOwnId($screen);

        return $own === null ? SeasonLookService::isValue('season', $screen) : ScreenDesignService::getInstance()->find($own) !== null;
    }

    private function getToday(): string
    {
        return date('Y-m-d', ($this->clock)());
    }

    /**
     * @param array<string, mixed> $data
     * @return EventData
     * @throws EventException
     */
    private static function normalize(array $data): array
    {
        $check = static function (bool $isValid, string $field, string $reason = EventException::INVALID): void {
            if (!$isValid) {
                throw new EventException($reason, $field);
            }
        };
        $check(($data['version'] ?? null) === self::VERSION, 'version');
        foreach (['name' => self::MAX_NAME, 'host_line' => self::MAX_HOST_LINE] as $field => $max) {
            $text = $data[$field] ?? null;
            $check(is_string($text) && mb_check_encoding($text, 'UTF-8'), $field);
            $data[$field] = (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', (string) $text);
            $check(preg_match('/\p{Cc}/u', $data[$field]) === 0, $field);
            $check(mb_strlen($data[$field]) <= $max, $field, EventException::TOO_LONG);
        }
        $check($data['name'] !== '', 'name');
        $check(in_array($data['kind'] ?? null, self::KINDS, true), 'kind');
        $date = $data['date'] ?? null;
        $check(is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]), 'date');
        $designs = $data['designs'] ?? null;
        $check(is_array($designs) && array_is_list($designs) && $designs !== [] && count($designs) <= self::MAX_DESIGNS, 'designs');
        foreach ((array) $designs as $design) {
            $check(is_string($design) && preg_match('/^[a-z0-9-]{1,40}$/D', $design) === 1, 'designs');
        }
        $data['designs'] = array_values(array_unique((array) $designs));
        // An event still works when an update of the booth has removed its look.
        $check(is_string($data['screen'] ?? null) && $data['screen'] !== SeasonLookService::AUTO && preg_match('/^[a-z0-9:-]{1,60}$/D', $data['screen']) === 1, 'screen');
        $check(is_array($data['animations'] ?? null), 'animations');
        foreach ((array) $data['animations'] as $moment => $value) {
            $check(MotionUtility::isValue(MotionUtility::PREFIX . $moment, $value), 'animations');
        }
        foreach (['print_limit', 'guest_limit'] as $field) {
            $check(is_int($data[$field] ?? null) && $data[$field] >= 0 && $data[$field] <= self::MAX_LIMIT, $field);
        }
        $start = [];
        foreach (self::START_PAGE as $switch) {
            $check(is_array($data['start_page'] ?? null) && is_bool($data['start_page'][$switch] ?? null), 'start_page');
            $start[$switch] = $data['start_page'][$switch];
        }
        $data['start_page'] = $start;
        $check($start['strip'] || $start['photo'], 'start_page', EventException::START_EMPTY);
        $check(is_bool($data['download'] ?? null), 'download');
        // Events from before 1.10.0 do not have it.
        $data['shop_texts'] ??= false;
        $check(is_bool($data['shop_texts']), 'shop_texts');
        // Before 1.11.0. The host pays for the event, so it is free for guests.
        $data['paid'] ??= false;
        $check(is_bool($data['paid']), 'paid');

        $fields = ['version', 'name', 'kind', 'date', 'designs', 'screen', 'animations', 'print_limit', 'guest_limit', 'start_page', 'download', 'shop_texts', 'paid', 'host_line'];

        /** @phpstan-ignore return.type */
        return array_replace(array_flip($fields), array_intersect_key($data, array_flip($fields)));
    }

    /**
     * @return Event
     * @throws EventException
     */
    private function read(string $id): array
    {
        $this->checkId($id);
        try {
            $data = $this->readFile($id . '/' . self::EVENT);
            if (is_array($data['animations'] ?? null)) {
                // The booth may not know a value any more after an update.
                $data['animations'] = array_filter($data['animations'], static fn (mixed $value, int|string $moment): bool => MotionUtility::isValue(MotionUtility::PREFIX . $moment, $value), ARRAY_FILTER_USE_BOTH);
            }
            $event = self::normalize($data);
        } catch (EventException $e) {
            throw new EventException(is_dir($this->getDirectory($id)) ? EventException::DAMAGED : EventException::NOT_FOUND, '', [], $e);
        }
        try {
            $state = $this->readFile($id . '/' . self::STATE);
        } catch (EventException) {
            $state = [];
        }
        $time = static fn (string $name): ?int => is_int($state[$name] ?? null) ? $state[$name] : null;

        return ['id' => $id, 'token' => self::getToken($this->getFile($id))] + $event + ['started_at' => $time('started_at'), 'ended_at' => $time('ended_at'), 'since' => null];
    }

    private function checkId(string $id): void
    {
        if (!EventList::isId($id) || !is_dir($this->getDirectory($id))) {
            throw new EventException(EventException::NOT_FOUND);
        }
    }

    private function createId(): string
    {
        do {
            $id = bin2hex(random_bytes(4));
        } while (file_exists($this->getDirectory($id)) || file_exists(DatabaseManagerService::forEvent($id)->databaseFile));

        return $id;
    }

    /**
     * Changes with every change of event.json. A page sends it back, so it cannot replace what it never saw.
     */
    private static function getToken(string $path): string
    {
        return StripDesignService::getToken(is_file($path) ? (string) @file_get_contents($path) : null);
    }

    private function getDirectory(?string $id = null): string
    {
        return PathUtility::getAbsolutePath(self::DIRECTORY . ($id === null ? '' : '/' . $id));
    }

    private function getFile(string $id): string
    {
        return $this->getDirectory($id) . DIRECTORY_SEPARATOR . self::EVENT;
    }

    /**
     * @return array<string, mixed> Empty without a file
     * @throws EventException If it is damaged
     */
    private function readFile(string $name): array
    {
        $path = $this->getDirectory() . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            return [];
        }
        $maxBytes = str_ends_with($name, self::COPIED) ? null : self::MAX_BYTES;
        // On Windows, a file cannot be read for a moment while it is replaced. Guests must not get the shop setup then.
        for ($i = 0; ($content = @file_get_contents($path, false, null, 0, $maxBytes)) === false && $i < 10; $i++) {
            usleep(20000);
        }
        // Windows Notepad may add a byte order mark.
        $data = json_decode(str_starts_with((string) $content, "\xEF\xBB\xBF") ? substr((string) $content, 3) : (string) $content, true, 8);

        return is_array($data) ? $data : throw new EventException(EventException::DAMAGED, $name);
    }

    /**
     * A power cut leaves the old or the new file, never half of it.
     *
     * @param array<string, mixed> $data
     * @throws EventException
     */
    private function write(string $name, array $data): void
    {
        $path = $this->getDirectory() . DIRECTORY_SEPARATOR . $name;
        $folder = dirname($path);
        if (!is_dir($folder) && !@mkdir($folder, 0770, true) && !is_dir($folder)) {
            throw new EventException(EventException::STORAGE, $name);
        }
        // Phones in the network must not read the names of the hosts.
        if (!is_file($this->getDirectory() . '/.htaccess')) {
            @file_put_contents($this->getDirectory() . '/.htaccess', "Require all denied\n");
        }
        if (isset($data['animations']) && $data['animations'] === []) {
            $data['animations'] = new \stdClass();
        }
        $content = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        $temporary = $folder . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $handle = @fopen($temporary, 'xb');
            $isWritten = $handle !== false && fwrite($handle, $content) === strlen($content) && fflush($handle) && fsync($handle);
            if ($handle !== false) {
                fclose($handle);
            }
            if (!$isWritten) {
                throw new EventException(EventException::STORAGE, $name);
            }
            self::retry(static fn (): bool => @rename($temporary, $path));
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
        clearstatcache();
    }

    /**
     * On Windows, a file cannot be replaced or deleted for a moment while another request reads it.
     *
     * @param \Closure(): bool $job
     */
    private static function retry(\Closure $job): void
    {
        for ($i = 0; $i < 20; $i++) {
            if ($job()) {
                return;
            }
            usleep(50000);
            clearstatcache();
        }
        throw new EventException(EventException::STORAGE);
    }

    /**
     * @return list<string>
     */
    private static function scan(string $folder): array
    {
        return is_dir($folder) ? (@scandir($folder) ?: []) : [];
    }

    /**
     * @template T
     * @param \Closure(): T $job
     * @return T
     */
    private function locked(\Closure $job): mixed
    {
        try {
            $lock = FileLock::acquire(self::LOCK);
        } catch (\Exception $e) {
            throw new EventException(EventException::STORAGE, '', [], $e);
        }
        try {
            clearstatcache();

            return $job();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<string, int> $data
     */
    private static function log(string $message, string $id, array $data = []): void
    {
        LoggerService::getInstance()->getLogger('main')->info($message, ['event' => $id] + $data);
    }
}
