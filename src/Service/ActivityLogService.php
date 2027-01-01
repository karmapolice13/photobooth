<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Utility\CsvFile;

/**
 * Who changed what on the booth, and when guest photos were deleted or copied. For the Activity Log page.
 *
 * data/activity has one file for each month, with one JSON line for each entry. An update of the booth moves this
 * folder to the new version, and Backup Booth copies it.
 *
 * An entry only has what clean() lets through: numbers, IDs, and names of settings. Never add values of settings,
 * PINs, names of guests or photos, or addresses.
 *
 * @phpstan-type Entry array{at: string, action: string, by: string, count?: int, event?: string, design?: string, settings?: list<string>, what?: list<string>}
 */
final class ActivityLogService
{
    public const ADMIN_LOGIN = 'admin_login';
    public const RENTAL_LOGIN = 'rental_login';
    public const WRONG_LOGIN = 'wrong_login';
    public const STAFF_UNLOCKED = 'staff_unlocked';
    public const WRONG_PIN = 'wrong_pin';
    public const PRINT_UNLOCKED = 'print_unlocked';
    public const PRINT_COUNT_RESET = 'print_count_reset';
    public const SETTINGS_SAVED = 'settings_saved';
    public const BOOTH_RESET = 'booth_reset';
    public const DOWNLOAD_ON = 'download_on';
    public const DOWNLOAD_OFF = 'download_off';
    public const DOWNLOAD_SAVED = 'download_saved';
    public const DOWNLOAD_FORGOTTEN = 'download_forgotten';
    public const PHOTO_DELETED = 'photo_deleted';
    public const CLEANUP_DELETED = 'cleanup_deleted';
    public const CLEANUP_ON = 'cleanup_on';
    public const CLEANUP_OFF = 'cleanup_off';
    public const CLEANUP_DAYS = 'cleanup_days';
    public const USB_COPIED = 'usb_copied';
    public const BACKUP_ON = 'backup_on';
    public const BACKUP_OFF = 'backup_off';
    public const BACKUP_DONE = 'backup_done';
    public const EVENT_CREATED = 'event_created';
    public const EVENT_CHANGED = 'event_changed';
    public const EVENT_STARTED = 'event_started';
    public const EVENT_ENDED = 'event_ended';
    public const EVENT_DELETED = 'event_deleted';
    public const EVENT_PHOTOS_DELETED = 'event_photos_deleted';
    public const DESIGN_SAVED = 'design_saved';
    public const DESIGN_DELETED = 'design_deleted';
    public const FOLDERS_SAVED = 'folders_saved';
    public const SCREEN_SAVED = 'screen_saved';
    public const SCREEN_DELETED = 'screen_deleted';
    public const SUMMARY_DELETED = 'summary_deleted';
    public const CASH_GIVEN = 'cash_given';
    public const CASH_CLEARED = 'cash_cleared';
    public const CASH_EMPTIED = 'cash_emptied';

    public const KINDS = ['login', 'settings', 'photos', 'events', 'designs', 'print', 'cash'];

    private const ACTIONS = [
        self::ADMIN_LOGIN => 'login',
        self::RENTAL_LOGIN => 'login',
        self::WRONG_LOGIN => 'login',
        self::STAFF_UNLOCKED => 'login',
        self::WRONG_PIN => 'login',
        self::PRINT_UNLOCKED => 'print',
        self::PRINT_COUNT_RESET => 'print',
        self::SETTINGS_SAVED => 'settings',
        self::BOOTH_RESET => 'settings',
        self::DOWNLOAD_ON => 'settings',
        self::DOWNLOAD_OFF => 'settings',
        self::DOWNLOAD_SAVED => 'settings',
        self::DOWNLOAD_FORGOTTEN => 'settings',
        self::PHOTO_DELETED => 'photos',
        self::CLEANUP_DELETED => 'photos',
        self::CLEANUP_ON => 'photos',
        self::CLEANUP_OFF => 'photos',
        self::CLEANUP_DAYS => 'photos',
        self::USB_COPIED => 'photos',
        self::BACKUP_ON => 'photos',
        self::BACKUP_OFF => 'photos',
        self::BACKUP_DONE => 'photos',
        self::EVENT_CREATED => 'events',
        self::EVENT_CHANGED => 'events',
        self::EVENT_STARTED => 'events',
        self::EVENT_ENDED => 'events',
        self::EVENT_DELETED => 'events',
        self::EVENT_PHOTOS_DELETED => 'photos',
        self::DESIGN_SAVED => 'designs',
        self::DESIGN_DELETED => 'designs',
        self::FOLDERS_SAVED => 'designs',
        self::SCREEN_SAVED => 'designs',
        self::SCREEN_DELETED => 'designs',
        self::SUMMARY_DELETED => 'settings',
        self::CASH_GIVEN => 'cash',
        self::CASH_CLEARED => 'cash',
        self::CASH_EMPTIED => 'cash',
    ];
    /** Several within a minute become one entry with a count. Everyone at the booth can cause them. */
    private const JOINED = [self::WRONG_LOGIN, self::WRONG_PIN, self::PHOTO_DELETED];
    private const JOINED_SECONDS = 60;

    public const ADMIN = 'admin';
    public const STAFF = 'staff';
    /** The booth itself, without anybody asking for it */
    public const BOOTH = 'booth';
    /** Somebody without a login, for example a guest */
    public const UNKNOWN = 'unknown';

    /** With whole months, the entries stay a little longer. */
    private const MONTHS = 24;
    /** Full at the half for entries that everyone can cause, so nobody can use up the space for the others. */
    private const MAX_BYTES = 2_000_000;
    private const MAX_SETTINGS = 60;
    /** The first line ends the script, so a direct request returns nothing on any web server. */
    private const GUARD = "<?php exit; ?>\n";
    private const LAST_BYTES = 8192;

    /**
     * Never throws, and never waits for long. No request may fail or get slow because of this log.
     *
     * @param array<string, mixed> $details "count", "event", "design", "settings", and "what", see clean()
     * @param string|null $by One of the constants above, or null for the login of this request
     */
    public static function add(string $action, array $details = [], ?string $by = null): void
    {
        try {
            if (!isset(self::ACTIONS[$action])) {
                throw new \LogicException('Unknown action.');
            }
            self::append(['at' => date('c'), 'action' => $action, 'by' => $by ?? self::getUser()] + self::clean($details));
        } catch (\Throwable $e) {
            try {
                LoggerService::getInstance()->getLogger('main')->error('An entry of the activity log was lost.', ['action' => $action, 'error' => $e->getMessage()]);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Adds the names of the settings that are different now. Never throws.
     *
     * @param array<string, mixed> $new
     * @param array<string, mixed> ...$old More than one if the old value can have several forms. The form of the admin
     *                                     panel sends the defaults for empty values, which is no change.
     */
    public static function addSettings(array $new, array ...$old): void
    {
        $names = [];
        foreach ($new as $section => $values) {
            // This has its own entries.
            if ($section === 'cleanup' || !is_array($values)) {
                continue;
            }
            foreach ($values as $name => $value) {
                // The same value can have another type in the form.
                $normalize = static fn (mixed $value): mixed => is_int($value) ? (float) $value : $value ?? '';
                $isOld = static fn (array $config): bool => $normalize($config[$section][$name] ?? null) === $normalize($value);
                if (!array_any($old, $isOld)) {
                    $names[] = $section . '.' . $name;
                }
            }
        }
        if ($names !== []) {
            self::add(self::SETTINGS_SAVED, ['settings' => $names]);
        }
    }

    /**
     * @return list<string> Months with a file and this month, the newest first
     */
    public static function getMonths(): array
    {
        $months = array_map(static fn (string $file): string => basename($file, '.php'), self::findFiles());
        $months = array_unique([...$months, date('Y-m')]);
        rsort($months);

        return $months;
    }

    /**
     * The entries of a month in plain words, the newest first. "broken" lines cannot be read, for example after a power cut.
     *
     * @return array{entries: list<array{at: string, kind: string, by: string, text: string}>, broken: int}
     */
    public static function getMonth(string $month): array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month) !== 1) {
            throw new \InvalidArgumentException('Invalid month.');
        }
        $path = self::getPath($month);
        $content = '';
        if (is_file($path)) {
            $handle = @fopen($path, 'rb');
            if ($handle === false || !flock($handle, LOCK_SH)) {
                throw new \RuntimeException('Failed to read the activity log.');
            }
            $content = (string) stream_get_contents($handle);
            fclose($handle);
        }

        $labels = str_contains($content, '"settings"') ? self::getSettingLabels() : [];
        $result = ['entries' => [], 'broken' => 0];
        foreach (explode("\n", str_replace(self::GUARD, '', $content)) as $line) {
            $entry = self::parse($line);
            if ($entry !== null) {
                $result['entries'][] = [
                    'at' => $entry['at'],
                    'kind' => self::ACTIONS[$entry['action']] ?? '',
                    'by' => $entry['by'],
                    'text' => self::describe($entry, $labels),
                ];
            } elseif (trim($line) !== '') {
                $result['broken']++;
            }
        }
        $result['entries'] = array_reverse($result['entries']);

        return $result;
    }

    public static function toCsv(string $month): string
    {
        $translate = LanguageService::getInstance()->translate(...);
        $rows = [array_map(static fn (string $key): string => $translate('activity:' . $key), ['time', 'by', 'group', 'what'])];
        foreach (self::getMonth($month)['entries'] as $entry) {
            $rows[] = [
                str_replace('T', ' ', substr($entry['at'], 0, 19)),
                CsvFile::toCell($translate('activity:by_' . $entry['by'])),
                $entry['kind'] === '' ? '' : CsvFile::toCell($translate('activity:kind_' . $entry['kind'])),
                CsvFile::toCell($entry['text']),
            ];
        }

        return CsvFile::create($rows);
    }

    /**
     * Removes months that are too old. Never throws. For a request that nobody waits for.
     */
    public static function removeOld(): void
    {
        try {
            $files = self::findFiles();
            $oldest = (new \DateTimeImmutable('first day of this month'))->modify('-' . self::MONTHS . ' months')->format('Y-m');
            // So many files always stay. So a clock that jumped years ahead cannot empty the log.
            foreach (array_slice($files, 0, max(0, count($files) - self::MONTHS - 1)) as $file) {
                if (basename($file, '.php') < $oldest) {
                    @unlink($file);
                }
            }
        } catch (\Throwable) {
        }
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function append(array $entry): void
    {
        $path = self::getPath(date('Y-m'));
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Failed to create the folder.');
        }
        // Second layer for Apache. The files protect themselves.
        if (!is_file($directory . '/.htaccess')) {
            @file_put_contents($directory . '/.htaccess', "Require all denied\n");
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new \RuntimeException('Failed to open the file.');
        }
        try {
            for ($try = 0; !flock($handle, LOCK_EX | LOCK_NB); $try++) {
                if ($try === 20) {
                    throw new \RuntimeException('The file is in use.');
                }
                usleep(5000);
            }
            self::writeEntry($handle, $entry);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @param array<string, mixed> $entry
     */
    private static function writeEntry($handle, array $entry): void
    {
        if (fread($handle, strlen(self::GUARD)) !== self::GUARD) {
            // New, or damaged by a power cut. Then this costs the first line.
            rewind($handle);
            self::write($handle, self::GUARD);
        }
        $size = fstat($handle)['size'] ?? 0;
        fseek($handle, max(0, $size - self::LAST_BYTES));
        $end = (string) stream_get_contents($handle);
        $isJoined = in_array($entry['action'], self::JOINED, true);

        if ($isJoined && str_ends_with($end, "\n")) {
            $line = substr($end, (int) strrpos("\n" . substr($end, 0, -1), "\n"));
            $last = self::parse($line);
            $age = time() - (int) strtotime($last['at'] ?? '');
            if ($last !== null && [$last['action'], $last['by']] === [$entry['action'], $entry['by']] && $age >= 0 && $age < self::JOINED_SECONDS) {
                $last['count'] = ($last['count'] ?? 1) + ($entry['count'] ?? 1);
                fseek($handle, $size - strlen($line));
                // Never shorter than before, because the count only grows.
                self::write($handle, self::encode($last));

                return;
            }
        }
        if ($size >= self::MAX_BYTES / ($isJoined ? 2 : 1)) {
            throw new \RuntimeException('The file of this month is full.');
        }
        fseek($handle, 0, SEEK_END);
        self::write($handle, ($end === '' || str_ends_with($end, "\n") ? '' : "\n") . self::encode($entry));
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function encode(array $entry): string
    {
        return json_encode($entry, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * @param resource $handle
     */
    private static function write($handle, string $content): void
    {
        if (@fwrite($handle, $content) !== strlen($content)) {
            throw new \RuntimeException('Failed to write.');
        }
    }

    /**
     * @return Entry|null
     */
    private static function parse(string $line): ?array
    {
        $entry = json_decode($line, true);
        if (
            !is_array($entry)
            || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/D', is_string($entry['at'] ?? null) ? $entry['at'] : '') !== 1
            || !is_string($entry['action'] ?? null)
            || !in_array($entry['by'] ?? null, [self::ADMIN, self::STAFF, self::BOOTH, self::UNKNOWN], true)
        ) {
            return null;
        }

        return ['at' => $entry['at'], 'action' => $entry['action'], 'by' => $entry['by']] + self::clean($entry);
    }

    /**
     * Only these details, and only in this form. So no text from a guest or a secret can get into the log.
     *
     * @param array<string, mixed> $details
     * @return array{count?: int, event?: string, design?: string, settings?: list<string>, what?: list<string>}
     */
    private static function clean(array $details): array
    {
        $result = [];
        if (is_int($details['count'] ?? null) && $details['count'] >= 0) {
            $result['count'] = $details['count'];
        }
        foreach (['event' => '/^[0-9a-f]{8}$/D', 'design' => '/^[a-z0-9-]{1,40}$/D'] as $name => $pattern) {
            if (is_string($details[$name] ?? null) && preg_match($pattern, $details[$name]) === 1) {
                $result[$name] = $details[$name];
            }
        }
        foreach (['settings' => '/^\w{1,40}\.\w{1,60}$/D', 'what' => '/^(photos|prints|settings)$/D'] as $name => $pattern) {
            if (is_array($details[$name] ?? null)) {
                $list = array_filter($details[$name], static fn (mixed $value): bool => is_string($value) && preg_match($pattern, $value) === 1);
                $result[$name] = array_values($list);
            }
        }
        if (count($result['settings'] ?? []) > self::MAX_SETTINGS) {
            $result['count'] = count($result['settings']);
            $result['settings'] = array_slice($result['settings'], 0, self::MAX_SETTINGS);
        }

        return $result;
    }

    private static function getUser(): string
    {
        return match (true) {
            ($_SESSION['auth'] ?? false) === true => self::ADMIN,
            ($_SESSION[StaffAccessService::SESSION_KEY] ?? 0) > time() => self::STAFF,
            default => self::UNKNOWN,
        };
    }

    /**
     * For example "Settings saved: Print (Copies, Print limit)"
     *
     * @param Entry $entry
     * @param array<string, array{string, string}> $labels
     */
    private static function describe(array $entry, array $labels): string
    {
        if (!isset(self::ACTIONS[$entry['action']])) {
            // Of a newer version
            return $entry['action'];
        }
        $translate = LanguageService::getInstance()->translate(...);
        $count = $entry['count'] ?? 0;
        $amount = static fn (string $unit): string => str_replace('%s', (string) $count, $translate('activity:' . $unit . ($count === 1 ? '_one' : '_some')));
        $parts = [];

        $sections = [];
        foreach ($entry['settings'] ?? [] as $name) {
            [$section, $label] = $labels[$name] ?? self::getPageLabel($name);
            $sections[$section][] = $label;
        }
        foreach ($sections as $section => $names) {
            $names = array_filter(array_unique($names), static fn (string $name): bool => $name !== '');
            $parts[] = $section . ($names === [] ? '' : ' (' . implode(', ', $names) . ')');
        }
        $more = isset($entry['settings']) ? $count - count($entry['settings']) : 0;
        if ($more > 0) {
            $parts[] = str_replace('%s', (string) $more, $translate('activity:more_settings'));
        }

        foreach ($entry['what'] ?? [] as $what) {
            $parts[] = $translate('activity:reset_' . $what);
        }
        if (isset($entry['count']) && !isset($entry['settings'])) {
            $parts[] = $amount(match (self::ACTIONS[$entry['action']]) {
                'login' => 'tries',
                'cash' => 'pesos',
                'designs' => $entry['action'] === self::FOLDERS_SAVED ? 'folders' : 'designs',
                'settings' => $entry['action'] === self::SUMMARY_DELETED ? 'days' : 'photos',
                default => $entry['action'] === self::BACKUP_DONE ? 'files' : 'photos',
            });
        }
        if (isset($entry['event'])) {
            $parts[] = str_replace('%s', $entry['event'], $translate('activity:event_id'));
        }
        if (isset($entry['design'])) {
            $parts[] = $entry['design'];
        }

        return $translate('activity:' . $entry['action']) . ($parts === [] ? '' : ': ' . implode(', ', $parts));
    }

    /**
     * Settings that are not in the admin panel, but on a page of their own.
     *
     * @return array{string, string} The page, and the name of the setting if the page does not say enough
     */
    private static function getPageLabel(string $name): array
    {
        $translate = LanguageService::getInstance()->translate(...);

        return match (true) {
            $name === 'ui.animations', str_starts_with($name, 'ui.season'), str_starts_with($name, 'ui.motion_') => [$translate('screens:title'), ''],
            $name === 'download.gif' => [$translate('qr_download:title'), ''],
            default => [$name, ''],
        };
    }

    /**
     * @return array<string, array{string, string}> Section and name as in the admin panel, by "print.limit"
     */
    private static function getSettingLabels(): array
    {
        $translate = LanguageService::getInstance()->translate(...);
        $labels = [];
        foreach (require dirname(__DIR__, 2) . '/lib/configsetup.inc.php' as $section => $fields) {
            foreach ($fields as $key => $field) {
                if (is_array($field) && preg_match('/^(\w+)\[(\w+)\]/', $field['name'] ?? '', $match) === 1) {
                    $labels[$match[1] . '.' . $match[2]] ??= [$translate($section), $translate($section . ':' . $key)];
                }
            }
        }

        return $labels;
    }

    /**
     * @return list<string> The oldest first
     */
    private static function findFiles(): array
    {
        $files = glob(dirname(self::getPath('')) . DIRECTORY_SEPARATOR . '*.php') ?: [];

        return array_values(array_filter($files, static fn (string $file): bool => preg_match('/^\d{4}-\d\d\.php$/D', basename($file)) === 1));
    }

    private static function getPath(string $month): string
    {
        return FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'activity' . DIRECTORY_SEPARATOR . $month . '.php';
    }
}
