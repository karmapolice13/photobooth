<?php

namespace Photobooth\Utility;

use Photobooth\Service\LanguageService;

/**
 * Finds values of the admin panel that cannot be saved, and explains them to the admin.
 *
 * Settings are named like the fields of the form, for example "picture[rotation]".
 */
final class AdminSettingsCheck
{
    /**
     * Look for text and empty fields where a number is needed.
     *
     * @param array<int|string, mixed> $posted
     * @param array<int|string, mixed> $defaults
     * @return array{string, string}|null The setting and the translation key of the reason
     */
    public static function findNumberProblem(array $posted, array $defaults, string $parent = ''): ?array
    {
        foreach ($posted as $key => $value) {
            $default = $defaults[$key] ?? null;
            $name = $parent === '' ? (string) $key : $parent . '[' . $key . ']';
            if (is_array($default) && is_array($value)) {
                $problem = self::findNumberProblem($value, $default, $name);
                if ($problem !== null) {
                    return $problem;
                }
                continue;
            }
            $isValid = match (true) {
                is_int($default) => is_int($value) || (is_string($value) && preg_match('/\A\s*[+-]?[0-9]+\s*\z/', $value) === 1),
                is_float($default) => is_numeric($value),
                default => true,
            };
            if (!$isValid) {
                return [$name, is_int($default) ? 'settings_check:whole_number' : 'settings_check:number'];
            }
        }

        return null;
    }

    /**
     * Look for a login, PIN login, rental PIN, or staff panel that is turned on and cannot work.
     *
     * A stored setup that already cannot work is left alone, so all other settings can still be saved.
     *
     * @param array<string, mixed> $posted New PINs and passwords are plain text, and empty when they stay the same.
     * @param array<string, mixed> $stored
     * @return array{string, string}|null The setting and the translation key of the reason
     */
    public static function findLoginProblem(array $posted, array $stored): ?array
    {
        $isNew = static fn (string $secret): bool => ($posted[$secret] ?? '') !== '';
        $isStored = static fn (string $secret): bool => ($stored[$secret] ?? '') !== '';
        $exists = static fn (string $secret): bool => $isNew($secret) || $isStored($secret);

        foreach (['pin', 'rental_pin', 'staff_pin'] as $pin) {
            if ($isNew($pin) && (!is_string($posted[$pin]) || preg_match('/\A[0-9]{4}\z/', $posted[$pin]) !== 1)) {
                return ['login[' . $pin . ']', 'settings_check:pin'];
            }
        }

        foreach (['keypad' => 'pin', 'rental_keypad' => 'rental_pin', 'staff_panel' => 'staff_pin'] as $option => $pin) {
            $wasBroken = !empty($stored[$option]) && !$isStored($pin);
            if (!empty($posted[$option]) && !$exists($pin) && !$wasBroken) {
                return ['login[' . $option . ']', 'settings_check:pin'];
            }
        }

        if (!empty($posted['rental_keypad'])) {
            // Two stored PINs cannot be compared, but one of them was new when it was checked.
            $isSame = ($isNew('rental_pin') && AdminKeypad::isValidPin($posted['rental_pin'], $isNew('pin') ? $posted['pin'] : $stored['pin'] ?? null))
                || ($isNew('pin') && !$isNew('rental_pin') && AdminKeypad::isValidPin($posted['pin'], $stored['rental_pin'] ?? null));
            if ($isSame) {
                return ['login[rental_pin]', 'settings_check:rental_pin_same'];
            }
        }

        $wasBroken = !empty($stored['enabled']) && !$isStored('password') && (empty($stored['keypad']) || !$isStored('pin'));
        $canLogIn = $exists('password') || (!empty($posted['keypad']) && $exists('pin'));
        if (!empty($posted['enabled']) && !$canLogIn && !$wasBroken) {
            return ['login[enabled]', 'settings_check:login'];
        }

        return null;
    }

    /**
     * Guests need a strip or a single photo to start. A stored setup without both is left alone, as above.
     *
     * @param array<string, mixed> $new
     * @param array<string, mixed> $stored
     * @return array{string, string}|null The setting and the translation key of the reason
     */
    public static function findStartProblem(array $new, array $stored): ?array
    {
        if (StartPageUtility::canStart($new) || !StartPageUtility::canStart($stored)) {
            return null;
        }

        return [StartPageUtility::isOn($stored, 'strip') ? 'collage[enabled]' : 'picture[enabled]', 'settings_check:start'];
    }

    /**
     * Settings that are turned off while saving, because another setting they need is missing.
     */
    private const NEEDED_SETTINGS = [
        'logo[enabled]' => 'logo[path]',
        'filters[enabled]' => 'picture[keep_original]',
        'picture[take_frame]' => 'picture[frame]',
        'collage[take_frame]' => 'collage[frame]',
        'collage[placeholder]' => 'collage[placeholderposition]',
        'print[print_frame]' => 'print[frame]',
        'textonpicture[enabled]' => 'textonpicture[font]',
        'textoncollage[enabled]' => 'textoncollage[font]',
        'textonprint[enabled]' => 'textonprint[font]',
        'get_request[countdown]' => 'get_request[server]',
        'get_request[processed]' => 'get_request[server]',
    ];

    /**
     * Explain which settings the admin turned on and the booth turned off again.
     *
     * @param array<int|string, mixed> $posted
     * @param array<int|string, mixed> $saved
     * @return list<string>
     */
    public static function describeTurnedOff(array $posted, array $saved): array
    {
        $languageService = LanguageService::getInstance();
        $isOn = static function (array $config, string $name): bool {
            [$section, $key] = explode('[', rtrim($name, ']'));
            $value = $config[$section][$key] ?? false;

            return !in_array($value, [false, 'false', 'off', ''], true);
        };

        $messages = [];
        foreach (self::NEEDED_SETTINGS as $name => $needed) {
            if ($isOn($posted, $name) && !$isOn($saved, $name)) {
                $reason = $name === 'logo[enabled]' ? 'settings_check:logo_turned_off' : 'settings_check:turned_off';
                $messages[] = self::getLabel($name) . "\n" . sprintf($languageService->translate($reason), self::getLabel($needed));
            }
        }

        return $messages;
    }

    /**
     * Message for the admin with the name of the setting as shown in the admin panel.
     */
    public static function describe(string $name, string $reason): string
    {
        $languageService = LanguageService::getInstance();

        return self::getLabel($name) . "\n" . $languageService->translate($reason) . "\n\n" . $languageService->translate('settings_check:not_saved');
    }

    private static function getLabel(string $name): string
    {
        $languageService = LanguageService::getInstance();
        foreach (require dirname(__DIR__, 2) . '/lib/configsetup.inc.php' as $section => $fields) {
            foreach ($fields as $key => $field) {
                if (is_array($field) && ($field['name'] ?? '') === $name) {
                    return $languageService->translate($section) . ' > ' . $languageService->translate($section . ':' . $key);
                }
            }
        }

        return $name;
    }

    /**
     * Turn a path of the configuration schema, such as "photobooth.picture.rotation", into the name of the setting.
     */
    public static function nameFromPath(string $path): string
    {
        $parts = explode('.', $path);
        array_shift($parts);
        $section = (string) array_shift($parts);

        return $section . ($parts === [] ? '' : '[' . implode('][', $parts) . ']');
    }
}
