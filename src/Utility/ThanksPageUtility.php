<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Service\LanguageService;

/**
 * The page that thanks guests after their print.
 * docs/workflow.md has the rules. api.thanksPage in core.js shows the page.
 */
final class ThanksPageUtility
{
    /** Longest text of each setting in the section "print" */
    public const LIMITS = [
        'thanks_title' => 40,
        'thanks_text' => 200,
    ];

    /** The text as it is saved, see ReadyPageUtility::clean() */
    public static function normalize(string $setting, string $text): string
    {
        return ReadyPageUtility::clean($text, self::LIMITS[$setting], $setting === 'thanks_text');
    }

    /**
     * The texts that guests see. An empty one is replaced by the default in the language of the booth.
     *
     * @param array<string, mixed> $config
     * @return array{thanks_title: string, thanks_text: string}
     */
    public static function getTexts(array $config): array
    {
        $texts = [];
        foreach (array_keys(self::LIMITS) as $setting) {
            $text = $config['print'][$setting] ?? '';
            $text = self::normalize($setting, is_scalar($text) ? (string) $text : '');
            $texts[$setting] = $text !== '' ? $text : self::getDefault($setting);
        }

        return $texts;
    }

    public static function getDefault(string $setting): string
    {
        return LanguageService::getInstance()->translate($setting . '_default');
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function isOn(array $config): bool
    {
        return !empty($config['print']['thanks_page'] ?? true)
            && (!empty($config['print']['from_result']) || !empty($config['print']['auto']))
            && empty($config['ui']['selfie_mode']);
    }

    /**
     * Changes with everything on the page, so a waiting start page can see that it has to load again.
     *
     * @param array<string, mixed> $config
     */
    public static function getVersion(array $config): string
    {
        return self::isOn($config) ? substr(hash('sha256', implode("\0", [...array_values(self::getTexts($config)), $config['print']['thanks_seconds'] ?? ''])), 0, 8) : '';
    }
}
