<?php

namespace Photobooth\Utility;

class ThemeUtility
{
    public static function getEventId(array $config): string
    {
        $name = trim((string)($config['theme']['current'] ?? ''));
        if ($name === '') {
            $name = ($config['start_screen']['title'] ?? '') . ' ' . ($config['start_screen']['subtitle'] ?? '');
        }

        return SlugUtility::create('event ' . $name);
    }

    /**
     * The booth itself only uses Font Awesome. Settings (icons, texts with HTML, own CSS) and private files can use
     * Material Icons, with the names "material-icons" and "Material Icons" or the short names like "mi mi-face".
     *
     * @param array<string,mixed> $config
     */
    public static function usesMaterialIcons(array $config): bool
    {
        $texts = [];
        array_walk_recursive($config, static function (mixed $value) use (&$texts): void {
            if (is_string($value)) {
                $texts[] = $value;
            }
        });
        foreach (['private/overrides.css', 'private/components/stage.start.php', 'private/sass/_custom.scss'] as $file) {
            $path = PathUtility::getAbsolutePath($file);
            if (is_file($path)) {
                $texts[] = (string) file_get_contents($path);
            }
        }

        return preg_grep('/material[- ]icons|(?<![\w-])mi-\w/i', $texts) !== [];
    }

    /**
     * True if guests get 2x6 inch photo strips, one or two of them on a sheet. Every strip design
     * does, and it replaces the layout.
     *
     * @param array<string,mixed> $config
     */
    public static function isStripLayout(array $config, bool $hasStripDesigns = false): bool
    {
        if ($hasStripDesigns) {
            return true;
        }
        $layout = $config['collage']['layout'] ?? '';
        $layout = $layout instanceof \BackedEnum ? (string) $layout->value : (string) $layout;

        return empty($config['collage']['allow_selection']) && preg_match('/^(1x4|2x4|2x3)/', $layout) === 1;
    }

    public static function renderCustomUserStyle(array $config): string
    {
        $backgroundDefault = $config['background']['defaults'] ?? '';

        $backgroundDefaultCss = self::buildBackgroundCssValue($backgroundDefault);

        $properties = [
            '--ui-scale' => $config['ui']['scale'] ? $config['ui']['scale'] . '%' : '__UNSET__',
            '--primary-color' => $config['colors']['primary'] ?? '__UNSET__',
            '--primary-light-color' => $config['colors']['primary_light'] ?? '__UNSET__',
            '--secondary-color' => $config['colors']['secondary'] ?? '__UNSET__',
            '--highlight-color' => $config['colors']['highlight'] ?? '__UNSET__',
            '--secondary-font-color' => $config['colors']['font_secondary'] ?? '__UNSET__',
            '--background-countdown-color' => $config['colors']['background_countdown'] ?? '__UNSET__',
            '--cheese-color' => $config['colors']['cheese'] ?? '__UNSET__',
            '--panel-color' => $config['colors']['panel'] ?? '__UNSET__',
            '--border-color' => $config['colors']['border'] ?? '__UNSET__',
            '--box-color' => $config['colors']['box'] ?? '__UNSET__',
            '--gallery-button-color' => $config['colors']['gallery_button'] ?? '__UNSET__',
            '--background-default' => $backgroundDefaultCss,
            '--background-preview' => $config['preview']['url'] ?? '__UNSET__',
            '--preview-rotation' => $config['preview']['rotation'] ?? '__UNSET__',
            '--ui-scale-result' => $config['ui']['scale_resultImage'] ? $config['ui']['scale_resultImage'] . '%' : '__UNSET__',
        ];

        $fontCss = '';

        $loadedFontUrls = [];

        $appendFontFace = static function (string $family, string $path) use (&$fontCss, &$loadedFontUrls): string {
            $url = PathUtility::getPublicPath($path);

            // Avoid emitting duplicate @font-face rules when the same font file is used in multiple slots.
            if (!isset($loadedFontUrls[$url])) {
                $loadedFontUrls[$url] = $family;
                $fontCss              .= "@font-face {font-family:'{$family}';src:url('{$url}') format('truetype');font-display:swap;}\n";
            }

            return $loadedFontUrls[$url];
        };

        // Default font
        if (!empty($config['fonts']['default'])) {
            $fontFamily                          = $appendFontFace('DefaultFont', $config['fonts']['default']);
            $properties['--font-family-default'] = $fontFamily;
        }
        if (!empty($config['fonts']['default_color'])) {
            $properties['--font-color'] = $config['fonts']['default_color'];
        }
        $properties['--font-weight'] = !empty($config['fonts']['default_bold']) ? '700' : '400';
        $properties['--font-style']  = !empty($config['fonts']['default_italic']) ? 'italic' : 'normal';

        // Start screen font
        if (!empty($config['fonts']['start_screen_title'])) {
            $fontFamily                             = $appendFontFace('StartScreenFont', $config['fonts']['start_screen_title']);
            $properties['--font-family-start-text'] = $fontFamily;
        }
        $properties['--start-text-color']  = $config['fonts']['start_screen_title_color'] ?? '__UNSET__';
        $properties['--start-text-weight'] = !empty($config['fonts']['start_screen_title_bold']) ? '700' : '400';
        $properties['--start-text-style']  = !empty($config['fonts']['start_screen_title_italic']) ? 'italic' : 'normal';

        // Event font
        if (!empty($config['fonts']['event_text'])) {
            $fontFamily                             = $appendFontFace('EventFont', $config['fonts']['event_text']);
            $properties['--font-family-event-text'] = $fontFamily;
        }
        $properties['--event-text-color']  = $config['fonts']['event_text_color'] ?? '__UNSET__';
        $properties['--event-text-weight'] = !empty($config['fonts']['event_text_bold']) ? '700' : '400';
        $properties['--event-text-style']  = !empty($config['fonts']['event_text_italic']) ? 'italic' : 'normal';

        // Countdown font
        if (!empty($config['fonts']['countdown_text'])) {
            $fontFamily                            = $appendFontFace('CountdownFont', $config['fonts']['countdown_text']);
            $properties['--font-family-countdown'] = $fontFamily;
        }
        $properties['--countdown-font-weight'] = !empty($config['fonts']['countdown_text_bold']) ? '700' : '400';
        $properties['--countdown-font-style']  = !empty($config['fonts']['countdown_text_italic']) ? 'italic' : 'normal';
        $properties['--countdown-font-color']  = $config['fonts']['countdown_text_color'] ?? '__UNSET__';

        // Gallery title font
        if (!empty($config['fonts']['gallery_title'])) {
            $fontFamily                                = $appendFontFace('GalleryFont', $config['fonts']['gallery_title']);
            $properties['--font-family-gallery-title'] = $fontFamily;
        }
        $properties['--gallery-title-color']  = $config['fonts']['gallery_title_color'] ?? '__UNSET__';
        $properties['--gallery-title-weight'] = !empty($config['fonts']['gallery_title_bold']) ? '700' : '400';
        $properties['--gallery-title-style']  = !empty($config['fonts']['gallery_title_italic']) ? 'italic' : 'normal';

        // Screensaver font
        if (!empty($config['fonts']['screensaver_text'])) {
            $fontFamily                                   = $appendFontFace('ScreensaverFont', $config['fonts']['screensaver_text']);
            $properties['--font-family-screensaver-text'] = $fontFamily;
        }
        $properties['--screensaver-text-color'] = $config['fonts']['screensaver_text_color'] ?? '__UNSET__';
        $properties['--screensaver-text-weight'] = !empty($config['fonts']['screensaver_text_bold']) ? '700' : '400';
        $properties['--screensaver-text-style']  = !empty($config['fonts']['screensaver_text_italic']) ? 'italic' : 'normal';

        // Font variables (button)
        if (!empty($config['fonts']['button_font'])) {
            $fontFamily                         = $appendFontFace('ButtonFont', $config['fonts']['button_font']);
            $properties['--font-family-button'] = $fontFamily;
        }
        $properties['--button-font-color']  = $config['fonts']['button_font_color'] ?? '__UNSET__';
        $properties['--button-font-weight'] = !empty($config['fonts']['button_font_bold']) ? '700' : '400';
        $properties['--button-font-style']  = !empty($config['fonts']['button_font_italic']) ? 'italic' : 'normal';

        // Font variables (buzzer message)
        if (!empty($config['fonts']['button_buzzer_message_font'])) {
            $fontFamily                                        = $appendFontFace('BuzzerMessageFont', $config['fonts']['button_buzzer_message_font']);
            $properties['--font-family-button_buzzer_message'] = $fontFamily;
        }
        $properties['--buzzer-message-font-color']  = $config['fonts']['button_buzzer_message_font_color'] ?? '__UNSET__';
        $properties['--buzzer-message-font-weight'] = !empty($config['fonts']['button_buzzer_message_font_bold']) ? '700' : '400';
        $properties['--buzzer-message-font-style']  = !empty($config['fonts']['button_buzzer_message_font_italic']) ? 'italic' : 'normal';

        $output = '';
        $output .= '<style>' . PHP_EOL;
        if ($fontCss !== '') {
            $output .= $fontCss;
        }
        $output .= ':root {' . PHP_EOL;
        foreach ($properties as $key => $value) {
            $value = trim($value);
            if ($value === '__UNSET__' || $value === '') {
                continue;
            }
            $output .= '  ' . $key . ': ' . $value . ';' . PHP_EOL;
        }
        $output .= '}' . PHP_EOL;
        $output .= '</style>' . PHP_EOL;

        return $output;
    }

    protected static function buildBackgroundCssValue(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '__UNSET__';
        }

        // Keep already wrapped values for backwards compatibility
        if (str_starts_with($value, 'url(')) {
            return $value;
        }

        // Build a full public URL from a relative or absolute path
        $publicPath = PathUtility::getPublicPath($value);

        return 'url(' . $publicPath . ')';
    }
}
