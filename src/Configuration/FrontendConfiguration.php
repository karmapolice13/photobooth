<?php

namespace Photobooth\Configuration;

use Photobooth\Service\StaffAccessService;
use Photobooth\Utility\QrLinkUtility;

/**
 * Settings that api/settings.php sends to every browser, without a login.
 *
 * Only listed settings are sent, so a new setting stays private until it is added here.
 */
final class FrontendConfiguration
{
    private const PUBLIC_SECTIONS = [
        'background',
        'button',
        'cash',
        'collage',
        'colors',
        'custom',
        'delete',
        'dev',
        'download',
        'event',
        'filters',
        'fonts',
        'gallery',
        'get_request',
        'icons',
        'logo',
        'picture',
        'preview',
        'pswp',
        'qr',
        'reload',
        'remotebuzzer',
        'screensaver',
        'slideshow',
        'sound',
        'start_screen',
        'textoncollage',
        'theme',
        'ui',
        'video',
    ];

    private const PUBLIC_SETTINGS = [
        'print' => [
            'from_result',
            'from_gallery',
            'auto',
            'auto_delay',
            'time',
            'max_multi',
            'limit',
            'session_limit',
            'page_size',
            'thanks_seconds',
            'locking_msg',
            'limit_msg',
            'unlock_notice',
            'key',
        ],
        'webserver' => ['ssid', 'wifi_qr'],
    ];

    // The browser only needs to know whether these commands exist.
    private const COMMAND_FLAGS = ['preview', 'preview_kill', 'pre_photo', 'post_photo'];

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public static function create(array $config): array
    {
        $public = array_intersect_key($config, array_flip(self::PUBLIC_SECTIONS));
        unset($public['ui']['custom_css']);
        // Only the device cam delivers photos to the browser. The setting is kept while another preview is chosen.
        if (isset($public['preview']['camTakesPic'])) {
            $public['preview']['camTakesPic'] = $public['preview']['camTakesPic'] && ($public['preview']['mode'] ?? '') === 'device_cam';
        }

        foreach (self::PUBLIC_SETTINGS as $section => $settings) {
            $public[$section] = array_intersect_key($config[$section] ?? [], array_flip($settings));
        }

        $public['qr']['local_only'] = QrLinkUtility::isLocalOnly(QrLinkUtility::forPhoto($config, 'photo.jpg'));
        $public['print']['unlock_requires_pin'] = StaffAccessService::getPrintPins($config['login'] ?? []) !== [];
        if (!empty($config['cash']['enabled'])) {
            // As in api/print.php
            $maxCopies = (int) ($config['print']['max_multi'] ?? 1);
            $public['cash']['max_copies'] = ($config['print']['method'] ?? '') === 'browser' ? max($maxCopies, $config['cash']['max_prints']) : $maxCopies;
        }
        $public['staff_panel'] = StaffAccessService::isEnabled($config['login'] ?? []);
        foreach (self::COMMAND_FLAGS as $command) {
            $public['commands'][$command] = trim((string)($config['commands'][$command] ?? '')) !== '';
        }

        return $public;
    }
}
