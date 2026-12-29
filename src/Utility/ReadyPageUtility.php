<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Service\LanguageService;

/**
 * The page before the first photo of a strip that asks guests to get ready and to take props.
 * docs/workflow.md has the rules. api.readyPage in core.js shows the page.
 */
final class ReadyPageUtility
{
    /** Longest text of each setting in the section "collage" */
    public const LIMITS = [
        'ready_title' => 40,
        'ready_text' => 200,
        'ready_button' => 24,
    ];

    /** More lines do not fit on a small screen. */
    public const MAX_LINES = 8;

    /** Less is not enough to take a prop. 0 waits for a tap. */
    public const MIN_SECONDS = 5;

    /** Longest text of picture.cheese_text, the words on the camera while a photo is taken */
    public const CHEESE_LIMIT = 40;

    public static function normalizeSeconds(int $seconds): int
    {
        return $seconds > 0 ? max(self::MIN_SECONDS, $seconds) : $seconds;
    }

    /**
     * The text as it is saved: plain text without spaces at its ends, never longer than the limit. Only the message
     * has line breaks. A text of spaces is empty.
     */
    public static function normalize(string $setting, string $text): string
    {
        return self::clean($text, self::LIMITS[$setting], $setting === 'ready_text');
    }

    public static function normalizeCheese(string $text): string
    {
        return self::clean($text, self::CHEESE_LIMIT, false);
    }

    /** Plain text without spaces at its ends, never longer than the limit */
    public static function clean(string $text, int $limit, bool $hasLines): string
    {
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", mb_scrub($text, 'UTF-8'));
        // Control characters, but not the line breaks
        $text = (string) preg_replace('/(?!\n)\p{Cc}/u', ' ', $text);
        $text = $hasLines ? (string) preg_replace(['/[^\S\n]+\n/u', '/\n{3,}/'], ["\n", "\n\n"], $text) : str_replace("\n", ' ', $text);
        if ($hasLines) {
            $lines = explode("\n", self::trim($text));
            $rest = array_filter(array_splice($lines, self::MAX_LINES), static fn (string $line): bool => $line !== '');
            $text = implode("\n", $lines) . ($rest === [] ? '' : ' ' . implode(' ', $rest));
        }

        return self::trim(mb_substr(self::trim($text), 0, $limit, 'UTF-8'));
    }

    /**
     * The texts that guests see. An empty one is replaced by the default in the language of the booth.
     *
     * @param array<string, mixed> $config
     * @return array{ready_title: string, ready_text: string, ready_button: string}
     */
    public static function getTexts(array $config): array
    {
        $texts = [];
        foreach (array_keys(self::LIMITS) as $setting) {
            $text = $config['collage'][$setting] ?? '';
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
        return !empty($config['collage']['enabled']) && !empty($config['collage']['ready_page'] ?? true) && empty($config['ui']['selfie_mode']);
    }

    /**
     * Changes with everything on the page, so a waiting start page can see that it has to load again.
     *
     * @param array<string, mixed> $config
     */
    public static function getVersion(array $config): string
    {
        return self::isOn($config) ? substr(hash('sha256', implode("\0", [...array_values(self::getTexts($config)), $config['collage']['ready_seconds'] ?? ''])), 0, 8) : '';
    }

    // Also spaces that nobody can see, but not the characters that keep an emoji together
    private static function trim(string $text): string
    {
        return (string) preg_replace('/^[\s\p{Z}\x{200B}\x{2060}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{2060}\x{FEFF}]+$/u', '', $text);
    }
}
