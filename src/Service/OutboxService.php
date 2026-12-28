<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\DownloadStorageException;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\EventList;
use Photobooth\Utility\ProtectedJsonFile;

/**
 * Uploads and remote deletions that still have to be sent.
 *
 * Every job is a file of its own in var/outbox, so jobs survive a restart and
 * a damaged file affects one job only. Sending happens in api/outbox.php, which
 * the booth calls in the background.
 */
class OutboxService
{
    private const TYPE_UPLOAD = 'upload';
    private const TYPE_DELETE = 'delete';
    /** For the QR download. Other names than for FTP, so version 1.2.0 leaves these jobs alone after a step back. */
    public const TYPE_ONLINE_UPLOAD = 'online_upload';
    public const TYPE_ONLINE_DELETE = 'online_delete';
    /** Version 1.3.0 leaves these jobs alone after a step back. */
    public const TYPE_ONLINE_GIF = 'online_gif';
    private const ONLINE_TYPES = [self::TYPE_ONLINE_UPLOAD, self::TYPE_ONLINE_GIF, self::TYPE_ONLINE_DELETE];

    private const FIRST_DELAY = 30;
    private const MAX_DELAY = 300;
    /** After so many online deletions, the list is read again, so the strip of a guest does not wait for all of them. */
    private const DELETIONS_AT_ONCE = 5;

    private readonly string $directory;
    private readonly NamedLogger $logger;

    public function __construct(private readonly ?RemoteStorageService $remoteStorage = null, private readonly ?DownloadService $downloads = null)
    {
        $this->directory = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'outbox';
        $this->logger = LoggerService::getInstance()->getLogger('outbox');
    }

    public function addUpload(string $file): bool
    {
        return $this->add(['type' => self::TYPE_UPLOAD, 'file' => $file, 'folder' => $this->remoteStorage()->getStorageFolder()]);
    }

    public function addDeletion(string $file): bool
    {
        return $this->add(['type' => self::TYPE_DELETE, 'file' => $file, 'folder' => $this->remoteStorage()->getStorageFolder()]);
    }

    /**
     * Only DownloadService calls this. It decides again if the job is still needed when it is sent.
     */
    public function addOnlineUpload(string $file, string $folder, int $revision): bool
    {
        return $this->add(['type' => self::TYPE_ONLINE_UPLOAD, 'file' => $file, 'folder' => $folder, 'revision' => $revision]);
    }

    /**
     * Makes and uploads the GIF of a strip that is online. Only DownloadService calls this, too.
     */
    public function addOnlineGif(string $file, string $folder, int $revision): bool
    {
        return $this->add(['type' => self::TYPE_ONLINE_GIF, 'file' => $file, 'folder' => $folder, 'revision' => $revision]);
    }

    /**
     * @param int $after Time of the storage before which nothing is deleted
     */
    public function addOnlineDeletion(string $file, string $folder, string $storage, int $after = 0): bool
    {
        return $this->add(['type' => self::TYPE_ONLINE_DELETE, 'file' => $file, 'folder' => $folder, 'storage' => $storage, 'after' => $after]);
    }

    /**
     * @param array<string, string|int> $job
     */
    private function add(array $job): bool
    {
        // The name starts with the time, so an alphabetical list is in order.
        $id = sprintf('job-%016d-%s', (int) (microtime(true) * 1000000), bin2hex(random_bytes(4)));
        try {
            // Version 1.1.0 needs "failed", if the booth goes back to it.
            $this->write($id, $job + ['created' => time(), 'next' => 0, 'attempts' => 0, 'error' => '', 'failed' => false]);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Could not add a job to the outbox.', ['type' => $job['type'], 'file' => $job['file'], 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Write a complete file first and rename it, so a power cut leaves no half-written job.
     *
     * @param array<string, mixed> $job
     */
    private function write(string $id, array $job): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Failed to create ' . $this->directory);
        }
        $temporaryFile = $this->path('new-' . bin2hex(random_bytes(8)));
        try {
            (new ProtectedJsonFile($temporaryFile))->update(static fn (): array => $job);
            if (!rename($temporaryFile, $this->path($id))) {
                throw new \RuntimeException('Failed to save ' . $id);
            }
        } finally {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>> Oldest first
     */
    public function getJobs(): array
    {
        $jobs = [];
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . 'job-*.php') ?: [] as $path) {
            try {
                $job = (new ProtectedJsonFile($path))->read();
            } catch (\RuntimeException $e) {
                // Another request may have finished the job in the meantime.
                if (is_file($path)) {
                    $this->logger->error('Could not read a job.', ['job' => basename($path), 'error' => $e->getMessage()]);
                }
                continue;
            }
            // E-mails of version 1.1.0 stay in the folder, but are never sent.
            if (isset($job['file'], $job['folder']) && in_array($job['type'] ?? '', [self::TYPE_UPLOAD, self::TYPE_DELETE, ...self::ONLINE_TYPES], true)) {
                $jobs[basename($path, '.php')] = $job;
            }
        }

        return $jobs;
    }

    /**
     * @return list<string> Photos and strips that still have to be uploaded
     */
    public function getWaitingFiles(): array
    {
        $uploads = array_filter($this->getJobs(), static fn (array $job): bool => in_array($job['type'], [self::TYPE_UPLOAD, self::TYPE_ONLINE_UPLOAD], true));

        return array_map(strval(...), array_column($uploads, 'file'));
    }

    public function countPending(): int
    {
        return count($this->getJobs());
    }

    public function countOnline(): int
    {
        return count(array_filter($this->getJobs(), self::isOnline(...)));
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function isOnline(array $job): bool
    {
        return in_array($job['type'], self::ONLINE_TYPES, true);
    }

    /**
     * Send everything that is due. Returns at once when another request is already sending.
     */
    public function process(int $maxSeconds = 60): void
    {
        $lock = @fopen($this->directory . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            $end = time() + $maxSeconds;
            $dead = [];
            $isExpiryDone = false;
            do {
                $deletions = 0;
                $jobs = array_filter($this->getDueJobs(), static fn (array $job): bool => !in_array(self::isOnline($job), $dead, true));
                foreach ($jobs as $id => $job) {
                    if (in_array(self::isOnline($job), $dead, true)) {
                        continue;
                    }
                    // The job may have been cancelled since the list was read.
                    if (!is_file($this->path($id))) {
                        continue;
                    }
                    if (time() >= $end) {
                        return;
                    }
                    if (!$this->send($id, $job)) {
                        // Do not wait for the same dead connection again. Its other jobs stay due.
                        $dead[] = self::isOnline($job);
                    }
                    // The next guest may wait for a strip since then.
                    if ($job['type'] === self::TYPE_ONLINE_GIF) {
                        break;
                    }
                    if ($job['type'] === self::TYPE_ONLINE_DELETE && ++$deletions === self::DELETIONS_AT_ONCE) {
                        break;
                    }
                }
                // Last, because guests wait for their uploads and nobody waits for this.
                if ($jobs === [] && !$isExpiryDone && !in_array(true, $dead, true)) {
                    $isExpiryDone = true;
                    $this->downloads()->queueExpired(array_column(array_filter($this->getJobs(), self::isOnline(...)), 'folder'));
                    $jobs = $this->getDueJobs();
                }
            } while ($jobs !== []);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Let the next run try everything again at once.
     *
     * @return bool False when another request is sending right now
     */
    public function makeDue(): bool
    {
        $lock = @fopen($this->directory . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return false;
        }
        try {
            foreach ($this->getJobs() as $id => $job) {
                if ($job['next'] > 0 && is_file($this->path($id))) {
                    $this->write($id, ['next' => 0] + $job);
                }
            }

            return true;
        } finally {
            fclose($lock);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getDueJobs(): array
    {
        $jobs = $this->getJobs();

        // Only the latest upload or deletion of a photo counts.
        $latest = [];
        foreach ($jobs as $id => $job) {
            // DownloadService knows by itself which upload is the latest, also if the clock was changed.
            if (self::isOnline($job)) {
                continue;
            }
            $key = $job['folder'] . '/' . $job['file'];
            if (isset($latest[$key])) {
                $this->remove($latest[$key]);
                unset($jobs[$latest[$key]]);
            }
            $latest[$key] = $id;
        }

        if (!ConfigurationService::getInstance()->getConfiguration()['ftp']['enabled']) {
            $jobs = array_filter($jobs, self::isOnline(...));
        }
        $now = time();
        // A longer wait than possible means that the clock was changed.
        $jobs = array_filter($jobs, static fn (array $job): bool => $job['next'] <= $now || $job['next'] > $now + self::MAX_DELAY);
        // Online deletions go last and GIFs before them, because guests wait for the uploads. Then jobs that failed before, so one bad file
        // cannot hold up the others.
        $ranks = [self::TYPE_ONLINE_GIF => 1, self::TYPE_ONLINE_DELETE => 2];
        $order = static fn (array $job): array => [$ranks[$job['type']] ?? 0, $job['next']];
        uasort($jobs, static fn (array $a, array $b): int => $order($a) <=> $order($b));

        return $jobs;
    }

    /**
     * @param array<string, mixed> $job
     * @return bool False when the server could not be used
     */
    private function send(string $id, array $job): bool
    {
        $image = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $job['file'];
        if ($job['type'] === self::TYPE_UPLOAD && !is_file($image)) {
            $this->logger->info('The photo was deleted, so it is not sent.', ['type' => $job['type'], 'file' => $job['file']]);
            $this->remove($id);

            return true;
        }

        try {
            match ($job['type']) {
                self::TYPE_UPLOAD => $this->remoteStorage()->upload($job['file'], $image, FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $job['file'], $job['folder']),
                self::TYPE_DELETE => $this->remoteStorage()->deletePhoto($job['file'], $job['folder']),
                default => $this->downloads()->process($job),
            };
            $this->remove($id);

            return true;
        } catch (\Throwable $e) {
        }

        if (self::isOnline($job)) {
            $this->downloads()->markDelayed($job, $e instanceof DownloadStorageException ? $e->reason : DownloadStorageException::FILE);
        }
        // Only this strip has to wait, so the others go on.
        $isServerUsable = $e instanceof DownloadStorageException && $e->isOnlyThisStrip;
        // Keep account names that look like an address out of the log.
        $error = (string) preg_replace('/[^\s<>()\[\]"\':,;]+@[^\s<>()\[\]"\':,;]+/', '…', strip_tags(mb_scrub($e->getMessage())));
        $job['attempts']++;
        $job['error'] = mb_substr(trim($error), 0, 300);
        $job['next'] = time() + min(self::MAX_DELAY, self::FIRST_DELAY * 2 ** min($job['attempts'] - 1, 10));
        $this->logger->error('Sending failed, it is tried again later.', [
            'type' => $job['type'],
            'file' => $job['file'],
            'attempts' => $job['attempts'],
            'error' => $job['error'],
        ]);
        // Do not bring back a job that was cancelled while it was sent.
        if (is_file($this->path($id))) {
            $this->write($id, $job);
        }

        return $isServerUsable;
    }

    /**
     * For a reset of the photos of the shop. Those of events stay. Strips that are online get a deletion, which stays here until it is sent.
     *
     * @throws \RuntimeException When something is left. It can be called again.
     */
    public function clearUploads(): void
    {
        $this->downloads()->cancelAll();
        foreach ($this->getJobs() as $id => $job) {
            if (EventList::getIdOfFile((string) $job['file']) !== null) {
                continue;
            }
            if ($job['type'] === self::TYPE_UPLOAD) {
                $this->remove($id);
            } elseif ($job['type'] === self::TYPE_ONLINE_UPLOAD) {
                $this->downloads()->cancel($job['file']);
                $this->remove($id);
            } elseif ($job['type'] === self::TYPE_ONLINE_GIF) {
                $this->remove($id);
            }
        }
    }

    public function clearOnline(): void
    {
        foreach ($this->getJobs() as $id => $job) {
            if (self::isOnline($job)) {
                $this->remove($id);
            }
        }
    }

    private function remove(string $id): void
    {
        if (is_file($this->path($id)) && !@unlink($this->path($id)) && is_file($this->path($id))) {
            throw new \RuntimeException('Failed to remove ' . $id);
        }
    }

    private function path(string $id): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $id . '.php';
    }

    private function remoteStorage(): RemoteStorageService
    {
        return $this->remoteStorage ?? RemoteStorageService::getInstance();
    }

    private function downloads(): DownloadService
    {
        return $this->downloads ?? DownloadService::getInstance();
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
