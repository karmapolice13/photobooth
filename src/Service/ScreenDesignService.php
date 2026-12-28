<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Exception\DesignPackageException;
use Photobooth\Exception\ScreenDesignException;
use Photobooth\Exception\StripDesignException;
use Photobooth\Utility\DesignPackage;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\SlugUtility;
use Photobooth\Utility\StripTemplateUtility;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Own booth screens in private/screens/<id>/, each with screen.json and its pictures. docs/workflow.md (Contract:
 * design files) has the rules. The looks of the app have the same files in resources/screens/<id>/, but only for
 * the download and for copies: guests see them with their own styles, see SeasonLookService.
 *
 * Everything from a file is checked before it is used: colors, names, and choices have fixed forms, and the
 * styles for the guest screens are built from these checked values only.
 *
 * - private/screens/.pictures has uploaded pictures of screens that are not saved yet, for 7 days.
 * - private/screens/.deleted has deleted and replaced screens, for 30 days.
 *
 * The name of a saved layer ends with the point around which it swings, in percent of the picture:
 * layer-<hash>-<x>-<y>.png.
 *
 * @phpstan-type Screen array{id: string, name: string, season: string|null, colors: array{background: string, text: string, button: string, buttonText: string}, logo: string, pictures: array<string, string>, layers: list<array{picture: string, motion: string}>}
 * @phpstan-type Entry array{id: string, name: string, look: string, season: string|null, token: string, reason: string|null, data: array<string, mixed>|null, urls: array<string, string>}
 * @phpstan-type Upload array{data: array<string, mixed>, urls: array<string, string>, existing: array{id: string, name: string, token: string, isApp: bool}|null, newName: string}
 */
class ScreenDesignService
{
    public const DIRECTORY = 'private/screens';
    public const APP_DIRECTORY = 'resources/screens';
    public const STYLESHEET = 'resources/css/season-own.css';
    /** An own screen in the settings, followed by its ID */
    public const PREFIX = 'own:';
    public const WIDTH = 1920;
    public const HEIGHT = 1080;
    public const COLORS = ['background', 'text', 'button', 'buttonText'];
    public const SCREENS = ['start', 'menu', 'result'];
    /** Files in resources/img/brand. They are never changed. */
    public const LOGOS = [
        'original' => 'logo.png',
        'cream' => 'logo-cream.png',
        'cream-gold' => 'logo-cream-gold.png',
        'cream-orange' => 'logo-cream-orange.png',
        'none' => null,
    ];
    public const MOTIONS = ['none', 'twinkle', 'fall', 'sway', 'drift', 'wave'];
    public const MAX_LAYERS = 6;
    public const MIN_CONTRAST = 4.5;

    private const FILE = 'screen.json';
    private const PICTURES = '.pictures';
    private const DELETED = '.deleted';
    private const LOCK = 'booth-screens';
    private const ID = '/^[a-z0-9-]{1,40}$/D';
    private const PICTURE = '/^[a-z0-9_-][a-z0-9._-]{0,99}\.(?:png|jpe?g)$/D';
    /** Pictures that this class made */
    private const OWN_PICTURE = '/^(?:screen-[0-9a-f]{16}\.(?:png|jpg)|layer-[0-9a-f]{16}-(\d{1,3})-(\d{1,3})\.png)$/D';
    /** Names that Windows keeps for devices */
    private const RESERVED_IDS = '/^(?:con|prn|aux|nul|com[0-9]|lpt[0-9])$/D';
    private const MAX_PICTURE_BYTES = 20971520;
    private const SHAPE_TOLERANCE = 0.02;
    private const DAY = 86400;
    private const PICTURE_DAYS = 7;
    private const DELETED_DAYS = 30;

    private readonly string $directory;
    private readonly Filesystem $files;

    public function __construct()
    {
        $this->directory = PathUtility::getAbsolutePath(self::DIRECTORY);
        $this->files = new Filesystem();
    }

    public static function getInstance(): self
    {
        return $GLOBALS[self::class] ??= new self();
    }

    /**
     * The ID of an own screen in a setting, or null for everything else.
     */
    public static function getOwnId(mixed $setting): ?string
    {
        $id = is_string($setting) && str_starts_with($setting, self::PREFIX) ? substr($setting, strlen(self::PREFIX)) : '';

        return preg_match(self::ID, $id) === 1 ? $id : null;
    }

    /**
     * All own screens, also broken ones, sorted by name. "reason" says what is wrong, and "data" is null then.
     * "urls" has the address of each picture in "data".
     *
     * @return list<Entry>
     */
    public function list(): array
    {
        $entries = [];
        foreach ($this->scan($this->directory) as $id) {
            if (preg_match(self::ID, $id) === 1 && is_dir($this->directory . DIRECTORY_SEPARATOR . $id)) {
                $entries[] = $this->describe($id);
            }
        }
        usort($entries, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));

        return $entries;
    }

    /**
     * An own screen that guests can see, or null if it is missing or broken. This is logged.
     *
     * @return array{screen: Screen, token: string}|null
     */
    public function find(string $id): ?array
    {
        try {
            ['screen' => $screen, 'token' => $token] = $this->read($this->getFolder($id), $id);

            return ['screen' => $screen, 'token' => $token];
        } catch (\Throwable $e) {
            LoggerService::getInstance()->getLogger('main')->error('An own booth screen cannot be used, so guests see the normal screens.', ['screen' => $id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * A look of the app as list() describes own screens, for small pictures. Null if its files are missing.
     *
     * @return array{data: array<string, mixed>, urls: array<string, string>}|null
     */
    public function getAppView(string $look): ?array
    {
        try {
            $screen = $this->read($this->getFolder($look, true), $look)['screen'];
        } catch (\Throwable) {
            return null;
        }
        $urls = [];
        foreach (array_keys(self::getExportNames($screen)) as $picture) {
            $urls[$picture] = AssetService::getInstance()->getUrl(self::APP_DIRECTORY . '/' . $look . '/' . $picture);
        }

        return ['data' => self::toData($screen), 'urls' => $urls];
    }

    /**
     * The styles of an own screen for the pages of the guests, or null if there is nothing to show.
     *
     * @param string $look "own:<id>:<token>", as SeasonLookService::describe() writes it into the page
     */
    public function getStyle(string $look): ?string
    {
        [$id, $token] = explode(':', substr($look, strlen(self::PREFIX))) + ['', ''];
        $found = str_starts_with($look, self::PREFIX) && preg_match(self::ID, $id) === 1 ? $this->find($id) : null;
        $static = @file_get_contents(PathUtility::getAbsolutePath(self::STYLESHEET));
        if ($found === null || $static === false || !hash_equals(self::PREFIX . $id . ':' . $found['token'], $look)) {
            return null;
        }

        // Nothing in here can end a value: all of it was checked or comes from this class.
        $screen = $found['screen'];
        $root = "html[data-season='" . $look . "']";
        $values = [];
        foreach ($screen['colors'] as $name => $color) {
            $values[] = '--own-' . strtolower((string) preg_replace('/[A-Z]/', '-$0', $name)) . ': ' . $color . ';';
        }
        foreach ($screen['pictures'] as $name => $picture) {
            $values[] = '--own-' . $name . ': ' . self::getCssUrl(self::DIRECTORY . '/' . $id . '/' . $picture) . ';';
        }
        $css = $root . " {\n  " . implode("\n  ", $values) . "\n}\n";

        // Another logo that staff chose in the settings stays, and gets a light card.
        $logo = self::LOGOS[$screen['logo']];
        if ($logo === null) {
            $css .= $root . " .stage--start .logo { visibility: hidden; }\n";
        } elseif ($screen['logo'] !== 'original') {
            $css .= $root . " .logo:has(img[src*='/brand/logo.png']) { mix-blend-mode: normal; }\n"
                . $root . " .logo img[src*='/brand/logo.png'] { content: " . self::getCssUrl('resources/img/brand/' . $logo) . "; }\n";
        } elseif (!isset($screen['pictures']['start']) && self::getContrast($screen['colors']['background'], '#ffffff') > self::MIN_CONTRAST) {
            $css .= $root . " .logo { padding: 1rem; border-radius: 1rem; background: #ffffff; mix-blend-mode: normal; }\n";
        }

        $motion = '';
        foreach ($screen['layers'] as $index => ['picture' => $picture, 'motion' => $name]) {
            $part = ' .season-art span:nth-child(' . ($index + 1) . ')';
            $css .= $root . $part . ' { background-image: ' . self::getCssUrl(self::DIRECTORY . '/' . $id . '/' . $picture) . "; }\n";
            $origin = preg_match(self::OWN_PICTURE, $picture, $match) === 1 && isset($match[2]) ? min(100, (int) $match[1]) . '% ' . min(100, (int) $match[2]) . '%' : '50% 0%';
            $motion .= $name === 'none' ? '' : $root . "[data-animations='on']" . $part . ' { ' . self::getMotion($name, $index, $origin) . " }\n";
        }
        if ($motion !== '') {
            $css .= "@media screen and (prefers-reduced-motion: no-preference) {\n" . $motion . "}\n";
        }

        return $css . $static;
    }

    /**
     * Slow, and different for each layer. _motion.scss has the keyframes and the pauses. Layers that swing or float are
     * a little larger than the screen, so their edges stay outside.
     */
    private static function getMotion(string $motion, int $index, string $origin): string
    {
        $wide = 'inset: -1.7vmin -3vmin; ';
        $timing = ' var(--motion-breathe) -' . $index . 's infinite alternate;';

        return match ($motion) {
            'twinkle' => 'animation: season-twinkle ' . (3.2 + $index * 0.9) . 's' . $timing,
            'sway' => $wide . '--angle: 1deg; transform-origin: ' . $origin . '; animation: season-sway ' . (5 + $index * 0.7) . 's' . $timing,
            'drift' => $wide . '--drift-y: 1.4vmin; animation: season-drift ' . (6 + $index * 0.8) . 's' . $timing,
            'wave' => $wide . '--drift-x: 2.6vmin; --drift-y: 0vmin; animation: season-drift ' . (7 + $index * 1.3) . 's' . $timing,
            // Repeated above the page, so it never ends
            'fall' => '--distance: max(100vh, 56.25vw); top: calc(-1 * var(--distance)); background-position: 50% 0; background-size: auto var(--distance); background-repeat: repeat-y; animation: season-fall ' . (60 + $index * 12) . 's linear infinite;',
            default => '',
        };
    }

    private static function getCssUrl(string $path): string
    {
        // Only the folder of the installation can have other characters.
        return 'url("' . str_replace(['%', '\\', '"', "\n", "\r"], ['%25', '%5C', '%22', '', ''], PathUtility::getPublicPath($path)) . '")';
    }

    /**
     * A screen as a file: a ZIP with screen.json and its pictures. A look of the app has its own files for this.
     *
     * @return array{name: string, content: string} Name for the download, and content
     * @throws ScreenDesignException
     */
    public function export(string $id, bool $isApp): array
    {
        $folder = $this->getFolder($id, $isApp);
        $screen = $this->read($folder, $id)['screen'];
        $names = self::getExportNames($screen);
        $pictures = [];
        foreach ($names as $picture => $name) {
            $content = @file_get_contents($folder . DIRECTORY_SEPARATOR . $picture);
            self::assert($content !== false, ScreenDesignException::PICTURE_MISSING, 'The picture cannot be read: ' . $picture);
            $pictures[$name] = $content;
        }

        return ['name' => 'screen-' . $id . '.zip', 'content' => DesignPackage::create(self::FILE, self::rename(self::toData($screen), $names), $pictures)];
    }

    /**
     * Keeps a copy of an uploaded picture in the size of the screen, for save().
     *
     * @param string $file Path of the upload. The caller made sure that it is one.
     * @return array{name: string, url: string}
     * @throws ScreenDesignException
     */
    public function importPicture(string $file, bool $isLayer): array
    {
        $this->removeOldFiles();
        $name = $this->addPicture($file, $isLayer, true, '');

        return ['name' => $name, 'url' => self::getUrl(self::PICTURES, $name)];
    }

    /**
     * Checks an uploaded screen and keeps its pictures. Nothing is changed until save() gets the data.
     *
     * "data" is for save(). Its colors can still be too similar, so staff can correct them first.
     * "existing" is the screen with the ID of the file, or null. With its token and ID, save() replaces it. A look of the
     * app cannot be replaced. "newName" is for adding it beside the existing one, without the ID.
     *
     * @param string $file Path of the upload. The caller made sure that it is one.
     * @return Upload
     * @throws DesignPackageException
     * @throws ScreenDesignException
     */
    public function readPackage(string $file): array
    {
        $this->removeOldFiles();
        // Up to nine pictures are unpacked and saved again. 0 has no limit already.
        $timeLimit = (int) ini_get('max_execution_time');
        if ($timeLimit > 0 && $timeLimit < 180) {
            @set_time_limit(180);
        }
        $package = DesignPackage::open($file, self::FILE, 1);
        $screen = self::check($package->data, null);
        $layers = array_column($screen['layers'], 'picture');
        $names = array_values(array_unique([...array_values($screen['pictures']), ...$layers]));
        $package->expectPictures($names);
        self::assert(array_intersect($layers, $screen['pictures']) === [], ScreenDesignException::INVALID, 'A layer needs its own picture.', 'layers');
        $renamed = [];
        foreach ($names as $name) {
            $temporary = $this->getPictureDirectory() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.tmp';
            try {
                $package->extract($name, $temporary);
                $renamed[$name] = $this->addPicture($temporary, in_array($name, $layers, true), false, $name);
            } finally {
                @unlink($temporary);
            }
        }
        $data = self::rename(self::toData($screen), $renamed);
        $id = $screen['id'];
        $isApp = self::isAppId($id);
        $existing = null;
        if ($isApp) {
            $existing = ['id' => $id, 'name' => $this->read($this->getFolder($id, true), $id)['screen']['name'], 'token' => '', 'isApp' => true];
        } elseif (is_dir($this->getFolder($id))) {
            ['name' => $name, 'token' => $token] = $this->describe($id);
            $existing = ['id' => $id, 'name' => $name, 'token' => $token, 'isApp' => false];
        } elseif (preg_match(self::RESERVED_IDS, $id) === 1) {
            unset($data['id']);
        }

        return [
            'data' => $data,
            'urls' => array_map(static fn (string $name): string => self::getUrl(self::PICTURES, $name), array_combine($renamed, $renamed)),
            'existing' => $existing,
            'newName' => $existing === null ? $screen['name'] : $this->createCopyName($screen['name']),
        ];
    }

    /**
     * Saves a new screen, or replaces the one that the token belongs to. The old version is kept like a deleted one.
     *
     * @param mixed $data Content of screen.json. Pictures are those of the screen, or names from importPicture() and readPackage(). Without an ID, it gets one from its name.
     * @return Entry
     * @throws ScreenDesignException
     */
    public function save(mixed $data, ?string $token): array
    {
        $this->removeOldFiles();
        self::assert(is_array($data), ScreenDesignException::INVALID, 'The screen must be an object.');
        $data += ['schemaVersion' => 1];

        return $this->locked(function () use ($data, $token): array {
            $id = $data['id'] ?? '';
            if ($token === null && $id === '') {
                $id = $data['id'] = $this->createId($data['name'] ?? '');
            }
            self::assert(is_string($id) && preg_match(self::ID, $id) === 1, ScreenDesignException::INVALID, 'id must have 1 to 40 characters: a-z, 0-9, and -.', 'id');
            $folder = $this->getFolder($id);
            if ($token === null) {
                self::assert(preg_match(self::RESERVED_IDS, $id) !== 1, ScreenDesignException::INVALID, 'Windows does not allow this ID.', 'id');
                self::assert(!file_exists($folder) && !self::isAppId($id), ScreenDesignException::EXISTS, 'There is already a screen with this ID.');
            } else {
                $this->checkToken($id, $token);
            }

            $screen = self::check($data, $id);
            self::checkContrast($screen['colors']);
            $names = array_keys(self::getExportNames($screen));
            $json = self::encode(self::toData($screen));
            $token === null ? $this->createFolder($id, $names, $json) : $this->replaceContent($id, $names, $json);

            return $this->describe($id);
        });
    }

    /**
     * @param list<string> $pictures
     */
    private function createFolder(string $id, array $pictures, string $json): void
    {
        // Guests see the screen only when it is complete.
        $folder = $this->directory . DIRECTORY_SEPARATOR . '.new-' . bin2hex(random_bytes(6));
        FileUtility::createDirectory($folder);
        try {
            foreach ($pictures as $picture) {
                $this->copyPicture($this->findPicture($picture, null), $folder . DIRECTORY_SEPARATOR . $picture);
            }
            $this->write($folder . DIRECTORY_SEPARATOR . self::FILE, $json);
            $this->read($folder, $id);
            self::move($folder, $this->getFolder($id));
        } finally {
            $this->files->remove($folder);
        }
    }

    /**
     * The old screen.json stays in its place until the new one is complete, so after a power cut the booth has either
     * the old or the new screen.
     *
     * @param list<string> $pictures
     */
    private function replaceContent(string $id, array $pictures, string $json): void
    {
        $folder = $this->getFolder($id);
        $before = $this->scan($folder);
        $copy = $this->directory . DIRECTORY_SEPARATOR . '.new-' . bin2hex(random_bytes(6));
        $temporary = $folder . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.tmp';
        FileUtility::createDirectory($copy);
        try {
            foreach ($before as $name) {
                $file = $folder . DIRECTORY_SEPARATOR . $name;
                if (is_file($file) && !is_link($file) && !str_ends_with($name, '.tmp')) {
                    $this->copyPicture($file, $copy . DIRECTORY_SEPARATOR . $name);
                }
            }
            self::move($copy, $this->getDeletedFolder($id));
            foreach ($pictures as $picture) {
                $source = $this->findPicture($picture, $folder);
                if (dirname($source) !== $folder) {
                    $this->copyPicture($source, $temporary);
                    self::move($temporary, $folder . DIRECTORY_SEPARATOR . $picture);
                }
            }
            $this->write($temporary, $json);
            // Open pages may still ask for the pictures that are replaced now, so they stay for a day from now on.
            foreach (array_diff($this->getUsedPictures($folder, $id), $pictures) as $name) {
                if (preg_match(self::OWN_PICTURE, $name) === 1) {
                    @touch($folder . DIRECTORY_SEPARATOR . $name);
                }
            }
            self::move($temporary, $folder . DIRECTORY_SEPARATOR . self::FILE);
        } finally {
            @unlink($temporary);
            $this->files->remove($copy);
        }

        foreach (array_diff($before, $pictures) as $name) {
            $file = $folder . DIRECTORY_SEPARATOR . $name;
            if ((preg_match(self::OWN_PICTURE, $name) === 1 || str_ends_with($name, '.tmp')) && (int) @filemtime($file) < time() - self::DAY) {
                @unlink($file);
            }
        }
    }

    /**
     * The pictures that pages show now, none for a broken screen.
     *
     * @return list<string>
     */
    private function getUsedPictures(string $folder, string $id): array
    {
        try {
            return array_map(strval(...), array_keys(self::getExportNames($this->read($folder, $id)['screen'])));
        } catch (ScreenDesignException) {
            return [];
        }
    }

    /**
     * A copy with its own ID, also of a look of the app.
     *
     * @param string $name Name of the copy, or empty for the old name with a number
     * @return Entry
     * @throws ScreenDesignException
     */
    public function duplicate(string $id, bool $isApp, string $name = ''): array
    {
        $folder = $this->getFolder($id, $isApp);
        $screen = $this->read($folder, $id)['screen'];
        $layers = array_column($screen['layers'], 'picture');
        $renamed = [];
        foreach (array_keys(self::getExportNames($screen)) as $picture) {
            $renamed[$picture] = $this->addPicture($folder . DIRECTORY_SEPARATOR . $picture, in_array($picture, $layers, true), true, '');
        }
        $data = array_replace(self::rename(self::toData($screen), $renamed), ['id' => '', 'name' => $name === '' ? $this->createCopyName($screen['name']) : $name]);

        return $this->save($data, null);
    }

    /**
     * Removes a screen. Its folder is kept in private/screens/.deleted for 30 days.
     *
     * @throws ScreenDesignException
     */
    public function delete(string $id, string $token): void
    {
        $this->removeOldFiles();
        $this->locked(function () use ($id, $token): void {
            $this->checkToken($id, $token);
            self::move($this->getFolder($id), $this->getDeletedFolder($id));
        });
    }

    /**
     * Contrast of two colors as WCAG defines it, 1 to 21
     */
    public static function getContrast(string $first, string $second): float
    {
        $light = array_map(static function (string $color): float {
            $sum = 0.0;
            foreach ([0.2126, 0.7152, 0.0722] as $index => $share) {
                $value = hexdec(substr($color, 1 + 2 * $index, 2)) / 255;
                $sum += $share * ($value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4);
            }

            return $sum;
        }, [$first, $second]);

        return (max($light) + 0.05) / (min($light) + 0.05);
    }

    private static function isAppId(string $id): bool
    {
        return in_array($id, array_merge(...array_values(SeasonLookService::LOOKS)), true);
    }

    /**
     * @throws ScreenDesignException not_found
     */
    private function getFolder(string $id, bool $isApp = false): string
    {
        self::assert(preg_match(self::ID, $id) === 1 && (!$isApp || self::isAppId($id)), ScreenDesignException::NOT_FOUND, 'There is no such screen.');

        return ($isApp ? PathUtility::getAbsolutePath(self::APP_DIRECTORY) : $this->directory) . DIRECTORY_SEPARATOR . $id;
    }

    /**
     * @return Entry
     */
    private function describe(string $id): array
    {
        $entry = ['id' => $id, 'name' => $id, 'look' => self::PREFIX . $id, 'season' => null, 'token' => 'none', 'reason' => null, 'data' => null, 'urls' => []];
        try {
            $content = $this->readJson($this->getFolder($id));
            $entry['token'] = StripDesignService::getToken($content);
            $screen = $this->read($this->getFolder($id), $id)['screen'];
        } catch (\Throwable $e) {
            return array_replace($entry, ['reason' => $e->getMessage()]);
        }
        $urls = [];
        foreach (array_keys(self::getExportNames($screen)) as $picture) {
            $urls[$picture] = self::getUrl($id, $picture);
        }

        return array_replace($entry, ['name' => $screen['name'], 'season' => $screen['season'], 'data' => self::toData($screen), 'urls' => $urls]);
    }

    private static function getUrl(string $folder, string $picture): string
    {
        $file = PathUtility::getAbsolutePath(self::DIRECTORY) . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . $picture;

        return PathUtility::getPublicPath(self::DIRECTORY . '/' . $folder . '/' . $picture)
            // The name of a picture from here changes with its content.
            . (preg_match(self::OWN_PICTURE, $picture) === 1 ? '' : '?v=' . @filemtime($file));
    }

    private function readJson(string $folder): string
    {
        $file = $folder . DIRECTORY_SEPARATOR . self::FILE;
        self::assert(!is_link($folder) && is_file($file) && !is_link($file), ScreenDesignException::NOT_FOUND, self::FILE . ' is missing.');
        $content = @file_get_contents($file, false, null, 0, DesignPackage::MAX_JSON_BYTES + 1);
        self::assert($content !== false && strlen($content) <= DesignPackage::MAX_JSON_BYTES, ScreenDesignException::INVALID, self::FILE . ' cannot be read.');

        return $content;
    }

    /**
     * Reads and checks a saved screen with its pictures.
     *
     * @return array{screen: Screen, token: string}
     * @throws ScreenDesignException
     */
    private function read(string $folder, string $id): array
    {
        $content = $this->readJson($folder);
        // Windows Notepad may add a byte order mark.
        $screen = self::check(json_decode(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content, true, 8), $id);
        self::checkContrast($screen['colors']);
        foreach (array_keys(self::getExportNames($screen)) as $picture) {
            $file = $folder . DIRECTORY_SEPARATOR . $picture;
            $size = is_file($file) && !is_link($file) ? @getimagesize($file) : false;
            self::assert($size !== false && filesize($file) <= self::MAX_PICTURE_BYTES, ScreenDesignException::PICTURE_MISSING, 'This picture is missing or damaged: ' . $picture, $picture);
            self::assert(
                [$size[0], $size[1]] === [self::WIDTH, self::HEIGHT] && $size[2] === (str_ends_with($picture, '.png') ? IMAGETYPE_PNG : IMAGETYPE_JPEG),
                ScreenDesignException::INVALID,
                $picture . ' must be a PNG or JPG with ' . self::WIDTH . ' x ' . self::HEIGHT . ' px, as its name says.',
                $picture
            );
        }

        return ['screen' => $screen, 'token' => StripDesignService::getToken($content)];
    }

    /**
     * Checks everything in screen.json except the pictures themselves and the contrast.
     *
     * @param string|null $id ID that it must have, or null for any
     * @return Screen
     * @throws ScreenDesignException
     */
    private static function check(mixed $data, ?string $id): array
    {
        self::assert(is_array($data) && $data !== [] && !array_is_list($data), ScreenDesignException::INVALID, self::FILE . ' is not a valid JSON object.');
        self::checkFields($data, ['schemaVersion', 'id', 'name', 'colors', 'logo'], ['season', 'pictures', 'layers'], '');
        self::assert($data['schemaVersion'] === 1, ScreenDesignException::INVALID, 'schemaVersion must be 1.', 'schemaVersion');
        self::assert(is_string($data['id']) && preg_match(self::ID, $data['id']) === 1, ScreenDesignException::INVALID, 'id must have 1 to 40 characters: a-z, 0-9, and -.', 'id');
        self::assert($id === null || $data['id'] === $id, ScreenDesignException::INVALID, 'id must be the same as the folder name.', 'id');
        $name = is_string($data['name']) ? trim($data['name']) : '';
        // Also without characters that turn the direction of a text
        self::assert(preg_match('/^[^\p{C}\p{Zl}\p{Zp}]{1,40}$/Du', $name) === 1, ScreenDesignException::NAME, 'name must have 1 to 40 characters.', 'name');
        $season = $data['season'] ?? null;
        self::assert($season === null || (is_string($season) && isset(SeasonLookService::LOOKS[$season])), ScreenDesignException::INVALID, 'season must be christmas, halloween, or summer.', 'season');

        self::assert(is_array($data['colors']), ScreenDesignException::INVALID, 'colors must be an object.', 'colors');
        self::checkFields($data['colors'], self::COLORS, [], 'colors.');
        $colors = [];
        foreach (self::COLORS as $color) {
            $value = $data['colors'][$color];
            self::assert(is_string($value) && preg_match('/^#[0-9a-f]{6}$/Di', $value) === 1, ScreenDesignException::INVALID, 'colors.' . $color . ' must have six hex digits, for example #efe8d2.', 'colors.' . $color);
            $colors[$color] = strtolower($value);
        }
        $logo = $data['logo'];
        self::assert(is_string($logo) && array_key_exists($logo, self::LOGOS), ScreenDesignException::INVALID, 'logo must be one of: ' . implode(', ', array_keys(self::LOGOS)) . '.', 'logo');

        $pictures = $data['pictures'] ?? [];
        self::assert(is_array($pictures), ScreenDesignException::INVALID, 'pictures must be an object.', 'pictures');
        self::checkFields($pictures, [], self::SCREENS, 'pictures.');
        foreach ($pictures as $screen => $picture) {
            self::assert(is_string($picture) && preg_match(self::PICTURE, $picture) === 1, ScreenDesignException::INVALID, 'pictures.' . $screen . ' must be the name of a PNG or JPG file.', 'pictures.' . $screen);
        }
        $layers = $data['layers'] ?? [];
        self::assert(is_array($layers) && array_is_list($layers) && count($layers) <= self::MAX_LAYERS, ScreenDesignException::INVALID, 'layers must be a list with up to ' . self::MAX_LAYERS . ' layers.', 'layers');
        $checked = [];
        foreach ($layers as $layer) {
            self::assert(is_array($layer), ScreenDesignException::INVALID, 'A layer must have picture and motion.', 'layers');
            self::checkFields($layer, ['picture', 'motion'], [], 'layers.');
            ['picture' => $picture, 'motion' => $motion] = $layer;
            self::assert(is_string($picture) && preg_match(self::PICTURE, $picture) === 1 && str_ends_with($picture, '.png'), ScreenDesignException::INVALID, 'layers.picture must be the name of a PNG file.', 'layers.picture');
            self::assert(in_array($motion, self::MOTIONS, true), ScreenDesignException::INVALID, 'layers.motion must be one of: ' . implode(', ', self::MOTIONS) . '.', 'layers.motion');
            $checked[] = ['picture' => $picture, 'motion' => $motion];
        }

        return ['id' => $data['id'], 'name' => $name, 'season' => $season, 'colors' => $colors, 'logo' => $logo, 'pictures' => $pictures, 'layers' => $checked];
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function checkFields(array $data, array $required, array $optional, string $prefix): void
    {
        foreach ($required as $field) {
            self::assert(array_key_exists($field, $data), ScreenDesignException::INVALID, $prefix . $field . ' is missing.', $prefix . $field);
        }
        $unknown = array_diff(array_map(strval(...), array_keys($data)), $required, $optional);
        $first = mb_substr((string) preg_replace('/\p{C}/u', '', mb_scrub((string) reset($unknown))), 0, 40);
        self::assert($unknown === [], ScreenDesignException::INVALID, 'Unknown field: ' . $prefix . $first, $prefix . $first);
    }

    /**
     * @param array{background: string, text: string, button: string, buttonText: string} $colors
     */
    private static function checkContrast(array $colors): void
    {
        foreach ([[ScreenDesignException::CONTRAST_TEXT, 'text', 'background'], [ScreenDesignException::CONTRAST_BUTTON, 'buttonText', 'button']] as [$reason, $text, $behind]) {
            // Rounded down, so 4.49 is not shown as 4.5
            $contrast = floor(self::getContrast($colors[$text], $colors[$behind]) * 10) / 10;
            self::assert($contrast >= self::MIN_CONTRAST, $reason, $text . ' on ' . $behind . ' has a contrast of ' . $contrast . ':1. It needs 4.5:1.', number_format($contrast, 1, '.', ''));
        }
    }

    /**
     * @param Screen $screen
     * @return array<string, mixed> Content of screen.json
     */
    private static function toData(array $screen): array
    {
        $data = ['schemaVersion' => 1, 'id' => $screen['id'], 'name' => $screen['name']];
        if ($screen['season'] !== null) {
            $data['season'] = $screen['season'];
        }
        $data += ['colors' => $screen['colors'], 'logo' => $screen['logo']];
        // An empty list would not be an object in JSON.
        if ($screen['pictures'] !== []) {
            $data['pictures'] = $screen['pictures'];
        }

        return $data + ['layers' => $screen['layers']];
    }

    /**
     * The pictures of a screen, each once, with short names for people.
     *
     * @param Screen $screen
     * @return array<string, string>
     */
    private static function getExportNames(array $screen): array
    {
        $names = [];
        foreach ($screen['pictures'] as $use => $picture) {
            $names[$picture] ??= $use . strrchr($picture, '.');
        }
        foreach ($screen['layers'] as $index => ['picture' => $picture]) {
            $names[$picture] ??= 'layer-' . ($index + 1) . '.png';
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $names Old and new name of each picture
     * @return array<string, mixed>
     */
    private static function rename(array $data, array $names): array
    {
        array_walk_recursive($data, static function (mixed &$value, int|string $field) use ($names): void {
            if (in_array($field, [...self::SCREENS, 'picture'], true)) {
                $value = $names[$value] ?? $value;
            }
        });

        return $data;
    }

    /**
     * Saves a picture in the size of the screen. A single one that fits already stays as it is, so artwork does not
     * change. Those of a design file are always saved again, so nothing else in the file is kept.
     *
     * @param string $detail Name for messages
     * @return string Name in the folder .pictures
     */
    private function addPicture(string $file, bool $isLayer, bool $isKept, string $detail): string
    {
        try {
            ['image' => $image, 'isUnchanged' => $isUnchanged, 'extension' => $extension] = StripTemplateUtility::openAs($file, static function (int $width, int $height): array {
                if (abs($width / $height / (self::WIDTH / self::HEIGHT) - 1) > self::SHAPE_TOLERANCE) {
                    throw new StripDesignException(StripDesignException::PICTURE_SHAPE, 'The picture has ' . $width . ' x ' . $height . ' px. It must have the shape of the screen (16:9).');
                }

                return ['width' => self::WIDTH, 'height' => self::HEIGHT];
            });
        } catch (StripDesignException $e) {
            throw new ScreenDesignException($e->reason, $e->getMessage(), $detail, $e);
        }
        $origin = '';
        if ($isLayer) {
            $point = $extension === 'png' ? self::getSwingPoint($image) : null;
            self::assert($point !== null, ScreenDesignException::LAYER_COVERS, 'A layer must be a PNG with see-through parts.', $detail);
            $origin = '-' . implode('-', $point);
        }
        $isKept = $isKept && $isUnchanged;
        $extension = $isKept ? $extension : 'png';
        $directory = $this->getPictureDirectory();
        $temporary = $directory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.tmp';
        try {
            self::assert($isKept ? @copy($file, $temporary) : StripTemplateUtility::savePng($image, $temporary), ScreenDesignException::STORAGE, 'The picture cannot be saved.');
            unset($image);
            self::assert((int) @filesize($temporary) <= self::MAX_PICTURE_BYTES, StripDesignException::PICTURE_TOO_LARGE, 'The picture is too large.', $detail);
            $name = ($isLayer ? 'layer-' : 'screen-') . substr((string) hash_file('sha256', $temporary), 0, 16) . $origin . '.' . $extension;
            self::flush($temporary);
            self::move($temporary, $directory . DIRECTORY_SEPARATOR . $name);
        } finally {
            @unlink($temporary);
        }

        return $name;
    }

    /**
     * Where a part hangs or stands: the middle of what can be seen, at its top, or at its bottom if it only touches
     * the lower edge of the picture.
     *
     * @return array{int, int}|null Percent from the left and from the top, or null if nothing is see-through
     */
    private static function getSwingPoint(\GdImage $image): ?array
    {
        imagepalettetotruecolor($image);
        [$left, $right, $top, $bottom] = [self::WIDTH, -1, self::HEIGHT, -1];
        $isClear = false;
        for ($y = 0; $y < self::HEIGHT; $y += 3) {
            for ($x = 0; $x < self::WIDTH; $x += 3) {
                if (((int) imagecolorat($image, $x, $y) >> 24 & 0x7F) >= 100) {
                    $isClear = true;
                    continue;
                }
                $left = min($left, $x);
                $right = max($right, $x);
                $top = min($top, $y);
                $bottom = $y;
            }
        }
        if (!$isClear) {
            return null;
        }
        if ($right < 0) {
            return [50, 0];
        }
        $isStanding = $bottom >= self::HEIGHT - 6 && $top > 6;

        return [(int) round(($left + $right) / 2 / self::WIDTH * 100), (int) round(($isStanding ? $bottom : $top) / self::HEIGHT * 100)];
    }

    private function getPictureDirectory(): string
    {
        $directory = $this->directory . DIRECTORY_SEPARATOR . self::PICTURES;
        FileUtility::createDirectory($directory);

        return $directory;
    }

    /**
     * Path of a picture in the folder of the screen, or among the uploaded ones.
     */
    private function findPicture(string $name, ?string $folder): string
    {
        foreach (array_filter([$folder, $this->directory . DIRECTORY_SEPARATOR . self::PICTURES]) as $parent) {
            $file = $parent . DIRECTORY_SEPARATOR . $name;
            if (is_file($file) && !is_link($file)) {
                return $file;
            }
        }

        throw new ScreenDesignException(ScreenDesignException::PICTURE_MISSING, 'The picture is not there anymore. Upload it again.', $name);
    }

    private function checkToken(string $id, string $token): void
    {
        $folder = $this->getFolder($id);
        self::assert(is_dir($folder) && !is_link($folder), ScreenDesignException::NOT_FOUND, 'This screen does not exist anymore.');
        self::assert(hash_equals($this->describe($id)['token'], $token), ScreenDesignException::STALE, 'This screen was changed since it was opened.');
    }

    private function createId(mixed $name): string
    {
        $slug = is_string($name) ? str_replace('_', '-', SlugUtility::create(mb_scrub($name))) : '';
        $slug = trim(substr((string) preg_replace('/[^a-z0-9-]/', '', $slug), 0, 34), '-');
        $slug = $slug === '' || $slug === 'n-a' ? 'screen' : $slug;
        $id = $slug;
        for ($i = 2; file_exists($this->directory . DIRECTORY_SEPARATOR . $id) || self::isAppId($id) || preg_match(self::RESERVED_IDS, $id) === 1; $i++) {
            $id = $slug . '-' . $i;
        }

        return $id;
    }

    /**
     * The name with the next free number
     */
    private function createCopyName(string $name): string
    {
        $used = array_column($this->list(), 'name');
        $hasNumber = preg_match('/^(.+) (\d{1,3})$/Du', $name, $match) === 1;
        for ($i = $hasNumber ? (int) $match[2] + 1 : 2; ; $i++) {
            $copy = mb_substr($hasNumber ? $match[1] : $name, 0, 39 - strlen((string) $i)) . ' ' . $i;
            if (!in_array($copy, $used, true)) {
                return $copy;
            }
        }
    }

    private function getDeletedFolder(string $id): string
    {
        $directory = $this->directory . DIRECTORY_SEPARATOR . self::DELETED;
        FileUtility::createDirectory($directory);

        return $directory . DIRECTORY_SEPARATOR . time() . '-' . bin2hex(random_bytes(3)) . '-' . $id;
    }

    private function removeOldFiles(): void
    {
        $pictures = $this->directory . DIRECTORY_SEPARATOR . self::PICTURES;
        foreach ($this->scan($pictures) as $name) {
            $file = $pictures . DIRECTORY_SEPARATOR . $name;
            if ((int) @filemtime($file) < time() - self::PICTURE_DAYS * self::DAY) {
                @unlink($file);
            }
        }
        $deleted = $this->directory . DIRECTORY_SEPARATOR . self::DELETED;
        foreach ($this->scan($deleted) as $name) {
            if (preg_match('/^(\d+)-[0-9a-f]{6}-/', $name, $match) === 1 && (int) $match[1] < time() - self::DELETED_DAYS * self::DAY) {
                $this->tryToRemove($deleted . DIRECTORY_SEPARATOR . $name);
            }
        }
        foreach ($this->scan($this->directory) as $name) {
            $folder = $this->directory . DIRECTORY_SEPARATOR . $name;
            if (str_starts_with($name, '.new-') && (int) @filemtime($folder) < time() - self::DAY) {
                $this->tryToRemove($folder);
            }
        }
    }

    private function tryToRemove(string $path): void
    {
        try {
            $this->files->remove($path);
        } catch (\Exception) {
            // Tried again next time
        }
    }

    private function copyPicture(string $source, string $target): void
    {
        self::assert(@copy($source, $target) && self::flush($target) && hash_file('sha256', $source) === hash_file('sha256', $target), ScreenDesignException::STORAGE, 'The picture cannot be copied.');
    }

    private function write(string $file, string $content): void
    {
        self::assert(@file_put_contents($file, $content) === strlen($content) && self::flush($file), ScreenDesignException::STORAGE, 'The screen cannot be saved.');
    }

    /** Waits until the file is on the disk, so a power cut leaves no empty one. */
    private static function flush(string $file): bool
    {
        $handle = @fopen($file, 'r+b');
        if ($handle === false) {
            return false;
        }
        try {
            return fsync($handle);
        } finally {
            fclose($handle);
        }
    }

    /** On Windows, renaming fails for a moment while another program reads the old file. */
    private static function move(string $from, string $to): void
    {
        for ($i = 0; $i < 20; $i++) {
            if (@rename($from, $to)) {
                clearstatcache();

                return;
            }
            usleep(50000);
        }
        throw new ScreenDesignException(ScreenDesignException::STORAGE, 'The screen is in use by another program. Try again.');
    }

    /**
     * @return list<string>
     */
    private function scan(string $directory): array
    {
        $names = is_dir($directory) ? @scandir($directory) : [];

        return array_values(array_diff($names ?: [], ['.', '..']));
    }

    /** @param array<string, mixed> $data */
    private static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * @template T
     * @param \Closure(): T $job
     * @return T
     */
    private function locked(\Closure $job): mixed
    {
        try {
            FileUtility::createDirectory($this->directory);
            $lock = FileLock::acquire(self::LOCK);
        } catch (\Exception $e) {
            throw new ScreenDesignException(ScreenDesignException::STORAGE, 'The folder private/screens cannot be used.', '', $e);
        }
        try {
            clearstatcache();

            return $job();
        } finally {
            $lock->release();
        }
    }

    /**
     * @phpstan-assert true $condition
     */
    private static function assert(bool $condition, string $reason, string $message, string $detail = ''): void
    {
        if (!$condition) {
            throw new ScreenDesignException($reason, $message, $detail);
        }
    }
}
