<?php

namespace Photobooth\Service;

use Photobooth\Utility\AdminKeypad;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ProtectedJsonFile;

/**
 * Opens the staff panel with a PIN. It never gives access to the admin panel.
 */
final class StaffAccessService
{
    private const SESSION_KEY = 'staff_until';
    private const SESSION_SECONDS = 600;
    private const MAX_ATTEMPTS = 10;
    private const ATTEMPT_WINDOW = 300;

    private readonly string $attemptsFile;

    /**
     * @param array<string, mixed> $login
     */
    public function __construct(private readonly array $login, ?string $attemptsFile = null)
    {
        $this->attemptsFile = $attemptsFile ?? PathUtility::getAbsolutePath('var/run/staff_attempts.php');
    }

    /**
     * @param array<string, mixed> $login
     */
    public static function isEnabled(array $login): bool
    {
        return !empty($login['staff_panel']) && ($login['staff_pin'] ?? '') !== '';
    }

    /**
     * The PINs that end the print lock on the start page. Without a rental or staff PIN, it needs none.
     *
     * @param array<string, mixed> $login
     * @return list<string>
     */
    public static function getPrintPins(array $login): array
    {
        $pins = array_filter([
            (string) ($login['rental_pin'] ?? ''),
            self::isEnabled($login) ? (string) $login['staff_pin'] : '',
        ], static fn (string $pin): bool => $pin !== '');
        $adminPin = (string) ($login['pin'] ?? '');

        return array_values($pins === [] || $adminPin === '' ? $pins : [...$pins, $adminPin]);
    }

    /**
     * @throws \DomainException With the HTTP status as its code
     */
    public function unlock(string $pin, string $client): void
    {
        if (!self::isEnabled($this->login)) {
            throw new \DomainException('staff_panel_disabled', 404);
        }

        $error = null;
        // Attempts are checked and counted under one lock, so parallel requests cannot get extra tries.
        (new ProtectedJsonFile($this->attemptsFile))->update(function (array $attempts) use ($pin, $client, &$error): array {
            $now = time();
            $attempts = array_filter($attempts, static fn (array $entry): bool => $entry['expires'] > $now && $entry['expires'] <= $now + self::ATTEMPT_WINDOW);
            $entry = $attempts[$client] ?? ['count' => 0, 'expires' => $now + self::ATTEMPT_WINDOW];
            if ($entry['count'] >= self::MAX_ATTEMPTS) {
                $error = new \DomainException('print_unlock_pin_throttled', 429);
            } elseif ($this->isValidPin($pin)) {
                unset($attempts[$client]);
            } else {
                $entry['count']++;
                $attempts[$client] = $entry;
                $error = new \DomainException('print_unlock_pin_invalid', 403);
            }

            return $attempts;
        });
        if ($error !== null) {
            throw $error;
        }
        $_SESSION[self::SESSION_KEY] = time() + self::SESSION_SECONDS;
    }

    /**
     * Tell whether the panel is open, and keep it open for as long as it is used.
     */
    public function isUnlocked(): bool
    {
        if (!self::isEnabled($this->login) || ($_SESSION[self::SESSION_KEY] ?? 0) <= time()) {
            unset($_SESSION[self::SESSION_KEY]);

            return false;
        }
        $_SESSION[self::SESSION_KEY] = time() + self::SESSION_SECONDS;

        return true;
    }

    public function lock(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    private function isValidPin(string $pin): bool
    {
        return preg_match('/\A[0-9]{4}\z/', $pin) === 1
            && (AdminKeypad::isValidPin($pin, $this->login['staff_pin'])
                || (!empty($this->login['enabled']) && !empty($this->login['keypad']) && AdminKeypad::isValidPin($pin, $this->login['pin'] ?? null)));
    }
}
