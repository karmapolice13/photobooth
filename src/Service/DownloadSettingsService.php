<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Exception\DownloadStorageException;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrivateJsonFile;

/**
 * Account and keys of the online storage for the QR download.
 *
 * They are kept next to the web folder, never in the configuration, because parts of the
 * configuration go to browsers, themes, backups, and the debug panel.
 */
class DownloadSettingsService
{
    private const DEFAULTS = [
        'account' => '',
        'bucket' => '',
        'key_id' => '',
        'secret' => '',
        'days' => 3,
        'enabled' => true,
        'tested_at' => 0,
        'rule' => 'unknown',
        'rule_days' => null,
    ];

    /** @var array<string, mixed>|null */
    private ?array $settings = null;

    public function __construct(private readonly ?string $directory = null)
    {
    }

    /**
     * All settings with the keys. Only for signing.
     *
     * @return array{account: string, bucket: string, key_id: string, secret: string, days: int, enabled: bool, tested_at: int, rule: string, rule_days: ?int}
     */
    public function get(): array
    {
        if ($this->settings === null) {
            try {
                $stored = PrivateJsonFile::read($this->getFile());
            } catch (\RuntimeException) {
                // A damaged file must not stop the booth. The setup page asks for the keys again.
                $stored = [];
            }
            $this->settings = array_intersect_key($stored, self::DEFAULTS) + self::DEFAULTS;
        }

        /** @phpstan-ignore return.type */
        return $this->settings;
    }

    public function isComplete(): bool
    {
        $settings = $this->get();

        return $settings['account'] !== '' && $settings['bucket'] !== '' && $settings['key_id'] !== '' && $settings['secret'] !== '';
    }

    /**
     * True when new strips get a link. A clock before the last test is certainly wrong, and so would be the link.
     */
    public function isReady(int $now): bool
    {
        return $this->get()['enabled'] && $this->isTested($now);
    }

    /**
     * True when the last test succeeded, also if the download is turned off.
     */
    public function isTested(int $now): bool
    {
        $testedAt = $this->get()['tested_at'];

        return $this->isComplete() && $testedAt > 0 && $now >= $testedAt - 3600;
    }

    /**
     * Empty keys keep the stored ones. Other access data has to be tested again.
     *
     * @throws DownloadStorageException
     */
    public function save(string $account, string $bucket, #[\SensitiveParameter] string $keyId, #[\SensitiveParameter] string $secret, string $days): void
    {
        $old = $this->get();
        $new = [
            'account' => strtolower(trim($account)),
            'bucket' => trim($bucket),
            'key_id' => trim($keyId) === '' ? $old['key_id'] : trim($keyId),
            'secret' => trim($secret) === '' ? $old['secret'] : trim($secret),
        ];
        $rules = [
            // Only an ID, so no other address can be entered.
            'account' => ['/^[0-9a-f]{32}$/D', DownloadStorageException::ACCOUNT],
            'bucket' => ['/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D', DownloadStorageException::BUCKET],
            'key_id' => ['/^[A-Za-z0-9]{16,128}$/D', DownloadStorageException::KEY],
            'secret' => ['#^[A-Za-z0-9/+=_-]{32,128}$#D', DownloadStorageException::KEY],
        ];
        foreach ($rules as $name => [$pattern, $reason]) {
            if (preg_match($pattern, $new[$name]) !== 1) {
                throw new DownloadStorageException($reason, 'not valid: ' . $name);
            }
        }
        if (preg_match('/^[1-7]$/D', $days) !== 1) {
            throw new DownloadStorageException(DownloadStorageException::DAYS);
        }
        if (array_diff_assoc($new, $old) !== []) {
            $new += ['tested_at' => 0, 'rule' => 'unknown', 'rule_days' => null];
        }
        $this->write(['days' => (int) $days] + $new + $old);
    }

    /**
     * Only for the settings that were tested, in case someone saved others in the meantime.
     *
     * @param array<string, mixed> $tested
     */
    public function markTested(#[\SensitiveParameter] array $tested, int $time, string $rule, ?int $ruleDays): void
    {
        $this->settings = null;
        $current = $this->get();
        foreach (['account', 'bucket', 'key_id', 'secret'] as $name) {
            if ($current[$name] !== $tested[$name]) {
                return;
            }
        }
        $this->write(['tested_at' => $time, 'rule' => $rule, 'rule_days' => $ruleDays] + $current);
    }

    /**
     * A failed test turns the download off until a test succeeds.
     */
    public function markFailed(): void
    {
        $this->write(['tested_at' => 0] + $this->get());
    }

    public function setEnabled(bool $enabled): void
    {
        $this->write(['enabled' => $enabled] + $this->get());
    }

    public function forget(): void
    {
        $this->settings = null;
        $file = $this->getFile();
        if (is_file($file) && !@unlink($file)) {
            throw new DownloadStorageException(DownloadStorageException::FOLDER, 'the keys could not be deleted');
        }
    }

    /**
     * The folder next to the web folder, for example C:\Apache24\photobooth-private.
     */
    public function getDirectory(): string
    {
        if ($this->directory !== null) {
            return $this->directory;
        }
        $parent = dirname(rtrim(PathUtility::getRootPath(), '/\\'));
        $webFolder = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        // The booth can be in a subfolder of the web folder.
        if (($_SERVER['DOCUMENT_ROOT'] ?? '') !== '' && $webFolder !== false && self::isInside($parent, $webFolder)) {
            $parent = dirname($webFolder);
        }

        return rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . 'photobooth-private';
    }

    private static function isInside(string $path, string $folder): bool
    {
        $normalize = static fn (string $value): string => rtrim(str_replace('\\', '/', PHP_OS_FAMILY === 'Windows' ? strtolower($value) : $value), '/') . '/';

        return str_starts_with($normalize($path), $normalize($folder));
    }

    private function getFile(): string
    {
        return $this->getDirectory() . DIRECTORY_SEPARATOR . 'download-storage.php';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function write(#[\SensitiveParameter] array $settings): void
    {
        try {
            PrivateJsonFile::write($this->getFile(), $settings);
        } catch (\RuntimeException) {
            throw new DownloadStorageException(DownloadStorageException::FOLDER, 'the private folder cannot be written');
        }
        $this->settings = $settings;
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
