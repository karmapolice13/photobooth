<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\DownloadStorageException;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\DownloadPage;
use Photobooth\Utility\EventList;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrivateJsonFile;
use Photobooth\Utility\S3Signature;
use Photobooth\Utility\SlugUtility;

/**
 * QR download with mobile data. See the contract in docs/workflow.md.
 *
 * Every strip has a record in var/downloads with its random folder and the time of its link, so the link
 * can be made again at any time and is never stored. The record decides what may be uploaded. The outbox
 * only says when. After the link has ended, the booth deletes the files, and the record goes when that is done.
 *
 * The lock "downloads" is short and never held during a request to the storage. Callers may hold the
 * lock of the photo, so this class must not wait for that one while it holds its own.
 */
class DownloadService
{
    public const FREE_BYTES = 10_000_000_000;

    private const WARN_BYTES = 8_000_000_000;
    /** The link starts a little earlier, so it also works if the clock of the booth is a few minutes fast. */
    private const HEAD_START = 600;
    private const DAY = 86400;
    /** Deletions wait so long for keys that are missing. A link lasts at most 7 days. */
    private const KEEP_DAYS = 10;
    private const WAITING = ['queued', 'uploading', 'delayed'];
    /** The outbox has the deletion. "ended" is only for this class, pages see "off". */
    private const DELETING = ['canceled', 'ended'];
    /** How far the GIF of a strip is ("gif_step" in the record). It only gets on the page when it is online. */
    private const GIF_NONE = 0;
    private const GIF_ONLINE = 1;
    private const GIF_ON_PAGE = 2;
    private const GIF_DONE = 3;
    /** A photo that stops PHP, for example because it needs too much memory, must not do so forever. */
    private const GIF_TRIES = 3;

    private readonly string $directory;
    private readonly NamedLogger $logger;
    private readonly \Closure $clock;

    /**
     * @param string|null $origin Only for tests, like $clock
     */
    public function __construct(
        private readonly ?DownloadSettingsService $settings = null,
        private readonly ?string $origin = null,
        ?\Closure $clock = null
    ) {
        $this->directory = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'downloads';
        $this->logger = LoggerService::getInstance()->getLogger('outbox');
        $this->clock = $clock ?? time(...);
    }

    /**
     * Gives a finished strip its link and queues the upload. A changed strip keeps its link.
     * Never throws, because the strip and the print do not depend on it.
     *
     * @param array<string, mixed>|null $gif From StripGifService::describe(), or null for a strip without a GIF
     */
    public function register(string $file, ?array $gif = null): void
    {
        try {
            $now = $this->now();
            $settings = $this->settings()->get();
            $lock = FileLock::acquire('downloads');
            $record = $this->readRecord($file);
            $isSame = $record !== null && $this->isUsable($record, $now) && $record['state'] !== 'canceled';
            if (!$isSame && !$this->isReadyFor($file)) {
                return;
            }
            if (!$isSame) {
                // The old link has ended by the clock of the booth, which can be wrong.
                if ($record !== null && !in_array($record['state'], self::DELETING, true) && !$this->queueDeletion($record, self::getEnd($record))) {
                    return;
                }
                $record = [
                    'file' => $file,
                    // 128 bits
                    'folder' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
                    'account' => $settings['account'],
                    'bucket' => $settings['bucket'],
                    'signed_at' => $now - self::HEAD_START,
                    'seconds' => self::getSeconds($settings['days']),
                    'revision' => 0,
                    'touched' => false,
                ];
            }
            // The photos or the filter changed, so an older GIF does not count any more.
            $record['gif'] = $gif;
            $record['gif_tries'] = 0;
            $record['revision']++;
            $record['state'] = 'queued';
            // The job first: without a record it does nothing, but a record without a job would wait forever.
            if (!OutboxService::getInstance()->addOnlineUpload($file, $record['folder'], $record['revision'])) {
                return;
            }
            $this->writeRecord($record);
        } catch (\Throwable $e) {
            $this->logger->error('A strip gets no online download.', ['file' => $file, 'error' => $e->getMessage()]);
        }
    }

    /**
     * True when new strips of the shop get a link.
     */
    public function isReady(): bool
    {
        return $this->settings()->isReady($this->now());
    }

    /**
     * True when the keys are there and work, also if the shop has the download off. An event has a switch of its own.
     */
    public function isTested(): bool
    {
        return $this->settings()->isTested($this->now());
    }

    /**
     * How many days the link of a strip works that is made now, or null if it gets none.
     */
    public function getDaysOfNewLinks(): ?int
    {
        $event = EventService::getInstance()->getRunning();
        $isOn = $event === null ? $this->isReady() : $event['download'] && $this->isTested();

        return $isOn ? intdiv(self::getSeconds($this->settings()->get()['days']), self::DAY) : null;
    }

    private static function getSeconds(int $days): int
    {
        return min(S3Signature::MAX_SECONDS, $days * self::DAY);
    }

    /**
     * What counts is the event of the photo, also if it has ended since.
     */
    private function isReadyFor(string $file): bool
    {
        $id = EventList::getIdOfFile($file);
        $event = $id === null ? null : EventService::getInstance()->get($id);

        return $event === null ? $this->isReady() : $event['download'] && $this->isTested();
    }

    /**
     * The guest deleted the strip. An upload that runs right now stops, or is deleted again after it.
     */
    public function cancel(string $file): void
    {
        $lock = FileLock::acquire('downloads');
        $record = $this->readRecord($file);
        if ($record === null || in_array($record['state'], self::DELETING, true)) {
            return;
        }
        if (!$this->queueDeletion($record)) {
            throw new \RuntimeException('Failed to queue an online deletion.');
        }
        $this->writeRecord(['state' => 'canceled'] + $record);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function queueDeletion(array $record, int $after = 0): bool
    {
        return !$record['touched']
            || OutboxService::getInstance()->addOnlineDeletion($record['file'], $record['folder'], $record['account'] . '/' . $record['bucket'], $after);
    }

    /**
     * Queues the deletion of strips whose link has ended, and removes records that are not needed any more. Only the
     * outbox calls this, in the background. Without internet, nothing changes until the next time.
     *
     * @param array<mixed> $foldersWithJobs Folders for which the outbox still has a job
     */
    public function queueExpired(array $foldersWithJobs): void
    {
        $now = $this->now();
        $isComplete = $this->settings()->isComplete();
        // Without keys, nothing can be deleted. They may come back, but by then the rule of the bucket has done it.
        $latest = $isComplete ? $now : $now - self::KEEP_DAYS * self::DAY;
        $ended = array_filter($this->getRecords(), static fn (array $record): bool => self::getEnd($record) <= $latest && !in_array($record['folder'], $foldersWithJobs, true));
        if ($ended === []) {
            return;
        }
        try {
            // A clock that is ahead must not delete a strip before the end that the guest was told.
            $time = $isComplete ? min($now, $this->client()->getServerTime()) : $latest;
        } catch (DownloadStorageException) {
            return;
        }
        $settings = $this->settings()->get();
        foreach ($ended as $old) {
            try {
                $lock = FileLock::acquire('downloads');
                $record = $this->readRecord($old['file']);
                if ($record === null || $record['folder'] !== $old['folder'] || self::getEnd($record) > $time) {
                    continue;
                }
                $canDelete = $isComplete && $record['account'] === $settings['account'] && $record['bucket'] === $settings['bucket'];
                if (!$record['touched'] || !$canDelete || ($record['deleted'] ?? false)) {
                    @unlink($this->getRecordPath($record['file']));
                } elseif ($this->queueDeletion($record)) {
                    $this->writeRecord(['state' => 'ended'] + $record);
                }
            } catch (\RuntimeException $e) {
                $this->logger->error('The deletion of an old strip could not be queued.', ['file' => $old['file'], 'error' => $e->getMessage()]);
            } finally {
                // The next strip takes the lock again, and other requests get a chance in between.
                unset($lock);
            }
        }
    }

    /**
     * The files are gone, or this booth cannot delete them any more.
     *
     * @param array<string, mixed> $job
     */
    private function finishDeletion(array $job): void
    {
        $lock = FileLock::acquire('downloads');
        $record = $this->readRecord($job['file']);
        if ($record === null || $record['folder'] !== $job['folder']) {
            return;
        }
        if ($record['state'] === 'canceled' && $this->now() < self::getEnd($record)) {
            // Until its end, the result page still has to know that the guest deleted it.
            $this->writeRecord(['deleted' => true] + $record);
        } else {
            @unlink($this->getRecordPath($record['file']));
        }
    }

    /**
     * How many strips are online, and when the link of the next one ends.
     *
     * @return array{count: int, next: ?int}
     */
    public function getOnline(): array
    {
        $settings = $this->settings()->get();
        $ends = array_map(self::getEnd(...), array_filter($this->getRecords(), static fn (array $record): bool => $record['touched']
            && $record['state'] !== 'canceled'
            && $record['account'] === $settings['account']
            && $record['bucket'] === $settings['bucket']));

        return ['count' => count($ends), 'next' => $ends === [] ? null : min($ends)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getRecords(): array
    {
        $records = [];
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . 'strip-*.php') ?: [] as $path) {
            try {
                $record = PrivateJsonFile::read($path);
            } catch (\RuntimeException) {
                $record = [];
            }
            if (isset($record['file'], $record['folder'], $record['state'])) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * The owner deletes all photos of the shop. Tries every strip before it reports a problem. Strips of events stay.
     *
     * @throws \RuntimeException When a strip is left. Its record stays, so it can be tried again.
     */
    public function cancelAll(): void
    {
        $failed = 0;
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . 'strip-*.php') ?: [] as $path) {
            try {
                $file = PrivateJsonFile::read($path)['file'] ?? null;
            } catch (\RuntimeException $e) {
                // Nobody knows its folder any more, so trying again would not help.
                $this->logger->error('A damaged record of an online strip was skipped.', ['record' => basename($path), 'error' => $e->getMessage()]);
                continue;
            }
            try {
                if (is_string($file) && EventList::getIdOfFile($file) === null) {
                    $this->cancel($file);
                }
            } catch (\RuntimeException $e) {
                $failed++;
                $this->logger->error('An online strip could not be canceled.', ['file' => $file, 'error' => $e->getMessage()]);
            }
        }
        if ($failed > 0) {
            throw new \RuntimeException($failed . ' online strips could not be canceled.');
        }
    }

    /**
     * @return array{state: string, ends: ?int} State as in the contract, and the time when the link ends
     */
    public function getStatus(string $file): array
    {
        $record = $this->findRecord($file);
        if ($record === null) {
            return ['state' => 'off', 'ends' => null];
        }
        $state = $record['state'];
        // Without a connection, the upload of a new strip has not been tried yet.
        if ($state === 'queued' && $this->readHealth()['error'] !== null) {
            $state = 'delayed';
        }

        return ['state' => $state, 'ends' => $state === 'canceled' ? null : self::getEnd($record)];
    }

    /**
     * The secret link of a strip, or null without one. Never write it to a log.
     */
    public function getLink(string $file): ?string
    {
        $record = $this->findRecord($file);
        if ($record === null || $record['state'] === 'canceled') {
            return null;
        }

        return $this->client()->createLink($record['folder'] . '/index.html', $record['signed_at'], $record['seconds']);
    }

    /**
     * Does one job of the outbox. Returning means that the job is done or not needed any more.
     *
     * @param array<string, mixed> $job
     * @throws DownloadStorageException When it has to be tried again
     */
    public function process(array $job): void
    {
        $isDeletion = $job['type'] === OutboxService::TYPE_ONLINE_DELETE;
        if (!$this->settings()->isComplete()) {
            // The keys may come back, but by then the rule of the bucket has deleted the files.
            if ($isDeletion && $this->now() > $job['created'] + self::KEEP_DAYS * self::DAY) {
                $this->finishDeletion($job);

                return;
            }
            throw new DownloadStorageException(DownloadStorageException::NOT_SET_UP);
        }
        if ($isDeletion) {
            $settings = $this->settings()->get();
            // The keys do not fit to another bucket.
            if ($job['storage'] !== $settings['account'] . '/' . $settings['bucket']) {
                $this->finishDeletion($job);

                return;
            }
            $client = $this->client();
            if (($job['after'] ?? 0) > 0 && $client->getServerTime() < $job['after']) {
                throw new DownloadStorageException(DownloadStorageException::CLOCK, 'the link still works', true);
            }
            // Only the files that the booth has uploaded. The page goes first, because it shows the others.
            $client->delete($job['folder'] . '/index.html');
            $client->delete($job['folder'] . '/strip.gif');
            $client->delete($job['folder'] . '/strip.jpg');
            $this->finishDeletion($job);
            $this->markHealthy();
        } elseif ($job['type'] === OutboxService::TYPE_ONLINE_GIF) {
            $this->addGif($job);
        } else {
            $this->upload($job);
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    private function upload(array $job): void
    {
        $record = $this->change($job, static fn (array $record): array => $record);
        if ($record === null) {
            return;
        }
        $settings = $this->settings()->get();
        if ($record['account'] !== $settings['account'] || $record['bucket'] !== $settings['bucket']) {
            $this->drop($job);

            return;
        }
        $client = $this->client();
        $end = self::getEnd($record);
        // The clock was ahead when the strip was made, and was corrected since.
        if ($this->now() < $record['signed_at']) {
            // Nobody waits for a link that starts later than any link may last.
            if ($record['signed_at'] - $client->getServerTime() > S3Signature::MAX_SECONDS) {
                $this->drop($job);

                return;
            }
            self::checkStart($client, $record);
        }
        if ($this->now() >= $end) {
            // Only the storage knows if the clock of the booth is right. Until it answers, the upload waits.
            if ($client->getServerTime() < $end) {
                throw new DownloadStorageException(DownloadStorageException::CLOCK);
            }
            $this->drop($job);

            return;
        }

        $picture = $this->readPicture($job['file']);
        if ($picture === null) {
            $this->cancel($job['file']);

            return;
        }
        // From here on, something may be online. A deletion by the guest sees that.
        $record = $this->change($job, static fn (array $record): array => [
            'touched' => true,
            'state' => $record['state'] === 'delayed' ? 'delayed' : 'uploading',
        ] + $record);
        if ($record === null) {
            return;
        }

        // The strip was changed, for example with a filter. The page must not show the old GIF next to the new strip.
        $hasPage = self::getGifStep($record) >= self::GIF_ON_PAGE;
        if ($hasPage) {
            $this->putPage($client, $record);
            if ($this->change($job, static fn (array $record): array => ['gif_step' => self::GIF_ONLINE] + $record) === null) {
                return;
            }
        }
        $client->put($record['folder'] . '/strip.jpg', $picture, $this->getPictureHeaders($record['signed_at']));
        $this->count(strlen($picture));
        // The clock may still be some minutes ahead. The storage told its time with the picture.
        self::checkStart($client, $record);
        if ($this->change($job, static fn (array $record): array => $record) === null) {
            return;
        }
        if (!$hasPage) {
            $this->putPage($client, $record);
        }
        // Its own job, so the code works now and the strips of other guests go first. An old GIF is replaced or deleted.
        if (($record['gif'] ?? null) !== null || self::getGifStep($record) !== self::GIF_NONE) {
            OutboxService::getInstance()->addOnlineGif($record['file'], $record['folder'], $record['revision']);
        }
        $this->change($job, static fn (array $record): array => ['state' => 'synced'] + $record);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function putPage(DownloadClient $client, array $record, bool $withGif = false): void
    {
        $page = $this->createPage($client, $record, $withGif);
        $client->put($record['folder'] . '/index.html', $page, self::getPageHeaders());
        $this->count(strlen($page));
    }

    /**
     * Makes the GIF of a strip that is online, uploads it, and then puts it on the page. Every step is noted before or
     * after it, so the job can stop anywhere and be done again. Without a GIF, the page stays as it is.
     *
     * @param array<string, mixed> $job
     */
    private function addGif(array $job): void
    {
        $change = fn (array $changes): ?array => $this->change($job, static fn (array $record): array => $changes + $record, ['synced']);
        $record = $change([]);
        $settings = $this->settings()->get();
        if (
            $record === null
            || self::getGifStep($record) === self::GIF_DONE
            || $record['account'] !== $settings['account']
            || $record['bucket'] !== $settings['bucket']
            || $this->now() >= self::getEnd($record)
        ) {
            return;
        }
        $client = $this->client();
        if ($job['attempts'] > 0) {
            // Without a connection, it is not worth making the GIF again.
            $client->getServerTime();
        }

        if (self::getGifStep($record) < self::GIF_ON_PAGE) {
            $gif = $this->createGif($record, $change);
            if ($gif === null) {
                if (self::getGifStep($record) === self::GIF_ONLINE && $change([]) !== null) {
                    $client->delete($record['folder'] . '/strip.gif');
                    $change(['gif_step' => self::GIF_NONE]);
                }

                return;
            }
            if ($change(['gif_step' => self::GIF_ONLINE, 'gif_tries' => 0]) === null) {
                return;
            }
            $client->put($record['folder'] . '/strip.gif', $gif, ['content-type' => 'image/gif'] + $this->getPictureHeaders($record['signed_at'], 'gif'));
            $this->count(strlen($gif));
        }
        // A deletion by the guest or another filter in the meantime has its own job, which comes after this one.
        if ($change(['gif_step' => self::GIF_ON_PAGE]) === null) {
            return;
        }
        $this->putPage($client, $record, true);
        $change(['gif_step' => self::GIF_DONE]);
    }

    /**
     * @param array<string, mixed> $record
     * @param callable(array<string, mixed>): ?array<string, mixed> $change
     * @return string|null Null without a GIF. The reason is in the log.
     */
    private function createGif(array $record, callable $change): ?string
    {
        if (($record['gif'] ?? null) === null || !self::wantsGif()) {
            return null;
        }
        $tries = $record['gif_tries'] ?? 0;
        $error = 'It stopped the booth ' . $tries . ' times.';
        if ($tries < self::GIF_TRIES && $change(['gif_tries' => $tries + 1]) !== null) {
            try {
                return (new StripGifService())->create($record['gif'], static fn (): bool => $change([]) !== null);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        // Nothing is wrong if the guest deleted or changed the strip.
        if ($change([]) !== null) {
            $this->logger->error('A strip stays online without a GIF.', ['file' => $record['file'], 'error' => $error]);
        }

        return null;
    }

    /**
     * The switch on the setup page.
     */
    public static function wantsGif(): bool
    {
        return (bool) (ConfigurationService::getInstance()->getConfiguration()['download']['gif'] ?? true);
    }

    /**
     * @param array<string, mixed> $record Records of version 1.3.0 have no step.
     */
    private static function getGifStep(array $record): int
    {
        return $record['gif_step'] ?? self::GIF_NONE;
    }

    /**
     * The code of the strip is never changed, because a guest may have it already. So the upload waits until the link works.
     *
     * @param array<string, mixed> $record
     */
    private static function checkStart(DownloadClient $client, array $record): void
    {
        if ($client->getServerTime() < $record['signed_at']) {
            throw new DownloadStorageException(DownloadStorageException::CLOCK, 'the link does not work yet', true);
        }
    }

    /**
     * The upload did not work and is tried again.
     *
     * @param array<string, mixed> $job
     */
    public function markDelayed(array $job, string $reason): void
    {
        $this->change($job, static fn (array $record): array => ['state' => 'delayed'] + $record);
        $this->changeHealth(fn (array $health): array => ['error' => ['reason' => $reason, 'at' => $this->now()]] + $health);
    }

    /**
     * The storage works again.
     */
    public function markHealthy(): void
    {
        $this->changeHealth(static fn (array $health): array => ['error' => null] + $health);
    }

    /**
     * Uploads a test strip, opens it like a phone, and deletes it. The download works only after this succeeded.
     *
     * @return array{success: bool, step: string, reason: ?string, clock_offset: ?int, rule: array{state: string, days: ?int}}
     */
    public function test(): array
    {
        $settings = $this->settings()->get();
        $rule = ['state' => 'unknown', 'days' => null];
        $result = static fn (string $step, ?string $reason, ?int $offset = null): array => [
            'success' => $reason === null, 'step' => $step, 'reason' => $reason, 'clock_offset' => $offset, 'rule' => $rule,
        ];
        if (!$this->settings()->isComplete()) {
            return $result('settings', DownloadStorageException::NOT_SET_UP);
        }

        $client = $this->client();
        $now = $this->now();
        $record = [
            'folder' => 'test-' . bin2hex(random_bytes(16)),
            'signed_at' => $now - self::HEAD_START,
            'seconds' => min(S3Signature::MAX_SECONDS, $settings['days'] * self::DAY),
        ];
        $names = [$record['folder'] . '/index.html', $record['folder'] . '/strip.jpg'];
        $links = array_map(static fn (string $name): string => $client->createLink($name, $record['signed_at'], $record['seconds']), $names);
        $picture = self::createTestPicture();
        $page = $this->createPage($client, $record);
        $offset = null;
        $step = 'upload';
        $error = null;
        try {
            $client->put($names[1], $picture, $this->getPictureHeaders($now));
            $offset = $now - $client->getServerTime();
            $headers = $client->put($names[0], $page, self::getPageHeaders());

            $step = 'open';
            $answer = $client->open($links[0]);
            self::check($answer, $page, 'text/html', '');
            $headers += $answer['headers'];
            $step = 'download';
            self::check($client->open($links[1]), $picture, 'image/jpeg', 'attachment');
            $rule = $this->checkRule($client, $settings['days'], $headers['x-amz-expiration'] ?? '', $now - $offset);
            // Links made with this clock would start too late or end too early.
            $step = 'clock';
            if (abs($offset) > self::HEAD_START / 2) {
                throw new DownloadStorageException(DownloadStorageException::CLOCK);
            }
            $step = 'delete';
        } catch (DownloadStorageException $e) {
            $error = $e;
        }
        try {
            array_map($client->delete(...), $names);
            if ($error === null && $client->open($links[0])['status'] !== 404) {
                $error = new DownloadStorageException(DownloadStorageException::ACCESS, 'the test files are still there');
            }
        } catch (DownloadStorageException $e) {
            // Without a connection, the first problem is the interesting one.
            $error ??= $e;
        }

        if ($error !== null) {
            if ($offset === null && $error->reason === DownloadStorageException::CLOCK) {
                $offset = $now - $client->getServerTime();
            }
            $this->logger->error('The test of the online storage failed.', ['step' => $step, 'error' => $error->getMessage()]);
            $this->settings()->markFailed();

            return ['rule' => $rule] + $result($step, $error->reason, $offset);
        }
        $this->settings()->markTested($settings, $now, $rule['state'], $rule['days']);
        $this->markHealthy();

        return ['rule' => $rule] + $result('done', null, $offset);
    }

    /**
     * Everything that the setup page and the staff may see. No keys.
     *
     * @return array<string, mixed>
     */
    public function getSummary(): array
    {
        $settings = $this->settings()->get();
        $health = $this->readHealth();

        return [
            'account' => $settings['account'],
            'bucket' => $settings['bucket'],
            'key_stored' => $settings['key_id'] !== '' && $settings['secret'] !== '',
            'days' => $settings['days'],
            'enabled' => $settings['enabled'],
            'ready' => $this->settings()->isReady($this->now()),
            'tested_at' => $settings['tested_at'] === 0 ? null : $settings['tested_at'],
            'rule' => ['state' => $settings['rule_days'] === null ? $settings['rule'] : self::compareRule($settings['rule_days'], $settings['days']), 'days' => $settings['rule_days']],
            'pending' => OutboxService::getInstance()->countOnline(),
            'error' => $health['error'],
            'month' => [
                'name' => $health['month'],
                'bytes' => $health['bytes'],
                'free_bytes' => self::FREE_BYTES,
                'warning' => $health['bytes'] >= self::WARN_BYTES,
                'dropped' => $health['dropped'],
            ],
        ];
    }

    /**
     * Forgets the keys. Waiting uploads and deletions cannot be done without them, so the rule of the bucket deletes the rest.
     */
    public function forget(): void
    {
        $this->settings()->forget();
        $lock = FileLock::acquire('downloads');
        OutboxService::getInstance()->clearOnline();
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . 'strip-*.php') ?: [] as $path) {
            @unlink($path);
        }
        $lock->release();
        $this->markHealthy();
    }

    /**
     * Changes the record if the job still belongs to it. Null when the strip was deleted or changed since.
     *
     * @param array<string, mixed> $job
     * @param callable(array<string, mixed>): array<string, mixed> $callback
     * @param list<string> $states The job is only for a strip in one of these states
     * @return array<string, mixed>|null
     */
    private function change(array $job, callable $callback, array $states = self::WAITING): ?array
    {
        $lock = FileLock::acquire('downloads');
        $record = $this->readRecord($job['file']);
        if (
            $record === null
            || $record['folder'] !== $job['folder']
            || $record['revision'] !== ($job['revision'] ?? null)
            || !in_array($record['state'], $states, true)
        ) {
            return null;
        }
        $new = $callback($record);
        if ($new !== $record) {
            $this->writeRecord($new);
        }

        return $new;
    }

    /**
     * @param array<string, mixed> $job
     */
    private function drop(array $job): void
    {
        if ($this->change($job, static fn (array $record): array => ['state' => 'dropped'] + $record) !== null) {
            $this->logger->error('An upload came too late and was given up.', ['file' => $job['file']]);
            $this->changeHealth(static fn (array $health): array => ['dropped' => $health['dropped'] + 1] + $health);
        }
    }

    private function readPicture(string $file): ?string
    {
        // Not while the strip is changed or deleted
        $lock = FileLock::acquireForPhoto($file);
        $path = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $file;
        if (!is_file($path)) {
            return null;
        }
        $picture = @file_get_contents($path);
        if ($picture === false || $picture === '') {
            throw new DownloadStorageException(DownloadStorageException::FILE);
        }

        return $picture;
    }

    /**
     * @return array<string, string>
     */
    private function getPictureHeaders(int $time, string $extension = 'jpg'): array
    {
        $name = SlugUtility::create(ApplicationService::getInstance()->getTitle()) . '-' . date('Y-m-d', $time + self::HEAD_START) . '.' . $extension;

        // Kept with the file, so the link needs nothing extra and the QR code stays small.
        return [
            'content-type' => 'image/jpeg',
            'content-disposition' => 'attachment; filename="' . $name . '"',
            'cache-control' => 'private, no-cache',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function getPageHeaders(): array
    {
        return ['content-type' => 'text/html; charset=utf-8', 'cache-control' => 'private, no-cache'];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function createPage(DownloadClient $client, array $record, bool $withGif = false): string
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        $logo = '';
        if ($config['logo']['enabled'] ?? true) {
            $path = trim((string) ($config['logo']['path'] ?? ''));
            foreach (array_filter([$path, 'resources/img/brand/logo.png']) as $candidate) {
                $logo = $logo !== '' ? $logo : DownloadPage::createLogo(PathUtility::getAbsolutePath($candidate));
            }
        }

        return DownloadPage::create(
            ApplicationService::getInstance()->getTitle(),
            $client->createLink($record['folder'] . '/strip.jpg', $record['signed_at'], $record['seconds']),
            self::getEnd($record),
            $logo,
            (string) ($config['colors']['primary'] ?? ''),
            $withGif ? $client->createLink($record['folder'] . '/strip.gif', $record['signed_at'], $record['seconds']) : ''
        );
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     */
    private static function check(array $answer, string $body, string $type, string $disposition): void
    {
        $isRight = $answer['status'] === 200
            && $answer['body'] === $body
            && str_starts_with(strtolower($answer['headers']['content-type'] ?? ''), $type)
            && str_starts_with(strtolower($answer['headers']['content-disposition'] ?? ''), $disposition)
            && ($disposition !== '' || !isset($answer['headers']['content-disposition']));
        if (!$isRight) {
            throw new DownloadStorageException(DownloadStorageException::PAGE, 'HTTP ' . $answer['status']);
        }
    }

    /**
     * A key for one bucket may usually not read the rules. Then the storage may still say when it deletes the test file.
     *
     * @return array{state: string, days: ?int}
     */
    private function checkRule(DownloadClient $client, int $linkDays, string $expiration, int $serverTime): array
    {
        try {
            $days = $client->getRuleDays();
        } catch (DownloadStorageException) {
            $time = preg_match('/expiry-date="([^"]+)"/', $expiration, $matches) === 1 ? strtotime($matches[1]) : false;
            if ($time === false) {
                return ['state' => 'unknown', 'days' => null];
            }
            $days = (int) floor(($time - $serverTime) / self::DAY + 0.01);
        }

        return ['state' => $days === null ? 'missing' : self::compareRule($days, $linkDays), 'days' => $days];
    }

    private static function compareRule(int $ruleDays, int $linkDays): string
    {
        return match (true) {
            $ruleDays < $linkDays => 'short',
            // Storages round up to the end of a day.
            $ruleDays > $linkDays + 1 => 'long',
            default => 'ok',
        };
    }

    private static function createTestPicture(): string
    {
        $image = imagecreatetruecolor(60, 180);
        imagefill($image, 0, 0, 0xEFE8D3);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    /**
     * A record with a link that still works.
     *
     * @return array<string, mixed>|null
     */
    private function findRecord(string $file): ?array
    {
        try {
            $lock = FileLock::acquire('downloads');
            $record = $this->readRecord($file);
        } catch (\RuntimeException) {
            return null;
        }

        return $record !== null && $this->isUsable($record, $this->now()) ? $record : null;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function isUsable(array $record, int $now): bool
    {
        $settings = $this->settings()->get();

        return $this->settings()->isComplete()
            && !in_array($record['state'], ['dropped', 'ended'], true)
            && $record['account'] === $settings['account']
            && $record['bucket'] === $settings['bucket']
            && $now < self::getEnd($record);
    }

    /**
     * @param array<string, mixed> $record
     */
    private static function getEnd(array $record): int
    {
        return $record['signed_at'] + $record['seconds'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readRecord(string $file): ?array
    {
        try {
            $record = PrivateJsonFile::read($this->getRecordPath($file));
        } catch (\RuntimeException) {
            return null;
        }

        return $record === [] ? null : $record;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function writeRecord(array $record): void
    {
        PrivateJsonFile::write($this->getRecordPath($record['file']), $record);
    }

    private function getRecordPath(string $file): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . 'strip-' . hash('sha256', strtolower($file)) . '.php';
    }

    private function count(int $bytes): void
    {
        $this->changeHealth(static fn (array $health): array => ['bytes' => $health['bytes'] + $bytes, 'error' => null] + $health);
    }

    /**
     * Counter of this month and the last problem.
     *
     * @return array{month: string, bytes: int, dropped: int, error: array{reason: string, at: int}|null}
     */
    private function readHealth(): array
    {
        $month = date('Y-m', $this->now());
        try {
            $health = PrivateJsonFile::read($this->directory . DIRECTORY_SEPARATOR . 'health.php');
        } catch (\RuntimeException) {
            $health = [];
        }
        if (($health['month'] ?? '') !== $month) {
            $health = ['error' => $health['error'] ?? null];
        }

        /** @phpstan-ignore return.type */
        return $health + ['month' => $month, 'bytes' => 0, 'dropped' => 0, 'error' => null];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $callback
     */
    private function changeHealth(callable $callback): void
    {
        try {
            $lock = FileLock::acquire('downloads');
            $health = $this->readHealth();
            $new = $callback($health);
            if ($new !== $health) {
                PrivateJsonFile::write($this->directory . DIRECTORY_SEPARATOR . 'health.php', $new);
            }
        } catch (\RuntimeException $e) {
            $this->logger->error('The counter of the online storage could not be saved.', ['error' => $e->getMessage()]);
        }
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    private function client(): DownloadClient
    {
        return new DownloadClient($this->settings()->get(), $this->origin);
    }

    private function settings(): DownloadSettingsService
    {
        return $this->settings ?? DownloadSettingsService::getInstance();
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
