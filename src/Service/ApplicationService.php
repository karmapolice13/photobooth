<?php

namespace Photobooth\Service;

use Photobooth\Utility\PathUtility;

class ApplicationService
{
    private const DEV_PLACEHOLDER_VERSION = '4.99.0';

    private const RELEASE_URL = 'https://api.github.com/repos/karmapolice13/photobooth/releases/latest';
    private const RELEASE_TIMEOUT = 4;

    protected ?string $version = null;
    private ?string $latestRelease = null;

    public function getTitle(): string
    {
        return 'Sulyap Talâ';
    }

    public function getVersion(): string
    {
        // Development versions ask Git, which is too slow to do on every request.
        return $this->version ??= $this->calculatePhotoboothVersion();
    }

    protected function calculatePhotoboothVersion(): string
    {
        $packageJsonPath = PathUtility::getRootPath() . DIRECTORY_SEPARATOR . 'package.json';
        if (!is_file($packageJsonPath)) {
            throw new \Exception('Package file not found.');
        }
        $packageContent = file_get_contents($packageJsonPath);
        if ($packageContent === false) {
            throw new \Exception('Error loading package file: ' . $packageJsonPath);
        }
        $package = json_decode($packageContent, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Error decoding package file: ' . json_last_error_msg());
        }

        $gitVersion = '';
        $version = '';
        if ($package['version'] === self::DEV_PLACEHOLDER_VERSION) {
            $gitVersion = $this->getGitVersion();
        } else {
            $version = $package['version'] ?? 'unknown';
        }

        return trim($version . ' ' . $gitVersion) ?: 'unknown';
    }

    private function getGitVersion(): string
    {
        $hash = trim(shell_exec('git rev-parse --short HEAD') ?: '');
        $date = trim(shell_exec('git log -1 --format=%cd --date=short') ?: '');

        if ($hash && $date) {
            return sprintf('%s-dev %s', $hash, $date);
        }

        return $hash ? sprintf('%s-dev', $hash) : '';
    }

    /**
     * Asks GitHub for the newest release of this fork, for example "1.2.0".
     *
     * Only the admin panel may call this, because it needs the internet.
     *
     * @throws \RuntimeException when there is no answer within a few seconds or no release
     */
    public function getLatestRelease(): string
    {
        return $this->latestRelease ??= $this->requestLatestRelease();
    }

    private function requestLatestRelease(): string
    {
        $url = $this->getReleaseUrl();
        if (!in_array((string)parse_url($url, PHP_URL_SCHEME), stream_get_wrappers(), true)) {
            throw new \RuntimeException('PHP cannot open secure addresses. The extension openssl is off.');
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                // For the connection and for each wait on an answer
                'timeout' => self::RELEASE_TIMEOUT,
                'header' => "User-Agent: photobooth-update-check\r\nAccept: application/vnd.github+json\r\n",
            ],
        ]);
        // Without internet this is normal, so it must not fill the log with warnings.
        $content = @file_get_contents($url, false, $context, 0, 1024 * 1024);
        if ($content === false) {
            throw new \RuntimeException('GitHub cannot be reached or has no release.');
        }

        $data = json_decode($content, true);
        $tag = is_array($data) ? ($data['tag_name'] ?? null) : null;
        if (!is_string($tag) || preg_match('/^v?(\d+\.\d+\.\d+)$/', $tag, $matches) !== 1) {
            throw new \RuntimeException('GitHub returned no valid release.');
        }

        return $matches[1];
    }

    protected function getReleaseUrl(): string
    {
        return self::RELEASE_URL;
    }

    /**
     * Check whether an update to the photobooth software is available.
     */
    public function checkUpdate(): bool
    {
        // scripts/pack-build.js writes the real version. A Git checkout has none to compare.
        $localVersion = $this->getVersion();
        if (preg_match('/^\d+\.\d+\.\d+/', $localVersion) !== 1) {
            return false;
        }

        try {
            return version_compare($localVersion, $this->getLatestRelease(), '<');
        } catch (\RuntimeException) {
            return false;
        }
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
