<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Exception\StripDesignException;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrinterPaper;
use Photobooth\Utility\PrintSheetUtility;
use Photobooth\Utility\ProtectedJsonFile;
use Psr\Log\LoggerInterface;

/**
 * Reads, checks, and translates the strip designs in private/strips/<id>/strip.json, and the seasonal
 * ones in resources/strips/<id>/strip.json.
 *
 * Updates replace the seasonal designs. What staff choose for them is in private/strips/seasonal.json.
 *
 * docs/workflow.md defines the file. src/Collage.php draws the strip. StripDesignEditorService changes designs.
 *
 * Files with version 1 are translated to the same form, but keep their way of drawing, so they look as before.
 *
 * @phpstan-type Slot array{index: int, x: int, y: int, w: int, h: int, fit: string, zoom: int|float, panX: int|float, panY: int|float, rotation: int|float, flip: string, filter: ?string, id: ?string, linkedSlotId: ?string}
 * @phpstan-type PrintCalibration array{offsetX: int, offsetY: int, bleedScale: int|float}
 * @phpstan-type Season array{from: string, to: string}
 * @phpstan-type DateBox array{x: int, y: int, w: int, h: int, font: string, color: string, align: string, format: string}
 * @phpstan-type Design array{schemaVersion: int, id: string, name: string, group: ?string, season: ?Season, shotCount: int, sheetMode: string, renderLayer: string, canvas: array{width: int, height: int}, slots: list<Slot>, dates: list<DateBox>, cutGuide: array{safeZone: int}, printCalibration: PrintCalibration, day: ?string, artwork: ?array<mixed>, template: ?string, templateHash: ?string, version: string}
 * @phpstan-type Inspection array{enabled: bool, token: string, data: mixed, design: ?Design, reason: ?string, isSeasonal: bool, isToday: bool}
 */
class StripDesignService
{
    public const DIRECTORY = 'private/strips';
    /** Designs that come with the app. They are off until staff turn them on. */
    public const SEASONAL_DIRECTORY = 'resources/strips';
    /** Switches and dates of the seasonal designs: {"<id>": {"enabled": true, "season": {"from": "MM-DD", "to": "MM-DD"}}} */
    public const CHOICES = 'seasonal.json';
    public const SINGLE_STRIP = 'single-strip';
    public const TWO_UP_SHEET = 'two-up-sheet';
    /** The whole paper without a cut, upright or sideways, since 1.8.0 */
    public const FULL_SHEET = 'full-sheet';
    public const OVERLAY = 'overlay';
    public const UNDERLAY = 'underlay';
    /** Width and height in pixels at 300 DPI */
    public const CANVAS = [
        self::SINGLE_STRIP => ['width' => 600, 'height' => 1800],
        self::TWO_UP_SHEET => ['width' => 1200, 'height' => 1800],
    ];
    /** Sizes of a full sheet */
    public const FULL_CANVASES = [['width' => 1200, 'height' => 1800], ['width' => 1800, 'height' => 1200]];
    /** The printer cuts a sheet here. */
    public const CUT_X = 600;
    public const MAX_SHOTS = 6;
    public const MAX_SLOTS = 12;
    public const MIN_SLOT_SIZE = 50;
    public const MAX_PICTURE_BYTES = 10485760;
    /** What a slot does if its file does not say more */
    public const SLOT_DEFAULTS = ['zoom' => 1, 'panX' => 0, 'panY' => 0, 'rotation' => 0, 'flip' => 'none', 'filter' => null];

    /** Only for the editor, since version 3. Nothing is drawn differently because of them. */
    public const SLOT_LINKS = ['id' => null, 'linkedSlotId' => null];
    public const CUT_GUIDE = ['safeZone' => 24];
    public const MAX_SAFE_ZONE = 120;
    /** Correction of the print for one design, see PrintSheetUtility */
    public const PRINT_CALIBRATION = ['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 100];

    public const DATE_SIZE = ['minW' => 100, 'minH' => 24, 'maxH' => 200];
    /** TTF files, because PHP on Windows cannot draw with the WOFF2 files of the screens. */
    public const DATE_FONTS = [
        'dosis' => 'resources/fonts/dosis/Dosis-SemiBold.ttf',
        'script' => 'resources/fonts/GreatVibes-Regular.ttf',
    ];
    /** For DateTimeInterface::format(), which always writes English month names */
    public const DATE_FORMATS = ['long' => 'F j, Y', 'short' => 'm.d.Y', 'day' => 'j M Y'];

    public const MAX_JSON_BYTES = 65536;
    private const MAX_CHECKED = 200;
    private const MAX_AGE_SECONDS = 30 * 86400;

    private readonly string $directory;
    private readonly string $usedDirectory;
    private readonly string $seasonalDirectory;
    private readonly LoggerInterface $logger;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;
    /** @var array<string, true>|null */
    private ?array $checked = null;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Time in the time zone of the booth, only given by tests
     */
    public function __construct(?LoggerInterface $logger = null, ?\Closure $clock = null)
    {
        // lib/boot.php sets the time zone of the booth (ui.local_timezone).
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
        $this->seasonalDirectory = PathUtility::getAbsolutePath(self::SEASONAL_DIRECTORY);
        $this->directory = PathUtility::getAbsolutePath(self::DIRECTORY);
        $this->usedDirectory = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'strips';
        $this->logger = $logger ?? LoggerService::getInstance()->getLogger('main');
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }

    /**
     * All designs that guests may use today. Broken ones are logged and left out. While an event runs, these are its
     * designs in their order, also if they are out of season or turned off for the shop. Strips and full sheets need
     * different paper, so they are never offered together.
     *
     * @return array<string, Design>
     */
    public function getDesigns(): array
    {
        $event = EventService::getInstance()->getRunning();
        if ($event !== null) {
            return self::filterByPaper($this->getDesignsOf($event['designs']));
        }
        $designs = [];
        foreach ($this->inspect() as $name => $inspection) {
            if ($inspection['reason'] !== null) {
                $this->logger->error('Strip design left out: ' . $name . ': ' . $inspection['reason']);
            } elseif ($inspection['design'] !== null && $inspection['isToday']) {
                $designs[$inspection['design']['id']] = $inspection['design'];
            } else {
                $this->logger->debug('Strip design is turned off or out of season.', ['id' => $name]);
            }
        }

        return self::filterByPaper($designs);
    }

    /**
     * Full sheets while the printer does not cut, and strips otherwise. If all designs need the other paper, all of
     * them stay, because guests must be able to start.
     *
     * @param array<string, Design> $designs
     * @return array<string, Design>
     */
    public static function filterByPaper(array $designs): array
    {
        $isFull = PrinterPaper::get() === PrinterPaper::FULL;
        $fitting = array_filter($designs, static fn (array $design): bool => ($design['sheetMode'] === self::FULL_SHEET) === $isFull);

        return $fitting === [] ? $designs : $fitting;
    }

    /**
     * @param list<string> $ids
     * @return array<string, Design>
     */
    private function getDesignsOf(array $ids): array
    {
        $designs = [];
        $groups = [];
        foreach ($ids as $id) {
            $inspection = $this->inspectOne($id);
            $design = $inspection['design'] ?? null;
            if ($design === null) {
                $this->logger->error('Strip design of the event left out: ' . $id . ': ' . ($inspection['reason'] ?? 'It is missing.'));
                continue;
            }
            if ($design['group'] !== null) {
                if (isset($groups[$design['group']][$design['shotCount']])) {
                    // Staff chose both, so guests see both, each with its own card.
                    $design['group'] = null;
                } else {
                    $groups[$design['group']][$design['shotCount']] = true;
                }
            }
            $designs[$design['id']] = $design;
        }

        return $designs;
    }

    /**
     * One design as in inspect(true), without a look at the other designs. Null if it is not there.
     *
     * @return Inspection|null
     */
    public function inspectOne(string $id): ?array
    {
        if (preg_match('/^[a-z0-9-]{1,40}$/D', $id) !== 1) {
            return null;
        }
        if (is_dir($this->directory . DIRECTORY_SEPARATOR . $id)) {
            return $this->inspectFolder($id, $this->directory, true, null);
        }

        return is_dir($this->seasonalDirectory . DIRECTORY_SEPARATOR . $id)
            ? $this->inspectFolder($id, $this->seasonalDirectory, true, $this->getChoices()[$id] ?? [])
            : null;
    }

    /**
     * All folders with a design, also those that are turned off or broken.
     *
     * "design" is null if the file cannot be used. "reason" says why guests do not see a design that is on.
     * A design that is turned off is only checked if $checkAll is true. Seasonal designs that are off are left out then.
     * "isToday" says if today is in the season of the design. Without a season, it always is.
     * An own design with the ID of a seasonal one takes its place.
     *
     * @return array<string, Inspection>
     */
    public function inspect(bool $checkAll = false): array
    {
        $today = ($this->clock)();
        $result = [];
        $groups = [];
        $choices = $this->getChoices();
        foreach (self::getFolders($this->directory) + self::getFolders($this->seasonalDirectory) as $name => $parent) {
            $name = (string) $name;
            $choice = $parent === $this->seasonalDirectory ? $choices[$name] ?? [] : null;
            if ($choice !== null && !$checkAll && ($choice['enabled'] ?? false) !== true) {
                continue;
            }
            $inspection = $this->inspectFolder($name, $parent, $checkAll, $choice);
            $design = $inspection['design'];
            $inspection['isToday'] = $design === null || self::isInSeason($design['season'], $today);
            // Designs that are never offered on the same day do not get in each other's way.
            if ($inspection['enabled'] && $inspection['isToday'] && $design !== null && $design['group'] !== null) {
                $other = $groups[$design['group']][$design['shotCount']] ?? null;
                if ($other !== null) {
                    $inspection['reason'] = '"' . $other . '" has the same group and shotCount.';
                } else {
                    $groups[$design['group']][$design['shotCount']] = $name;
                }
            }
            $result[$name] = $inspection;
        }

        return $result;
    }

    /**
     * Folders with designs, sorted by name.
     *
     * @return array<string, string> Name of the folder and its parent
     */
    private static function getFolders(string $directory): array
    {
        $names = is_dir($directory) ? @scandir($directory) : [];

        return array_fill_keys(
            array_filter($names ?: [], static fn (string $name): bool => !str_starts_with($name, '.') && is_dir($directory . DIRECTORY_SEPARATOR . $name)),
            $directory
        );
    }

    /**
     * What staff chose for the seasonal designs. Anything unknown in the file is ignored, so nothing is on by mistake.
     *
     * @return array<string, array{enabled?: bool, season?: ?Season}> No "season" stands for the dates in strip.json, null for all year
     */
    public function getChoices(): array
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . self::CHOICES;
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($path, false, null, 0, self::MAX_JSON_BYTES), true, 8);
        if (!is_array($data)) {
            $this->logger->error('The choices for the seasonal strip designs cannot be read: ' . self::CHOICES);

            return [];
        }
        $choices = [];
        foreach ($data as $id => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $choice = ['enabled' => ($entry['enabled'] ?? false) === true];
            if (array_key_exists('season', $entry)) {
                try {
                    $choice['season'] = $entry['season'] === null ? null : self::checkSeason($entry['season']);
                } catch (StripDesignException) {
                    $this->logger->error('Wrong dates for a seasonal strip design, its own dates are used: ' . $id);
                }
            }
            $choices[(string) $id] = $choice;
        }

        return $choices;
    }

    /**
     * True if this day is in the season. Both days count, and "from" after "to" goes past New Year.
     *
     * @param Season|null $season Null for all year
     */
    public static function isInSeason(?array $season, \DateTimeImmutable $day): bool
    {
        if ($season === null) {
            return true;
        }
        ['from' => $from, 'to' => $to] = $season;
        $isPastNewYear = $from > $to;
        if ($day->format('L') === '0') {
            // February ends a day earlier, so a season on February 29 is not skipped.
            [$from, $to] = str_replace('02-29', '02-28', [$from, $to]);
        }
        $today = $day->format('m-d');

        return $isPastNewYear ? $today >= $from || $today <= $to : $today >= $from && $today <= $to;
    }

    /**
     * Seconds until the next day begins at the booth. Until then, getMenu() stays the same if nobody changes a design.
     */
    public function getSecondsUntilTomorrow(): int
    {
        $now = ($this->clock)();

        return max(1, $now->modify('tomorrow')->getTimestamp() - $now->getTimestamp());
    }

    /**
     * What the page needs to show the designs, without server paths. "folder" is an ID of StripFolderService.
     *
     * @return list<array{id: string, name: string, group: ?string, shotCount: int, sheetMode: string, renderLayer: string, canvas: array{width: int, height: int}, slots: list<array<string, mixed>>, templateUrl: ?string, folder: ?string}>
     */
    public function getMenu(): array
    {
        $folderIds = StripFolderService::getInstance()->getFolderIds();

        return array_map(fn (array $design): array => [
            'id' => $design['id'],
            'name' => $design['name'],
            'group' => $design['group'],
            'shotCount' => $design['shotCount'],
            'sheetMode' => $design['sheetMode'],
            'renderLayer' => $design['renderLayer'],
            'canvas' => $design['canvas'],
            'slots' => self::withoutLinks($design['slots']),
            'templateUrl' => $design['template'] === null ? null : PathUtility::getPublicPath(
                (dirname($design['template'], 2) === $this->seasonalDirectory ? self::SEASONAL_DIRECTORY : self::DIRECTORY)
                . '/' . $design['id'] . '/' . rawurlencode(basename($design['template']))
            ) . '?v=' . substr((string) $design['templateHash'], 0, 12),
            'folder' => $folderIds[$design['id']] ?? null,
        ], array_values($this->getDesigns()));
    }

    /**
     * The requested design. Without a valid one, the only design of today, or null for collage.layout.
     *
     * The dates count when the menu opens, so guests keep the design that they chose right before midnight.
     *
     * @return Design|null
     */
    public function resolve(mixed $requestedId): ?array
    {
        $designs = $this->getDesigns();
        $isEvent = EventService::getInstance()->getRunning() !== null;
        if (is_string($requestedId) && $requestedId !== '') {
            if (isset($designs[$requestedId])) {
                return $designs[$requestedId];
            }
            $inspection = $isEvent ? null : $this->inspect()[$requestedId] ?? null;
            if ($inspection !== null && $inspection['design'] !== null && $inspection['enabled'] && $inspection['reason'] === null) {
                return $inspection['design'];
            }
        }
        // collage.layout does not belong to an event, so a page from before its start gets its first design.
        $design = $isEvent || count($designs) === 1 ? array_values($designs)[0] ?? null : null;
        if ($requestedId !== null && $requestedId !== '') {
            $this->logger->warning('Unknown strip design requested.', [
                'requested' => is_string($requestedId) ? substr($requestedId, 0, 40) : get_debug_type($requestedId),
                'used' => $design['id'] ?? 'collage.layout',
            ]);
        }

        return $design;
    }

    /**
     * The design of one strip, or null for collage.layout. The first call decides and keeps a copy, so
     * a strip stays the same when the design is changed or deleted while guests take their photos.
     * Hold the lock of the photo (FileLock) while calling this.
     *
     * @param string $photo File name of the finished strip
     * @return Design|null
     */
    public function forStrip(string $photo, mixed $requestedId, bool $isNew = false): ?array
    {
        $record = $isNew ? null : $this->readRecord($photo);
        if ($record !== null) {
            return $record['design'];
        }

        $design = $this->resolve($requestedId);
        if ($design !== null && $design['dates'] !== []) {
            // The day of the first photo. Midnight or a filter later does not change it.
            $design['day'] = ($this->clock)()->format('Y-m-d');
        }
        try {
            return $this->remember($photo, $design);
        } catch (\Exception $e) {
            $this->logger->error('Could not remember the design of a strip.', ['error' => $e->getMessage()]);

            return $design;
        }
    }

    /**
     * The design that a strip was made with. Null if it used collage.layout or is not known anymore.
     *
     * @return Design|null
     */
    public function recall(string $photo): ?array
    {
        return $this->readRecord($photo)['design'] ?? null;
    }

    /**
     * True if the booth made this picture as a strip or a collage, with or without a design. The record stays as long
     * as the picture.
     */
    public function hasRecord(string $photo): bool
    {
        return is_file($this->getRecordPath($photo));
    }

    /**
     * True if guests get whole prints without a cut now. Strips are never offered beside them.
     */
    public function hasWholePrints(): bool
    {
        return (array_values($this->getDesigns())[0]['sheetMode'] ?? null) === self::FULL_SHEET;
    }

    /**
     * True if the finished picture is a whole sheet with two strips, so the printer has to cut it.
     */
    public function isTwoUpSheet(string $photo): bool
    {
        return ($this->readUsedDesign($photo)['sheetMode'] ?? null) === self::TWO_UP_SHEET;
    }

    /**
     * How the prints of this photo are corrected because of its design. The design as it is now counts, so a better
     * correction also helps older strips. Null if the photo has no design, or if the design is gone.
     *
     * @return PrintCalibration|null
     */
    public function getPrintCalibration(string $photo): ?array
    {
        $id = $this->readUsedDesign($photo)['id'] ?? null;

        if (!is_string($id) || preg_match('/^[a-z0-9-]{1,40}$/D', $id) !== 1) {
            return null;
        }
        $isOwn = is_dir($this->directory . DIRECTORY_SEPARATOR . $id);
        if (!$isOwn && !is_dir($this->seasonalDirectory . DIRECTORY_SEPARATOR . $id)) {
            return null;
        }

        return $this->inspectFolder($id, $isOwn ? $this->directory : $this->seasonalDirectory, true, $isOwn ? null : [])['design']['printCalibration'] ?? null;
    }

    /**
     * What is known about the design of a photo, also if its picture is not kept anymore.
     *
     * @return array<string, mixed>
     */
    private function readUsedDesign(string $photo): array
    {
        // Versions with AI styles named the changed pictures after their strip.
        $photo = (string) preg_replace('/_ai_[a-z0-9-]+(?=\.\w+$)/D', '', $photo);
        try {
            $design = $this->getRecordFile($photo)->read()['design'] ?? null;
        } catch (\RuntimeException) {
            return [];
        }

        return is_array($design) ? $design : [];
    }

    /**
     * Settings of the collage section for this design. CollageConfigFactory replaces
     * the other settings that would change the look of the design.
     *
     * @param array<string, mixed> $collage
     * @param Design $design
     * @return array<string, mixed>
     */
    public static function applyTo(array $collage, array $design): array
    {
        return array_replace($collage, [
            // No layout file has this name, and it never starts with 2x, which would draw the strip twice.
            'layout' => 'strip:' . $design['id'],
            'limit' => $design['shotCount'],
            'placeholder' => false,
            'take_frame' => 'off',
            'strip' => self::toLayout($design),
        ]);
    }

    public static function formatDate(string $format, \DateTimeInterface $day): string
    {
        return $day->format(self::DATE_FORMATS[$format]);
    }

    /**
     * All characters that a format can have. The space for them is the same on every day, so the date does not
     * jump or change its height from one month to the next.
     */
    public static function getDateLetters(string $format): string
    {
        $months = array_map(static fn (int $month): string => self::formatDate($format, new \DateTimeImmutable('2000-' . $month . '-1')), range(1, 12));

        return implode('', array_unique(mb_str_split(implode('', $months) . '0123456789')));
    }

    /**
     * The design in the format of the layout files. "fit", "slots", "photos", "template", and "dates" are only
     * known to strip designs.
     *
     * The date is that of the strip, or today if the design does not belong to one.
     *
     * @param Design $design
     * @return array<string, mixed>
     */
    public static function toLayout(array $design): array
    {
        $layout = $design['canvas'] + [
            'background_color' => '#ffffff',
            'layout' => array_map(
                static fn (array $slot): array => array_map(strval(...), [$slot['x'], $slot['y'], $slot['w'], $slot['h'], 0]),
                $design['slots']
            ),
        ];
        if ($design['dates'] !== []) {
            $day = new \DateTimeImmutable($design['day'] ?? 'today');
            $layout['dates'] = array_map(static fn (array $date): array => array_replace($date, [
                'text' => self::formatDate($date['format'], $day),
                'letters' => self::getDateLetters($date['format']),
                'font' => PathUtility::getAbsolutePath(self::DATE_FONTS[$date['font']]),
            ]), $design['dates']);
        }
        if ($design['schemaVersion'] > 1) {
            return $layout + [
                'photos' => $design['shotCount'],
                'slots' => $design['slots'],
                'template' => $design['template'],
                'template_first' => $design['renderLayer'] === self::UNDERLAY,
            ];
        }

        // Version 1 has one slot per photo. Collage.php puts photo 1 into the first entry.
        $layout['fit'] = array_column($design['slots'], 'fit');
        if ($design['template'] !== null) {
            $layout['apply_frame'] = 'once';
            $layout['frame'] = $design['template'];
        }

        return $layout;
    }

    /**
     * The design as the content of a strip.json with version 3, or 4 with artwork, and all fields. StripDesignEditorService leaves out
     * what is not needed, and writes version 2 if a design has nothing new.
     *
     * @param Design $design
     * @return array<string, mixed>
     */
    public static function toData(array $design, bool $enabled): array
    {
        return [
            'schemaVersion' => $design['artwork'] === null ? 3 : 4,
            'id' => $design['id'],
            'name' => $design['name'],
            'enabled' => $enabled,
        ] + ($design['group'] === null ? [] : ['group' => $design['group']]) + ($design['season'] === null ? [] : ['season' => $design['season']]) + [
            'shotCount' => $design['shotCount'],
            'sheetMode' => $design['sheetMode'],
            'renderLayer' => $design['renderLayer'],
            'canvas' => $design['canvas'],
        ] + ($design['template'] === null ? [] : ['templateImage' => basename($design['template'])]) + [
            'slots' => $design['slots'],
        ] + ($design['dates'] === [] ? [] : ['dates' => $design['dates']]) + [
            'cutGuide' => $design['cutGuide'],
            'printCalibration' => $design['printCalibration'],
        ] + ($design['artwork'] === null ? [] : ['artwork' => $design['artwork']]);
    }

    /**
     * @param list<Slot> $slots
     * @return list<array<string, mixed>>
     */
    private static function withoutLinks(array $slots): array
    {
        return array_map(static fn (array $slot): array => array_diff_key($slot, self::SLOT_LINKS), $slots);
    }

    /**
     * Checks the content of a strip.json against docs/workflow.md.
     *
     * @param string $directory Folder with the picture of the design
     * @return Design Slots are sorted by photo number
     * @throws StripDesignException with the reason
     */
    public function validate(mixed $data, string $id, string $directory): array
    {
        self::assert(is_array($data) && !array_is_list($data), 'strip.json is not a valid JSON object.');
        self::assert(array_key_exists('schemaVersion', $data), 'schemaVersion is missing.');
        $schemaVersion = $data['schemaVersion'];
        self::assert(in_array($schemaVersion, [1, 2, 3, 4], true), 'schemaVersion must be 1, 2, 3, or 4.');
        $isFirstVersion = $schemaVersion === 1;
        $pictureField = $isFirstVersion ? 'overlayPng' : 'templateImage';
        self::checkFields(
            $data,
            ['schemaVersion', 'id', 'name', 'shotCount', 'canvas', 'slots', ...($isFirstVersion ? [] : ['sheetMode', 'renderLayer'])],
            ['enabled', 'group', 'season', 'dates', $pictureField, ...($schemaVersion < 3 ? [] : ['cutGuide', 'printCalibration']), ...($schemaVersion < 4 ? [] : ['artwork'])],
            ''
        );
        self::assert(is_string($data['id']) && preg_match('/^[a-z0-9-]{1,40}$/D', $data['id']) === 1, 'id must have 1 to 40 characters: a-z, 0-9, and -.');
        self::assert($data['id'] === $id, 'id must be the same as the folder name.');
        self::assert(is_bool($data['enabled'] ?? true), 'enabled must be true or false.');
        // The booth does not draw the items of the Template Editor, so StripArtwork checks them only before they are saved.
        self::assert(is_array($data['artwork'] ?? []), 'artwork must be an object.');
        foreach (['name', 'group'] as $field) {
            self::assert(
                !array_key_exists($field, $data) || (is_string($data[$field]) && trim($data[$field]) !== '' && preg_match('/^[^\p{Cc}]{1,40}$/Du', $data[$field]) === 1),
                $field . ' must have 1 to 40 characters.'
            );
        }

        $season = array_key_exists('season', $data) ? self::checkSeason($data['season']) : null;
        $shotCount = $data['shotCount'];
        self::assert(is_int($shotCount) && $shotCount >= 1 && $shotCount <= self::MAX_SHOTS, 'shotCount must be 1 to ' . self::MAX_SHOTS . '.');
        $sheetMode = $isFirstVersion ? self::SINGLE_STRIP : $data['sheetMode'];
        self::assert(
            is_string($sheetMode) && (isset(self::CANVAS[$sheetMode]) || ($sheetMode === self::FULL_SHEET && $schemaVersion > 2)),
            'sheetMode must be single-strip, two-up-sheet, or full-sheet (since version 3).'
        );
        $renderLayer = $isFirstVersion ? self::OVERLAY : $data['renderLayer'];
        self::assert($renderLayer === self::OVERLAY || $renderLayer === self::UNDERLAY, 'renderLayer must be overlay or underlay.');

        self::assert(is_array($data['canvas']), 'canvas must have width and height.');
        self::checkFields($data['canvas'], ['width', 'height'], [], 'canvas.');
        $canvas = self::checkCanvas($data['canvas'], $sheetMode);

        $slots = self::checkSlots($data['slots'], $shotCount, $canvas, $sheetMode, $schemaVersion);
        $dates = array_key_exists('dates', $data) ? self::checkDates($data['dates'], $canvas, $sheetMode) : [];
        $cutGuide = self::checkCutGuide($data['cutGuide'] ?? []);
        $printCalibration = self::checkPrintCalibration($data['printCalibration'] ?? []);
        $template = $templateHash = null;
        if (array_key_exists($pictureField, $data)) {
            [$template, $templateHash] = $this->checkTemplate($data[$pictureField], $pictureField, $directory, $canvas, $renderLayer === self::OVERLAY ? $slots : null);
        } else {
            self::assert($renderLayer === self::OVERLAY, 'templateImage is missing. An underlay needs it.');
        }

        // Finished strips know this number, so it must not change for designs with version 1.
        $content = $isFirstVersion
            ? [array_map(static fn (array $slot): array => array_slice($slot, 0, 6), $slots), $templateHash]
            : [self::withoutLinks($slots), $templateHash, $shotCount, $sheetMode, $renderLayer];
        if ($dates !== []) {
            $content[] = $dates;
        }

        return [
            'schemaVersion' => $schemaVersion,
            'id' => $id,
            'name' => $data['name'],
            'group' => $data['group'] ?? null,
            'season' => $season,
            'shotCount' => $shotCount,
            'sheetMode' => $sheetMode,
            'renderLayer' => $renderLayer,
            'canvas' => $canvas,
            'slots' => $slots,
            'dates' => $dates,
            'cutGuide' => $cutGuide,
            'printCalibration' => $printCalibration,
            'day' => null,
            'artwork' => $data['artwork'] ?? null,
            'template' => $template,
            'templateHash' => $templateHash,
            'version' => substr(hash('sha256', json_encode($content, JSON_THROW_ON_ERROR)), 0, 16),
        ];
    }

    /**
     * @return Season
     * @throws StripDesignException
     */
    public static function checkSeason(mixed $season): array
    {
        self::assert(is_array($season), 'season must have from and to.');
        self::checkFields($season, ['from', 'to'], [], 'season.');
        $days = [];
        foreach (['from', 'to'] as $field) {
            $day = $season[$field];
            // 2000 has a February 29.
            self::assert(
                is_string($day) && preg_match('/^(\d{2})-(\d{2})$/D', $day, $match) === 1 && checkdate((int) $match[1], (int) $match[2], 2000),
                'season.' . $field . ' must be a day in the form MM-DD.'
            );
            $days[$field] = $day;
        }

        return $days;
    }

    /**
     * @param array<mixed> $canvas
     * @return array{width: int, height: int}
     */
    private static function checkCanvas(array $canvas, string $sheetMode): array
    {
        $sizes = $sheetMode === self::FULL_SHEET ? self::FULL_CANVASES : [self::CANVAS[$sheetMode]];
        foreach ($sizes as $size) {
            if (($canvas['width'] ?? null) === $size['width'] && ($canvas['height'] ?? null) === $size['height']) {
                return $size;
            }
        }
        $names = array_map(static fn (array $size): string => $size['width'] . ' x ' . $size['height'], $sizes);

        throw new StripDesignException(StripDesignException::INVALID, 'canvas must be ' . implode(' or ', $names) . '.');
    }

    /**
     * @param array{width: int, height: int} $canvas
     * @return list<Slot>
     */
    private static function checkSlots(mixed $entries, int $shotCount, array $canvas, string $sheetMode, int $schemaVersion): array
    {
        $isFirstVersion = $schemaVersion === 1;
        $optional = match ($schemaVersion) {
            1 => [],
            2 => self::SLOT_DEFAULTS,
            default => self::SLOT_DEFAULTS + self::SLOT_LINKS,
        };
        self::assert(is_array($entries) && array_is_list($entries), 'slots must be a list.');
        if ($isFirstVersion) {
            self::assert(count($entries) === $shotCount, 'slots must have as many entries as shotCount.');
        } else {
            self::assert($entries !== [] && count($entries) <= self::MAX_SLOTS, 'slots must have 1 to ' . self::MAX_SLOTS . ' entries.');
        }
        $slots = [];
        foreach ($entries as $slot) {
            self::assert(is_array($slot), 'Each slot must be an object.');
            self::checkFields($slot, ['index', 'x', 'y', 'w', 'h', 'fit'], array_keys($optional), 'slots.');
            $slot += self::SLOT_DEFAULTS + self::SLOT_LINKS;
            ['index' => $index, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'fit' => $fit] = $slot;
            self::assert(is_int($index) && $index >= 1 && $index <= $shotCount, 'slots.index must be a number from 1 to shotCount.');
            self::checkBox($slot, $canvas, 'Slot ' . $index);
            self::assert($sheetMode !== self::TWO_UP_SHEET || $x >= self::CUT_X || $x + $w <= self::CUT_X, 'Slot ' . $index . ' must not cross the cut at x = ' . self::CUT_X . '.');
            self::assert($fit === 'cover' || $fit === 'contain', 'Slot ' . $index . ' needs the fit cover or contain.');
            foreach (['zoom' => [1, 4], 'panX' => [-100, 100], 'panY' => [-100, 100], 'rotation' => [-180, 180]] as $field => [$min, $max]) {
                $value = $slot[$field];
                self::assert((is_int($value) || is_float($value)) && $value >= $min && $value <= $max, 'Slot ' . $index . ' needs a ' . $field . ' from ' . $min . ' to ' . $max . '.');
            }
            self::assert(in_array($slot['flip'], ['none', 'horizontal', 'vertical', 'both'], true), 'Slot ' . $index . ' needs the flip none, horizontal, vertical, or both.');
            self::assert($slot['filter'] === null || (is_string($slot['filter']) && ImageFilterEnum::tryFrom($slot['filter']) !== null), 'Slot ' . $index . ' has an unknown filter.');
            foreach (array_keys(self::SLOT_LINKS) as $field) {
                self::assert($slot[$field] === null || is_string($slot[$field]), 'slots.' . $field . ' must be text.');
            }
            $slots[] = [
                'index' => $index, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'fit' => $fit,
                'zoom' => $slot['zoom'], 'panX' => $slot['panX'], 'panY' => $slot['panY'], 'rotation' => $slot['rotation'],
                'flip' => $slot['flip'], 'filter' => $slot['filter'], 'id' => $slot['id'], 'linkedSlotId' => $slot['linkedSlotId'],
            ];
        }
        self::checkLinks($slots, $sheetMode);
        $used = array_unique(array_column($slots, 'index'));
        self::assert(count($used) === $shotCount, 'slots.index must contain each number from 1 to shotCount' . ($isFirstVersion ? ' once.' : ' at least once.'));
        // Slots with the same photo keep their order.
        usort($slots, static fn (array $a, array $b): int => $a['index'] <=> $b['index']);

        return $slots;
    }

    /**
     * @param list<Slot> $slots
     */
    private static function checkLinks(array $slots, string $sheetMode): void
    {
        $byId = [];
        foreach ($slots as $slot) {
            $id = $slot['id'];
            if ($id !== null) {
                self::assert(preg_match('/^[a-z0-9-]{1,20}$/D', $id) === 1, 'slots.id must have 1 to 20 characters: a-z, 0-9, and -.');
                self::assert(!isset($byId[$id]), 'slots.id must be different for each slot.');
                $byId[$id] = $slot;
            }
        }
        foreach ($slots as $slot) {
            $link = $slot['linkedSlotId'];
            if ($link === null) {
                continue;
            }
            self::assert($sheetMode === self::TWO_UP_SHEET, 'slots.linkedSlotId is only for a two-up-sheet.');
            $other = $byId[$link] ?? null;
            self::assert($slot['id'] !== null && $other !== null && $other['linkedSlotId'] === $slot['id'], 'slots.linkedSlotId must be the id of a slot that links back.');
            self::assert($other['x'] < self::CUT_X !== $slot['x'] < self::CUT_X, 'Linked slots must be in different halves.');
            self::assert($other['index'] === $slot['index'], 'Linked slots must have the same index.');
        }
    }

    /**
     * @return array{safeZone: int}
     */
    private static function checkCutGuide(mixed $guide): array
    {
        self::assert(is_array($guide), 'cutGuide must have safeZone.');
        self::checkFields($guide, [], array_keys(self::CUT_GUIDE), 'cutGuide.');
        $safeZone = ($guide + self::CUT_GUIDE)['safeZone'];
        self::assert(is_int($safeZone) && $safeZone >= 0 && $safeZone <= self::MAX_SAFE_ZONE, 'cutGuide.safeZone must be 0 to ' . self::MAX_SAFE_ZONE . '.');

        return ['safeZone' => $safeZone];
    }

    /**
     * @return PrintCalibration
     */
    private static function checkPrintCalibration(mixed $calibration): array
    {
        self::assert(is_array($calibration), 'printCalibration must have offsetX, offsetY, and bleedScale.');
        self::checkFields($calibration, [], array_keys(self::PRINT_CALIBRATION), 'printCalibration.');
        ['offsetX' => $x, 'offsetY' => $y, 'bleedScale' => $scale] = $calibration + self::PRINT_CALIBRATION;
        $max = PrintSheetUtility::MAX_OFFSET;
        self::assert(is_int($x) && is_int($y) && abs($x) <= $max && abs($y) <= $max, 'printCalibration.offsetX and offsetY must be whole pixels from -' . $max . ' to ' . $max . '.');
        self::assert(
            (is_int($scale) || is_float($scale)) && $scale >= PrintSheetUtility::MIN_SCALE && $scale <= PrintSheetUtility::MAX_SCALE,
            'printCalibration.bleedScale must be ' . PrintSheetUtility::MIN_SCALE . ' to ' . PrintSheetUtility::MAX_SCALE . '.'
        );

        return ['offsetX' => $x, 'offsetY' => $y, 'bleedScale' => $scale];
    }

    /**
     * @param array{width: int, height: int} $canvas
     * @return list<DateBox>
     * @throws StripDesignException
     */
    private static function checkDates(mixed $entries, array $canvas, string $sheetMode): array
    {
        $max = $sheetMode === self::TWO_UP_SHEET ? 2 : 1;
        self::assert(is_array($entries) && array_is_list($entries) && $entries !== [] && count($entries) <= $max, 'dates must be a list with ' . ($max === 1 ? '1 entry.' : '1 or 2 entries.'));
        $dates = [];
        foreach ($entries as $date) {
            self::assert(is_array($date), 'Each date must be an object.');
            self::checkFields($date, ['x', 'y', 'w', 'h', 'font', 'color', 'align', 'format'], [], 'dates.');
            ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'font' => $font, 'color' => $color, 'align' => $align, 'format' => $format] = $date;
            self::checkBox($date, $canvas, 'The date', self::DATE_SIZE['minW'], self::DATE_SIZE['minH']);
            self::assert($h <= self::DATE_SIZE['maxH'], 'The date must be at most ' . self::DATE_SIZE['maxH'] . ' px high.');
            self::assert($sheetMode === self::FULL_SHEET || $x >= self::CUT_X || $x + $w <= self::CUT_X, 'The date must not cross the cut at x = ' . self::CUT_X . '.');
            self::assert(is_string($font) && isset(self::DATE_FONTS[$font]), 'dates.font must be dosis or script.');
            self::assert(is_string($color) && preg_match('/^#[0-9a-f]{6}$/Di', $color) === 1, 'dates.color must be # and six hex digits.');
            self::assert(in_array($align, ['left', 'center', 'right'], true), 'dates.align must be left, center, or right.');
            self::assert(is_string($format) && isset(self::DATE_FORMATS[$format]), 'dates.format must be long, short, or day.');
            $dates[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'font' => $font, 'color' => $color, 'align' => $align, 'format' => $format];
        }

        return $dates;
    }

    /**
     * @param array<mixed> $box
     * @param array{width: int, height: int} $canvas
     * @throws StripDesignException
     */
    public static function checkBox(array $box, array $canvas, string $name, int $minWidth = self::MIN_SLOT_SIZE, int $minHeight = self::MIN_SLOT_SIZE): void
    {
        [$x, $y, $w, $h] = [$box['x'] ?? null, $box['y'] ?? null, $box['w'] ?? null, $box['h'] ?? null];
        self::assert(is_int($x) && is_int($y) && is_int($w) && is_int($h), $name . ' needs whole pixels.');
        self::assert(
            $w >= $minWidth && $h >= $minHeight,
            $name . ' must be at least ' . $minWidth . ' px wide and ' . ($minWidth === $minHeight ? '' : $minHeight . ' px ') . 'high.'
        );
        // Compared without adding, so huge numbers cannot overflow.
        self::assert(
            $x >= 0 && $y >= 0 && $w <= $canvas['width'] && $h <= $canvas['height'] && $x <= $canvas['width'] - $w && $y <= $canvas['height'] - $h,
            $name . ' must be inside the canvas.'
        );
    }

    /**
     * @param array{enabled?: bool, season?: ?Season}|null $choice What staff chose for a seasonal design, or null for an own one
     * @return Inspection
     */
    private function inspectFolder(string $id, string $parent, bool $checkAll, ?array $choice): array
    {
        $content = $data = $design = $reason = null;
        $enabled = $choice === null || ($choice['enabled'] ?? false);
        try {
            self::assert(preg_match('/^[a-z0-9-]{1,40}$/D', $id) === 1, 'The folder name must have 1 to 40 characters: a-z, 0-9, and -.');
            $directory = $parent . DIRECTORY_SEPARATOR . $id;
            self::assert(realpath($directory) === realpath($parent) . DIRECTORY_SEPARATOR . $id, 'The folder must not be a link.');
            $content = self::readFile($directory, 'strip.json', self::MAX_JSON_BYTES);
            // Windows Notepad may add a byte order mark.
            $data = json_decode(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content, true, 8);
            $enabled = $choice === null ? !is_array($data) || ($data['enabled'] ?? null) !== false : ($choice['enabled'] ?? false);
            if ($enabled || $checkAll) {
                $design = $this->validate($data, $id, $directory);
                if ($choice !== null && array_key_exists('season', $choice)) {
                    $design['season'] = $choice['season'];
                }
            }
        } catch (\Throwable $e) {
            $reason = $e->getMessage();
        }

        return [
            'enabled' => $enabled,
            'token' => self::getToken($content),
            'data' => $data,
            'design' => $design,
            'reason' => $reason,
            'isSeasonal' => $choice !== null,
            'isToday' => true,
        ];
    }

    /**
     * Changes with every change of strip.json. A page sends it back, so it cannot replace what it never saw.
     */
    public static function getToken(?string $content): string
    {
        return $content === null ? 'none' : substr(hash('sha256', $content), 0, 32);
    }

    /**
     * Reads a file that really is in this folder.
     *
     * @param positive-int $maxBytes
     */
    private static function readFile(string $directory, string $name, int $maxBytes): string
    {
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        self::assert(is_file($path), $name . ' is missing.');
        self::assert(!is_link($path) && dirname((string) realpath($path)) === realpath($directory), $name . ' must not be a link.');
        $content = @file_get_contents($path, false, null, 0, $maxBytes + 1);
        self::assert($content !== false, $name . ' cannot be read.');
        self::assert(strlen($content) <= $maxBytes, $name . ' is larger than ' . (int) ($maxBytes / 1024) . ' KB.');

        return $content;
    }

    /**
     * @param array{width: int, height: int} $canvas
     * @param list<Slot>|null $slots Slots that must be see-through
     * @return array{string, string} Path and hash
     */
    private function checkTemplate(mixed $name, string $field, string $directory, array $canvas, ?array $slots): array
    {
        $isPngOnly = $slots !== null;
        self::assert(
            is_string($name) && preg_match('/^[\p{L}\p{N}_][\p{L}\p{M}\p{N}._ ()-]{0,99}\.' . ($isPngOnly ? 'png' : '(?:png|jpe?g)') . '$/Diu', $name) === 1,
            $field . ' must be the name of a ' . ($isPngOnly ? 'PNG' : 'PNG or JPG') . ' file in the same folder.'
        );
        $content = self::readFile($directory, $name, self::MAX_PICTURE_BYTES);
        $hash = hash('sha256', $content);
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        // Unpacking a sheet takes long, and each page and each strip asks for all designs.
        $key = hash('sha256', json_encode([$hash, $name, $canvas, array_map(static fn (array $slot): array => array_slice($slot, 0, 5), $slots ?? [])], JSON_THROW_ON_ERROR));
        if ($this->isChecked($key)) {
            return [$path, $hash];
        }

        $size = @getimagesizefromstring($content);
        $type = str_ends_with(strtolower($name), '.png') ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
        self::assert($size !== false && $size[2] === $type, $name . ' is not a ' . ($type === IMAGETYPE_PNG ? 'PNG' : 'JPG') . ' picture.');
        self::assert($size[0] === $canvas['width'] && $size[1] === $canvas['height'], $name . ' must be ' . $canvas['width'] . ' x ' . $canvas['height'] . ' px.');
        $image = @imagecreatefromstring($content);
        self::assert($image instanceof \GdImage, $name . ' is damaged.');
        foreach ($slots ?? [] as $slot) {
            self::assert(self::showsPhoto($image, $slot), $name . ' is not transparent where photo ' . $slot['index'] . ' shows.');
        }
        $this->rememberChecked($key);

        return [$path, $hash];
    }

    private function isChecked(string $key): bool
    {
        try {
            $this->checked ??= $this->getCheckedFile()->read();
        } catch (\RuntimeException) {
            $this->checked = [];
        }

        return isset($this->checked[$key]);
    }

    private function rememberChecked(string $key): void
    {
        try {
            FileUtility::createDirectory($this->usedDirectory);
            $this->checked = $this->getCheckedFile()->update(static fn (array $checked): array => array_slice([$key => true] + $checked, 0, self::MAX_CHECKED));
        } catch (\Exception $e) {
            // Checked again next time
            $this->logger->debug('Could not remember a checked picture.', ['error' => $e->getMessage()]);
        }
    }

    private function getCheckedFile(): ProtectedJsonFile
    {
        return new ProtectedJsonFile($this->usedDirectory . DIRECTORY_SEPARATOR . 'checked.php');
    }

    /**
     * At least a tenth of the slot has to be see-through, because rounded or decorated holes are fine.
     *
     * @param Slot $slot
     */
    private static function showsPhoto(\GdImage $image, array $slot): bool
    {
        $clear = 0;
        for ($row = 0; $row < 20; $row++) {
            for ($column = 0; $column < 20; $column++) {
                $color = (int) imagecolorat(
                    $image,
                    $slot['x'] + intdiv($slot['w'] * (2 * $column + 1), 40),
                    $slot['y'] + intdiv($slot['h'] * (2 * $row + 1), 40)
                );
                // 127 is fully transparent in GD.
                $clear += imagecolorsforindex($image, $color)['alpha'] >= 64 ? 1 : 0;
            }
        }

        return $clear >= 40;
    }

    /**
     * Unknown fields are refused, so a typing mistake in an optional field is noticed.
     *
     * @param array<mixed> $data
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function checkFields(array $data, array $required, array $optional, string $prefix): void
    {
        foreach ($required as $field) {
            self::assert(array_key_exists($field, $data), $prefix . $field . ' is missing.');
        }
        $unknown = array_diff(array_map(strval(...), array_keys($data)), $required, $optional);
        self::assert($unknown === [], 'Unknown field: ' . $prefix . substr((string) reset($unknown), 0, 40));
    }

    /**
     * @phpstan-assert true $condition
     */
    private static function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new StripDesignException(StripDesignException::INVALID, $message);
        }
    }

    /**
     * @return array{design: Design|null}|null Null if nothing usable is stored
     */
    private function readRecord(string $photo): ?array
    {
        try {
            $record = $this->getRecordFile($photo)->read();
        } catch (\RuntimeException) {
            return null;
        }
        if (!array_key_exists('design', $record)) {
            return null;
        }
        if ($record['design'] === null) {
            return ['design' => null];
        }
        $design = is_array($record['design']) ? $this->fromRecord($record['design']) : null;
        if ($design !== null && $design['templateHash'] !== null) {
            $design['template'] = $this->getTemplateCopy($design['templateHash'], (string) $design['template']);
            if (!is_file($design['template'])) {
                return null;
            }
        }

        return $design === null ? null : ['design' => $design];
    }

    /**
     * Records from before version 2 have "overlay" and "overlayHash", and slots with six fields.
     *
     * @param array<string, mixed> $record
     * @return Design|null Null if another version of the booth wrote something unknown
     */
    private function fromRecord(array $record): ?array
    {
        if (array_key_exists('overlayHash', $record)) {
            $record += [
                'schemaVersion' => 1,
                'sheetMode' => self::SINGLE_STRIP,
                'renderLayer' => self::OVERLAY,
                'canvas' => self::CANVAS[self::SINGLE_STRIP],
                'template' => $record['overlay'] ?? null,
                'templateHash' => $record['overlayHash'],
            ];
            unset($record['overlay'], $record['overlayHash']);
        }
        try {
            self::assert(in_array($record['schemaVersion'] ?? null, [1, 2], true) && is_int($record['shotCount'] ?? null) && is_string($record['sheetMode'] ?? null) && (isset(self::CANVAS[$record['sheetMode']]) || $record['sheetMode'] === self::FULL_SHEET), 'Unknown record.');
            self::assert(is_string($record['id'] ?? null) && is_string($record['name'] ?? null) && is_string($record['version'] ?? null), 'Unknown record.');
            $hash = $record['templateHash'] ?? null;
            self::assert($hash === null || (is_string($hash) && preg_match('/^[0-9a-f]{64}$/D', $hash) === 1), 'Unknown record.');
            $canvas = self::checkCanvas($record['canvas'] ?? self::CANVAS[$record['sheetMode']] ?? [], $record['sheetMode']);
            $dates = [];
            $day = null;
            if (($record['dates'] ?? []) !== []) {
                try {
                    // Without its day, the strip would get the date of today.
                    $day = $record['day'] ?? null;
                    self::assert(is_string($day) && \DateTimeImmutable::createFromFormat('!Y-m-d', $day) !== false, 'The day is missing.');
                    $dates = self::checkDates($record['dates'], $canvas, $record['sheetMode']);
                } catch (StripDesignException $e) {
                    $this->logger->error('A strip comes without its date.', ['error' => $e->getMessage()]);
                    $day = null;
                }
            }

            return [
                'schemaVersion' => $record['schemaVersion'],
                'id' => $record['id'],
                'name' => $record['name'],
                'group' => is_string($record['group'] ?? null) ? $record['group'] : null,
                // A strip keeps its design until it is done.
                'season' => null,
                'shotCount' => $record['shotCount'],
                'sheetMode' => $record['sheetMode'],
                'renderLayer' => ($record['renderLayer'] ?? '') === self::UNDERLAY ? self::UNDERLAY : self::OVERLAY,
                'canvas' => $canvas,
                'slots' => self::checkSlots(
                    $record['schemaVersion'] === 1 ? array_map(static fn (array $slot): array => array_slice($slot, 0, 6), $record['slots'] ?? []) : $record['slots'] ?? null,
                    $record['shotCount'],
                    $canvas,
                    $record['sheetMode'],
                    $record['schemaVersion']
                ),
                'dates' => $dates,
                'cutGuide' => self::CUT_GUIDE,
                // Prints use the design as it is then, see getPrintCalibration().
                'printCalibration' => self::PRINT_CALIBRATION,
                'day' => $day,
                'artwork' => null,
                'template' => $hash === null ? null : (string) ($record['template'] ?? ''),
                'templateHash' => $hash,
                'version' => $record['version'],
            ];
        } catch (\InvalidArgumentException|\TypeError) {
            return null;
        }
    }

    /**
     * @param Design|null $design
     * @return Design|null
     */
    private function remember(string $photo, ?array $design): ?array
    {
        FileUtility::createDirectory($this->usedDirectory);
        $this->removeExpired();
        if ($design !== null) {
            // Drawing needs nothing of version 3, and so the version of the booth before can finish this strip.
            $design = array_replace($design, ['schemaVersion' => min(2, $design['schemaVersion']), 'cutGuide' => self::CUT_GUIDE, 'printCalibration' => self::PRINT_CALIBRATION, 'artwork' => null]);
            $design['slots'] = array_map(static fn (array $slot): array => array_replace($slot, self::SLOT_LINKS), $design['slots']);
        }
        if ($design !== null && $design['template'] !== null) {
            $copy = $this->getTemplateCopy((string) $design['templateHash'], $design['template']);
            if (!is_file($copy)) {
                $temporary = $copy . '.' . bin2hex(random_bytes(4)) . '.tmp';
                if (!@copy($design['template'], $temporary) || hash_file('sha256', $temporary) !== $design['templateHash'] || !@rename($temporary, $copy)) {
                    @unlink($temporary);
                    throw new \RuntimeException('Failed to copy the picture of ' . $design['id'] . '.');
                }
            }
            // Strips from now on need it as long as their record.
            touch($copy);
            $design['template'] = $copy;
        }
        $record = $design === null ? null : array_diff_key($design, ['cutGuide' => 0, 'printCalibration' => 0, 'artwork' => 0]);
        if ($record !== null) {
            $record['slots'] = self::withoutLinks($design['slots']);
        }
        $this->getRecordFile($photo)->update(static fn (): array => ['design' => $record, 'photo' => $photo]);

        return $design;
    }

    private function getTemplateCopy(string $hash, string $template): string
    {
        return $this->usedDirectory . DIRECTORY_SEPARATOR . $hash . (str_ends_with(strtolower($template), '.png') ? '.png' : '.jpg');
    }

    private function getRecordFile(string $photo): ProtectedJsonFile
    {
        return new ProtectedJsonFile($this->getRecordPath($photo));
    }

    private function getRecordPath(string $photo): string
    {
        return $this->usedDirectory . DIRECTORY_SEPARATOR . hash('sha256', $photo) . '.php';
    }

    /**
     * A print still needs to know the design as long as the photo is there. Looked up once in 30 days for each photo.
     */
    private function isNeeded(string $recordFile): bool
    {
        try {
            $photo = (new ProtectedJsonFile($recordFile))->read()['photo'] ?? null;
        } catch (\RuntimeException) {
            return false;
        }

        return is_string($photo) && basename($photo) === $photo && is_file(FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $photo) && @touch($recordFile);
    }

    private function removeExpired(): void
    {
        // Pictures stay a day longer than the records that need them.
        foreach (['*.php' => self::MAX_AGE_SECONDS, '*.png' => self::MAX_AGE_SECONDS + 86400, '*.jpg' => self::MAX_AGE_SECONDS + 86400, '*.tmp' => 86400] as $pattern => $maxAge) {
            foreach (glob($this->usedDirectory . DIRECTORY_SEPARATOR . $pattern) ?: [] as $file) {
                $modified = @filemtime($file);
                if ($modified !== false && $modified < time() - $maxAge && !($pattern === '*.php' && $this->isNeeded($file))) {
                    @unlink($file);
                }
            }
        }
    }
}
