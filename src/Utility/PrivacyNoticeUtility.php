<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Service\BackupService;
use Photobooth\Service\DownloadService;
use Photobooth\Service\EventService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\PhotoCleanupService;

/**
 * The privacy notice behind the button "Privacy" on the start page.
 * docs/workflow.md has the rules. api.privacy in core.js shows the notice.
 *
 * What it says about the photos comes from what the booth really does now, so staff cannot make it wrong.
 *
 * @phpstan-type Facts array{prints: bool, days: int|null, backup: bool, onlineDays: int|null, ftp: bool, hosts: string}
 */
final class PrivacyNoticeUtility
{
    /** Longest text of each setting in the section "ui" */
    public const LIMITS = [
        'privacy_text' => 300,
        'privacy_contact' => 80,
    ];

    /** The text as it is saved, see ReadyPageUtility::clean() */
    public static function normalize(string $setting, string $text): string
    {
        return ReadyPageUtility::clean($text, self::LIMITS[$setting], $setting === 'privacy_text');
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function isOn(array $config): bool
    {
        return !empty($config['ui']['privacy_notice']) && empty($config['ui']['selfie_mode']);
    }

    /**
     * What the booth does with the photos of the next guests.
     *
     * @param array<string, mixed> $config With the running event
     * @return Facts
     */
    public static function getFacts(array $config): array
    {
        $isEvent = isset($config[EventService::SECTION]);

        return [
            'prints' => !empty($config['print']['from_result']) || !empty($config['print']['from_gallery']) || !empty($config['print']['auto']),
            // The cleanup leaves the photos of events alone.
            'days' => $isEvent ? null : (new PhotoCleanupService())->getActiveDays(),
            'backup' => (new BackupService())->isOn(),
            'onlineDays' => DownloadService::getInstance()->getDaysOfNewLinks(),
            'ftp' => !empty($config['ftp']['enabled']),
            'hosts' => trim((string) ($config[EventService::SECTION]['host_line'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param Facts $facts
     * @return array{facts: list<string>, text: string, contact: string} Plain text
     */
    public static function getTexts(array $config, array $facts): array
    {
        $translate = LanguageService::getInstance()->translate(...);
        $count = static fn (string $key, int $days): string => str_replace('%s', (string) $days, $translate($key . ($days === 1 ? '_one' : '')));

        return [
            'facts' => array_values(array_filter([
                $translate($facts['prints'] ? 'privacy_use_print' : 'privacy_use'),
                $facts['days'] === null ? $translate('privacy_keep_staff') : $count('privacy_keep_days', $facts['days']),
                $facts['backup'] ? $translate('privacy_backup') : '',
                $facts['onlineDays'] === null ? '' : $count('privacy_online', $facts['onlineDays']),
                $facts['ftp'] ? $translate('privacy_ftp') : '',
                // The words that the hosts already have on the start page
                $facts['hosts'],
            ], static fn (string $text): bool => $text !== '')),
            'text' => self::getOwn($config, 'privacy_text'),
            'contact' => self::getOwn($config, 'privacy_contact'),
        ];
    }

    /**
     * Changes with everything in the notice, so a waiting start page can see that it has to load again. The texts of
     * the booth are left out: they can differ between the page and its endpoint, see LanguageService::setForWholePrints().
     *
     * @param array<string, mixed> $config
     */
    public static function getVersion(array $config): string
    {
        return self::isOn($config) ? substr(hash('sha256', json_encode([
            self::getFacts($config),
            self::getOwn($config, 'privacy_text'),
            self::getOwn($config, 'privacy_contact'),
        ], JSON_THROW_ON_ERROR)), 0, 8) : '';
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function getOwn(array $config, string $setting): string
    {
        $text = $config['ui'][$setting] ?? '';

        return self::normalize($setting, is_scalar($text) ? (string) $text : '');
    }
}
