<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Service\SeasonLookService;

/**
 * The animation menu: what staff can choose for each moment of a visit. docs/workflow.md has the rules.
 *
 * The settings are ui.motion_<moment>. The server writes them as data-motion-<moment> on <html>, and
 * assets/sass/motion/_choices.scss draws them. ui.animations turns all of them off.
 */
final class MotionUtility
{
    /** The names in the section ui of the configuration start with this. */
    public const PREFIX = 'motion_';

    /** Every moment with its values. The first one is the default. */
    public const VALUES = [
        'start' => ['fade', 'rise', 'zoom', 'none'],
        'button' => ['glow', 'pulse', 'bounce', 'shine', 'none'],
        'scene' => ['screen', 'snow', 'stars', 'confetti', 'bubbles', 'hearts', 'petals', 'none'],
        'cards' => ['rise', 'fade', 'slide', 'flip', 'none'],
        'countdown' => ['pop', 'fade', 'drop', 'flip', 'none'],
        'photo' => ['flash', 'frame', 'circle', 'none'],
        'filmstrip' => ['glide', 'pop', 'none'],
        'strip' => ['slide', 'develop', 'unroll', 'none'],
    ];

    /** A set fills in every moment at once. "calm" has the defaults. */
    public const SETS = [
        'calm' => ['start' => 'fade', 'button' => 'glow', 'scene' => 'screen', 'cards' => 'rise', 'countdown' => 'pop', 'photo' => 'flash', 'filmstrip' => 'glide', 'strip' => 'slide'],
        'playful' => ['start' => 'zoom', 'button' => 'bounce', 'scene' => 'confetti', 'cards' => 'flip', 'countdown' => 'drop', 'photo' => 'circle', 'filmstrip' => 'pop', 'strip' => 'unroll'],
        'elegant' => ['start' => 'rise', 'button' => 'shine', 'scene' => 'stars', 'cards' => 'fade', 'countdown' => 'fade', 'photo' => 'frame', 'filmstrip' => 'glide', 'strip' => 'develop'],
        'simple' => ['start' => 'fade', 'button' => 'none', 'scene' => 'none', 'cards' => 'fade', 'countdown' => 'fade', 'photo' => 'flash', 'filmstrip' => 'none', 'strip' => 'none'],
    ];

    /**
     * What staff chose. A value that is not known counts as the default.
     *
     * @param array<string, mixed> $config
     * @return array<string, string> By moment
     */
    public static function getChoices(array $config): array
    {
        $choices = [];
        foreach (self::VALUES as $moment => $values) {
            $value = $config['ui'][self::PREFIX . $moment] ?? null;
            $choices[$moment] = in_array($value, $values, true) ? $value : $values[0];
        }

        return $choices;
    }

    /**
     * What guests see. Nothing moves over the camera picture if it is behind the start page.
     *
     * @param array<string, mixed> $config
     * @return array<string, string> By moment
     */
    public static function getActive(array $config): array
    {
        return array_replace(self::getChoices($config), SeasonLookService::isCameraBehind($config) ? ['scene' => 'none'] : []);
    }

    /**
     * True for a setting of the menu with one of its values.
     */
    public static function isValue(string $setting, mixed $value): bool
    {
        return str_starts_with($setting, self::PREFIX)
            && in_array($value, self::VALUES[substr($setting, strlen(self::PREFIX))] ?? [], true);
    }

    /**
     * The settings of a set, or null for an unknown one.
     *
     * @return array<string, string>|null By name in the section ui
     */
    public static function getSetSettings(string $set): ?array
    {
        $settings = [];
        foreach (self::SETS[$set] ?? [] as $moment => $value) {
            $settings[self::PREFIX . $moment] = $value;
        }

        return $settings === [] ? null : $settings;
    }
}
