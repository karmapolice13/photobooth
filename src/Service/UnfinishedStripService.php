<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\FileDelete;
use Photobooth\Utility\EventList;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ProtectedJsonFile;
use Psr\Log\LoggerInterface;

/**
 * Remembers the strip that guests are taking at the booth, so they can continue it after a crash,
 * see "continue after a crash" in docs/workflow.md. There is one booth, so there is one record.
 *
 * Nothing here may stop a photo or a strip. A record that a power cut damaged counts as none.
 *
 * @phpstan-type Strip array{file: string, design: ?string, layout: string, version: string, shots: int, time: int, photos: array<int, string>, session: string}
 * @phpstan-type Offer array{file: string, taken: int, shots: int, seconds: int}
 * @phpstan-type Continued array{file: string, shots: int, photos: list<int>, design: string, layout: string}
 */
final class UnfinishedStripService
{
    public const MAX_MINUTES = 15;

    private readonly ProtectedJsonFile $record;
    private readonly string $recordPath;
    private readonly LoggerInterface $logger;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param array<string, mixed> $config The settings, before a design or a layout of the page is applied to them
     * @param (\Closure(): int)|null $clock Only given by tests
     */
    public function __construct(private readonly array $config, ?LoggerInterface $logger = null, ?\Closure $clock = null)
    {
        $this->recordPath = PathUtility::getAbsolutePath('var/run/unfinished_strip.php');
        $this->record = new ProtectedJsonFile($this->recordPath);
        $this->logger = $logger ?? LoggerService::getInstance()->getLogger('main');
        $this->clock = $clock ?? time(...);
    }

    /**
     * Null for phones and other computers in the network. Their strips are never offered at the booth, and they
     * never learn about the strip that is taken there.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $server $_SERVER
     */
    public static function forBooth(array $config, array $server): ?self
    {
        return self::isBooth($server) ? new self($config) : null;
    }

    /**
     * True if the browser runs on the computer of the booth.
     *
     * @param array<string, mixed> $server $_SERVER
     */
    public static function isBooth(array $server): bool
    {
        // A proxy on the booth would make every phone look like the booth itself.
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED'] as $header) {
            if (isset($server[$header])) {
                return false;
            }
        }
        $address = (string) ($server['REMOTE_ADDR'] ?? '');

        return preg_match('/^(127\.\d+\.\d+\.\d+|::1|::ffff:127\.\d+\.\d+\.\d+)$/D', $address) === 1
            || ($address !== '' && $address === ($server['SERVER_ADDR'] ?? null));
    }

    /**
     * Call it for each saved photo of a strip, while holding the lock of the strip (FileLock).
     *
     * @param array{design: ?array<string, mixed>, layout: mixed, shots: int, session: string} $strip
     */
    public function addPhoto(string $file, int $number, string $path, bool $isNew, array $strip): void
    {
        if ($this->getMinutes() === 0) {
            return;
        }
        try {
            $hash = self::savePhotoForGood($path);
            $layout = $this->getLayout($strip['layout']);
            $this->update(function (array $record) use ($file, $number, $hash, $isNew, $strip, $layout): array {
                if ($isNew) {
                    $record = [
                        'file' => $file,
                        'design' => $strip['design']['id'] ?? null,
                        'layout' => $layout,
                        'version' => $strip['design']['version'] ?? $this->getLayoutVersion($layout),
                        'shots' => $strip['shots'],
                        'photos' => [],
                        'session' => $strip['session'],
                    ];
                } elseif (($record['file'] ?? null) !== $file) {
                    // Guests left this strip while the photo was saved.
                    return $record;
                }
                $record['photos'][$number] = $hash;
                $record['time'] = ($this->clock)();

                return $record;
            });
        } catch (\Throwable $e) {
            $this->logger->error('This strip cannot be continued after a crash.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * The strip is made or was left, so it is not offered again. Its photos stay as they are.
     */
    public function forget(?string $file = null): void
    {
        try {
            if (is_file($this->recordPath)) {
                $this->update(static fn (array $record): array => $file === null || ($record['file'] ?? null) === $file ? [] : $record);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not forget an unfinished strip.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Deletes the photos of the unfinished strip. Do not call it while holding the lock of a photo.
     *
     * @param string|null $file Only if it is this strip
     */
    public function discard(?string $file = null): void
    {
        $this->withStrip($file, function (array $strip): null {
            $this->remove($strip);
            if (CashService::isOn($this->config)) {
                // Without a strip, the guest gets the credit back.
                (new CashService($this->config))->endVisit($strip['session']);
            }

            return null;
        });
    }

    /**
     * What guests are asked, or null. Deletes the photos of a strip that cannot be continued any more.
     *
     * @phpstan-impure
     * @return Offer|null
     */
    public function getOffer(): ?array
    {
        return $this->withStrip(null, function (array $strip): ?array {
            $photos = $this->check($strip);

            return $photos === null ? null : [
                'file' => $strip['file'],
                'taken' => count($photos),
                'shots' => $strip['shots'],
                'seconds' => $this->getSecondsLeft($strip),
            ];
        });
    }

    /**
     * True if guests are taking a strip, or may be asked to continue it. It changes nothing and waits for nobody.
     *
     * @phpstan-impure
     */
    public function isWaiting(): bool
    {
        $strip = $this->read();

        return $strip !== null && $this->getSecondsLeft($strip) > 0;
    }

    /**
     * What the page needs to go on, or null if the offer has ended.
     *
     * @param string $session Of the browser that continues. The prints of this guest still count, also in a new session.
     * @phpstan-impure
     * @return Continued|null
     */
    public function continue(string $file, string $session): ?array
    {
        return $this->withStrip($file, function (array $strip) use ($session): ?array {
            $photos = $this->check($strip);
            if ($photos === null) {
                return null;
            }
            if ($strip['session'] !== $session) {
                PrintManagerService::getInstance()->moveSession($strip['session'], $session);
                if (CashService::isOn($this->config)) {
                    (new CashService($this->config))->moveVisit($strip['session'], $session);
                }
                $this->update(static fn (array $record): array => ['session' => $session] + $record);
            }
            $this->logger->info('An unfinished strip is continued.', ['photos' => count($photos), 'shots' => $strip['shots']]);

            return [
                'file' => $strip['file'],
                'shots' => $strip['shots'],
                'photos' => $photos,
                'design' => $strip['design'] ?? '',
                'layout' => $strip['layout'],
            ];
        });
    }

    /**
     * Waits until a photo is saved or a strip is made, which can go on after the browser is gone.
     *
     * @template T
     * @param callable(Strip): T $job
     * @return T|null
     */
    private function withStrip(?string $file, callable $job): mixed
    {
        try {
            $strip = $this->read();
            if ($strip === null || ($file !== null && $strip['file'] !== $file)) {
                return null;
            }
            $lock = FileLock::acquireForPhoto($strip['file']);
            try {
                $current = $this->read();

                return $current === null || $current['file'] !== $strip['file'] ? null : $job($current);
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            $this->logger->error('The unfinished strip cannot be used.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The numbers of the photos that are really there. Null if the strip cannot be continued, and then it is deleted.
     *
     * @param Strip $strip
     * @return non-empty-list<int>|null
     */
    private function check(array $strip): ?array
    {
        $photos = [];
        $reason = null;
        if ($this->getSecondsLeft($strip) <= 0) {
            $reason = 'too old, or the clock was changed';
        } elseif (empty($this->config['collage']['enabled'])) {
            $reason = 'strips are off';
        } elseif (EventList::getIdOfFile($strip['file']) !== (EventService::getInstance()->getRunning()['id'] ?? null)) {
            $reason = 'an event was started or ended';
        } elseif (!$this->isSameDesign($strip)) {
            $reason = 'the design was changed or turned off';
        } else {
            foreach ($strip['photos'] as $number => $hash) {
                if ($number < $strip['shots'] && @hash_file('xxh128', self::getPhotoPath($strip['file'], $number)) === $hash) {
                    $photos[] = $number;
                }
            }
            $reason = $photos === [] ? 'no photo is left' : null;
        }
        if ($reason !== null) {
            $this->logger->info('An unfinished strip is not offered.', ['reason' => $reason]);
            $this->remove($strip);

            return null;
        }
        sort($photos);

        return $photos;
    }

    /**
     * 0 if the offer is over. A time in the future means that the clock went back, so nobody knows how old the photos are.
     *
     * @param Strip $strip
     */
    private function getSecondsLeft(array $strip): int
    {
        $age = ($this->clock)() - $strip['time'];

        return $age < 0 ? 0 : max(0, $this->getMinutes() * 60 - $age);
    }

    /**
     * The dates of a season do not count here, because a strip that has begun keeps its design over midnight.
     *
     * @param Strip $strip
     */
    private function isSameDesign(array $strip): bool
    {
        if ($strip['design'] === null) {
            $layout = $this->getLayout($strip['layout']);

            return $layout === $strip['layout']
                && $this->getLayoutVersion($layout) === $strip['version']
                && Collage::calculateLimit(['layout' => $layout] + $this->config['collage'], $this->logger)['limit'] === $strip['shots'];
        }
        $design = StripDesignService::getInstance()->resolve($strip['design']);

        return $design !== null && $design['id'] === $strip['design'] && $design['version'] === $strip['version'];
    }

    /**
     * The layout that guests chose, if they may, or the one of the settings.
     */
    private function getLayout(mixed $chosen): string
    {
        $collage = $this->config['collage'];
        $isAllowed = is_string($chosen) && !empty($collage['allow_selection']) && in_array($chosen, $collage['layouts_enabled'] ?? [], true);

        return $isAllowed ? $chosen : (string) $collage['layout'];
    }

    private function getLayoutVersion(string $layout): string
    {
        $orientation = (string) ($this->config['collage']['orientation'] ?? 'landscape');

        return hash('xxh128', json_encode([$orientation, Collage::readLayout($layout, $orientation)[1]], JSON_THROW_ON_ERROR));
    }

    private function getMinutes(): int
    {
        return max(0, min(self::MAX_MINUTES, (int) ($this->config['collage']['resume_minutes'] ?? 0)));
    }

    /**
     * @param Strip $strip
     */
    private function remove(array $strip): void
    {
        $this->forget($strip['file']);
        $folder = FolderEnum::TEMP->absolute();
        // Also what a power cut left while the strip was made
        $files = array_filter([
            $folder . DIRECTORY_SEPARATOR . $strip['file'],
            ...(glob($folder . DIRECTORY_SEPARATOR . substr($strip['file'], 0, -4) . '-*.jpg') ?: []),
        ], is_file(...));
        foreach ($files as $file) {
            $delete = new FileDelete(basename($file), [$folder], (bool) ($this->config['picture']['keep_original'] ?? false));
            $delete->deleteFiles();
            if (!$delete->getLogData()['success']) {
                $this->logger->error('Could not delete a photo of an unfinished strip.', ['file' => basename($file)]);
            }
        }
    }

    private static function getPhotoPath(string $file, int $number): string
    {
        return FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . substr($file, 0, -4) . '-' . $number . '.jpg';
    }

    /**
     * Windows keeps new files in memory for a while. Without this, a power cut takes the last photos away.
     *
     * @return string Hash of the photo, because a power cut can also leave a file of the right size without its content
     */
    private static function savePhotoForGood(string $path): string
    {
        $handle = @fopen($path, 'r+b');
        if ($handle !== false) {
            @fsync($handle);
            fclose($handle);
        }
        $hash = @hash_file('xxh128', $path);
        if ($hash === false) {
            throw new \RuntimeException('The photo cannot be read.');
        }

        return $hash;
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $callback
     */
    private function update(callable $callback): void
    {
        try {
            $this->record->update($callback);
        } catch (\RuntimeException) {
            @unlink($this->recordPath);
            $this->record->update($callback);
        }
    }

    /**
     * @return Strip|null
     */
    private function read(): ?array
    {
        try {
            $record = $this->record->read();
        } catch (\RuntimeException) {
            $this->logger->error('The record of the unfinished strip is damaged.');
            @unlink($this->recordPath);

            return null;
        }
        $photos = $record['photos'] ?? null;
        $isUsable = is_string($record['file'] ?? null) && preg_match('/^(?:event-[0-9a-f]{8}_)?\w+\.jpg$/D', $record['file']) === 1
            && array_key_exists('design', $record) && ($record['design'] === null || is_string($record['design']))
            && is_string($record['layout'] ?? null)
            && is_string($record['version'] ?? null)
            && is_int($record['shots'] ?? null) && $record['shots'] >= 1 && $record['shots'] <= 999
            && is_int($record['time'] ?? null)
            && is_string($record['session'] ?? null)
            && is_array($photos)
            && array_filter($photos, is_string(...)) === $photos
            && array_filter(array_keys($photos), is_int(...)) === array_keys($photos);
        if (!$isUsable) {
            return null;
        }
        /** @var Strip $record */
        return $record;
    }
}
