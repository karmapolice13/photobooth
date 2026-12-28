<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\RecipientRejectedException;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\ProtectedJsonFile;

/**
 * Uploads, remote deletions and e-mails that still have to be sent.
 *
 * Every job is a file of its own in var/outbox, so jobs survive a restart and
 * a damaged file affects one job only. Sending happens in api/outbox.php, which
 * the booth calls in the background.
 */
class OutboxService
{
    public const TYPE_UPLOAD = 'upload';
    public const TYPE_DELETE = 'delete';
    public const TYPE_MAIL = 'mail';

    private const FIRST_DELAY = 30;
    private const MAX_DELAY = 300;
    // About 40 minutes, because some mail servers reject the first tries on purpose.
    private const MAX_REJECTIONS = 10;

    private readonly string $directory;
    private readonly NamedLogger $logger;

    public function __construct(
        private readonly ?RemoteStorageService $remoteStorage = null,
        private readonly ?MailService $mail = null,
    ) {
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

    public function addMail(string $recipient, string $file): bool
    {
        return $this->add(['type' => self::TYPE_MAIL, 'file' => $file, 'recipient' => $recipient]);
    }

    /**
     * @param array<string, string> $job
     */
    private function add(array $job): bool
    {
        // The name starts with the time, so an alphabetical list is in order.
        $id = sprintf('job-%016d-%s', (int) (microtime(true) * 1000000), bin2hex(random_bytes(4)));
        try {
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
            if (isset($job['type'], $job['file'])) {
                $jobs[basename($path, '.php')] = $job;
            }
        }

        return $jobs;
    }

    public function countPending(): int
    {
        return count(array_filter($this->getJobs(), static fn (array $job): bool => !$job['failed']));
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
            $unavailable = [];
            do {
                $jobs = $this->getDueJobs($unavailable);
                foreach ($jobs as $id => $job) {
                    $channel = $this->getChannel($job);
                    // The job may have been cancelled since the list was read.
                    if (isset($unavailable[$channel]) || !is_file($this->path($id))) {
                        continue;
                    }
                    if (time() >= $end) {
                        return;
                    }
                    if (!$this->send($id, $job)) {
                        // Do not wait for the same dead connection again. The other jobs stay due.
                        $unavailable[$channel] = true;
                    }
                }
            } while ($jobs !== []);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Let the next run try everything again at once, also what was given up.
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
                if (($job['next'] > 0 || $job['failed']) && is_file($this->path($id))) {
                    $this->write($id, ['next' => 0, 'failed' => false] + $job);
                }
            }

            return true;
        } finally {
            fclose($lock);
        }
    }

    /**
     * @param array<string, bool> $unavailable
     * @return array<string, array<string, mixed>>
     */
    private function getDueJobs(array $unavailable): array
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        $enabled = ['ftp' => $config['ftp']['enabled'], 'mail' => $config['mail']['enabled']];
        $jobs = $this->getJobs();

        // Only the latest upload or deletion of a photo counts.
        $latest = [];
        foreach ($jobs as $id => $job) {
            if ($job['type'] === self::TYPE_MAIL) {
                continue;
            }
            $key = $job['folder'] . '/' . $job['file'];
            if (isset($latest[$key])) {
                $this->remove($latest[$key]);
                unset($jobs[$latest[$key]]);
            }
            $latest[$key] = $id;
        }

        $now = time();
        $jobs = array_filter($jobs, function (array $job) use ($enabled, $unavailable, $now): bool {
            $channel = $this->getChannel($job);
            // A longer wait than possible means that the clock was changed.
            $isDue = $job['next'] <= $now || $job['next'] > $now + self::MAX_DELAY;

            return $enabled[$channel] && !isset($unavailable[$channel]) && !$job['failed'] && $isDue;
        });
        // Jobs that failed before go last, so one bad file cannot hold up the others.
        uasort($jobs, static fn (array $a, array $b): int => $a['next'] <=> $b['next']);

        return $jobs;
    }

    /**
     * @param array<string, mixed> $job
     * @return bool False when the server could not be used
     */
    private function send(string $id, array $job): bool
    {
        $image = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $job['file'];
        if ($job['type'] !== self::TYPE_DELETE && !is_file($image)) {
            $this->logger->info('The photo was deleted, so it is not sent.', ['type' => $job['type'], 'file' => $job['file']]);
            $this->remove($id);

            return true;
        }

        $rejected = false;
        try {
            match ($job['type']) {
                self::TYPE_UPLOAD => $this->remoteStorage()->upload($job['file'], $image, FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $job['file'], $job['folder']),
                self::TYPE_DELETE => $this->remoteStorage()->deletePhoto($job['file'], $job['folder']),
                self::TYPE_MAIL => $this->mail()->sendPhoto($job['recipient'], $image, $id),
                default => throw new \UnexpectedValueException('Unknown job type ' . $job['type']),
            };
            $this->remove($id);

            return true;
        } catch (RecipientRejectedException $e) {
            $rejected = true;
        } catch (\Throwable $e) {
        }

        // Keep guest addresses out of the log.
        $error = (string) preg_replace('/[^\s<>()\[\]"\':,;]+@[^\s<>()\[\]"\':,;]+/', '…', strip_tags(mb_scrub($e->getMessage())));
        $job['attempts']++;
        $job['error'] = mb_substr(trim($error), 0, 300);
        $job['next'] = time() + min(self::MAX_DELAY, self::FIRST_DELAY * 2 ** min($job['attempts'] - 1, 10));
        $job['failed'] = $rejected && $job['attempts'] >= self::MAX_REJECTIONS;
        $this->logger->error($job['failed'] ? 'Sending failed for good.' : 'Sending failed, it is tried again later.', [
            'type' => $job['type'],
            'file' => $job['file'],
            'attempts' => $job['attempts'],
            'error' => $job['error'],
        ]);
        // Do not bring back a job that was cancelled while it was sent.
        if (is_file($this->path($id))) {
            $this->write($id, $job);
        }

        return $rejected;
    }

    /**
     * @param string[] $types
     */
    public function clear(array $types): void
    {
        foreach ($this->getJobs() as $id => $job) {
            if (in_array($job['type'], $types, true)) {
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

    /**
     * @param array<string, mixed> $job
     */
    private function getChannel(array $job): string
    {
        return $job['type'] === self::TYPE_MAIL ? 'mail' : 'ftp';
    }

    private function remoteStorage(): RemoteStorageService
    {
        return $this->remoteStorage ?? RemoteStorageService::getInstance();
    }

    private function mail(): MailService
    {
        return $this->mail ?? MailService::getInstance();
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
