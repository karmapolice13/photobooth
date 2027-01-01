<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Service\CashService;
use Photobooth\Service\EventService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Service\StaffAccessService;

/**
 * What guests see on the start page: its buttons, the lock for staff, and the camera picture behind it.
 * docs/workflow.md has the rules. api/screens.php saves the switches, and so does the settings form.
 */
final class StartPageUtility
{
    /** Every switch with its section and its name in the configuration */
    public const SWITCHES = [
        'strip' => ['collage', 'enabled'],
        'photo' => ['picture', 'enabled'],
        'gallery' => ['gallery', 'enabled'],
        'lock' => ['ui', 'start_lock'],
        'camera' => ['preview', 'asBackground'],
    ];

    /**
     * @param array<string, mixed> $config
     */
    public static function isOn(array $config, string $switch): bool
    {
        [$section, $name] = self::SWITCHES[$switch];

        // A lock that is not in the settings yet is on.
        return !empty($config[$section][$name] ?? ($switch === 'lock'));
    }

    /**
     * Guests can start with a strip or a single photo. One of them always stays on.
     *
     * @param array<string, mixed> $config
     */
    public static function canStart(array $config): bool
    {
        return self::isOn($config, 'strip') || self::isOn($config, 'photo');
    }

    /**
     * What an open page compares with the answer of api/stripMenu.php, to see that it has to load again.
     *
     * @param array<string, mixed> $config
     */
    public static function getVersion(array $config): string
    {
        $isShown = static fn (string $switch): bool => $switch === 'camera' ? SeasonLookService::isCameraBehind($config) : self::isOn($config, $switch);

        // The texts of the get ready page come with the page, too.
        $version = trim(implode(' ', array_filter(array_keys(self::SWITCHES), $isShown)) . ' ' . ReadyPageUtility::getVersion($config));
        $thanks = ThanksPageUtility::getVersion($config);
        if ($thanks !== '') {
            $version = trim($version . ' thanks-' . $thanks);
        }
        // So do the words while a photo is taken.
        $cheese = $config['picture']['cheese_text'] ?? '';
        if ($cheese !== '') {
            $version = trim($version . ' cheese-' . substr(hash('sha256', $cheese), 0, 8));
        }
        if (CashService::isOn($config)) {
            $version = trim($version . ' cash-' . implode('-', $config['cash']));
        }
        $privacy = PrivacyNoticeUtility::getVersion($config);
        if ($privacy !== '') {
            $version = trim($version . ' privacy-' . $privacy);
        }
        $event = $config[EventService::SECTION]['version'] ?? null;

        // Another event, or none, changes more than the start page, for example the limits and the gallery.
        return $event === null ? $version : $version . ' event-' . $event;
    }

    /**
     * The large buttons that start a photo, by their command. Label and icon are keys.
     *
     * @param array<string, mixed> $config
     * @return array<string, array{label: string, icon: string}>
     */
    public static function getStartButtons(array $config): array
    {
        $buttons = array_filter([
            'takeCollage' => ['collage', 'takeCollage', 'take_collage'],
            'takePic' => ['picture', 'takePhoto', 'take_picture'],
            'takeCustom' => ['custom', $config['custom']['btn_text'] ?? '', 'take_custom'],
            'takeVideo' => ['video', 'takeVideo', 'take_video'],
        ], static fn (array $button): bool => !empty($config[$button[0]]['enabled']));
        $isOnly = count($buttons) === 1;

        return array_map(static fn (array $button): array => match (true) {
            // With one choice, guests only need to know where to tap. The text of the custom button is kept.
            $isOnly && $button[0] !== 'custom' => ['label' => 'tap_to_start', 'icon' => 'take_picture'],
            default => ['label' => $button[1], 'icon' => $button[2]],
        }, $buttons);
    }

    /**
     * Whether guests see the lock. It opens the staff panel, so there is none without it.
     *
     * @param array<string, mixed> $config
     */
    public static function hasLock(array $config): bool
    {
        return self::isOn($config, 'lock') && StaffAccessService::isEnabled($config['login'] ?? []);
    }

    /**
     * The hidden corner for staff. It is there without the lock in any case, so staff can always open their panel.
     *
     * @param array<string, mixed> $config
     */
    public static function getHiddenCorner(array $config): ?string
    {
        $isNeeded = !self::isOn($config, 'lock') && StaffAccessService::isEnabled($config['login'] ?? []);

        return !empty($config['ui']['admin_shortcut']) || $isNeeded ? $config['ui']['admin_shortcut_position'] ?? 'bottom-right' : null;
    }

    /**
     * The first corner that nothing else uses
     *
     * @param array<string, mixed> $config
     */
    public static function getLockCorner(array $config): string
    {
        $usedCorners = [
            $config['ui']['admin_shortcut'] ? $config['ui']['admin_shortcut_position'] : '',
            $config['logo']['enabled'] ? str_replace('_', '-', $config['logo']['position']) : '',
            $config['start_screen']['qr_visible'] ? str_replace('_', '-', $config['start_screen']['qr_position']) : '',
        ];

        return array_values(array_diff(['bottom-left', 'bottom-right', 'top-left', 'top-right'], $usedCorners))[0];
    }

    /**
     * The section "Start page" of the Booth Screens page.
     *
     * @param array<string, mixed> $config
     * @return array{switches: array<string, bool>, buttons: list<array{label: string, icon: string}>, message: string, hasStaffPanel: bool, hasCamera: bool, corner: string, lockCorner: string}
     */
    public static function describe(array $config): array
    {
        $isBuzzer = !empty($config['button']['force_buzzer']);
        $buttons = array_map(static fn (array $button): array => [
            'label' => LanguageService::getInstance()->translate($button['label']),
            'icon' => $config['icons'][$button['icon']] ?? '',
        ], $isBuzzer ? [] : self::getStartButtons($config));

        return [
            'switches' => array_map(static fn (string $switch): bool => self::isOn($config, $switch), array_combine(array_keys(self::SWITCHES), array_keys(self::SWITCHES))),
            'buttons' => array_values($buttons),
            // Instead of the buttons
            'message' => $isBuzzer ? $config['button']['buzzer_message'] ?? '' : '',
            'hasStaffPanel' => StaffAccessService::isEnabled($config['login'] ?? []),
            'hasCamera' => ($config['preview']['mode'] ?? '') === 'device_cam',
            'corner' => $config['ui']['admin_shortcut_position'] ?? 'bottom-right',
            'lockCorner' => self::getLockCorner($config),
        ];
    }
}
