<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Collage;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Exception\DesignPackageException;
use Photobooth\Exception\StripDesignException;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Utility\CanvaFrameUtility;
use Photobooth\Utility\DesignPackage;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\SlugUtility;
use Photobooth\Utility\StripArtwork;
use Photobooth\Utility\StripTemplateUtility;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Changes the strip designs in private/strips. StripDesignService checks everything that is written.
 *
 * The seasonal designs of the app are only switched on or off, dated, and copied. Their choices are kept in
 * private/strips/seasonal.json, and their files are never changed.
 *
 * Imported and cut pictures wait in private/strips/.pictures until a design is saved with them. Their
 * names contain a hash of their content, so a picture never changes under the same name.
 *
 * IDs and picture names may come from a request. They are only used after they were found in a folder.
 *
 * All methods throw a StripDesignException. Its "reason" is one of its constants.
 *
 * @phpstan-import-type Season from StripDesignService
 * @phpstan-import-type Slot from StripDesignService
 * @phpstan-import-type Design from StripDesignService
 * @phpstan-import-type Inspection from StripDesignService
 * @phpstan-import-type SuggestedSlot from StripTemplateUtility
 * @phpstan-import-type Suggestion from StripTemplateUtility
 * @phpstan-type Picture array{name: string, url: string, original: string, originalUrl: string, sheetMode: string, renderLayer: string, canvas: array{width: int, height: int}, shotCount: int, slots: list<SuggestedSlot>, source: ?string, problem: ?string, front: string, cutLine: array{top: int, bottom: int, isStraight: bool, isCentered: bool}|null}
 * @phpstan-type Entry array{id: string, name: string, enabled: bool, used: bool, waitsForPaper: bool, isSeasonal: bool, isToday: bool, season: ?Season, reason: ?string, token: string, data: array<string, mixed>|null, templateUrl: ?string, original: ?string, originalUrl: ?string, artworkUrls: array<string, string>}
 * @phpstan-type Upload array{data: array<string, mixed>, existing: array{id: string, name: string, token: string, enabled: bool, isSeasonal: bool}|null, newName: string, isCovered: bool}
 */
class StripDesignEditorService
{
    private const FILE = 'strip.json';
    private const PICTURES = '.pictures';
    private const DELETED = '.deleted';
    private const LOCK = 'strip-designs';
    private const PICTURE_NAME = '/^(?:template-([0-9a-f]{16})|cut-([0-9a-f]{16})-[0-9a-f]{16})\.(?:png|jpg)$/D';
    /** Names that Windows keeps for devices */
    private const RESERVED_IDS = '/^(?:con|prn|aux|nul|com[0-9]|lpt[0-9])$/D';
    private const DAY = 86400;
    private const PICTURE_DAYS = 7;
    private const DELETED_DAYS = 30;

    private readonly string $directory;
    private readonly StripDesignService $designs;

    public function __construct(?StripDesignService $designs = null)
    {
        $this->directory = PathUtility::getAbsolutePath(StripDesignService::DIRECTORY);
        $this->designs = $designs ?? StripDesignService::getInstance();
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }

    /**
     * All designs, also those that are turned off or broken, sorted by ID. The own ones come first.
     *
     * "used" is true if guests can choose the design today. If it is on and not used, or broken, "reason" says why,
     * or "isToday" is false because of its dates.
     * "waitsForPaper" is true if it is on, but needs the other paper, see StripDesignService::filterByPaper().
     * "data" is the content for save(), always version 3 with all fields. It is null if the design is broken.
     *
     * @return list<Entry>
     */
    public function list(): array
    {
        $entries = [];
        $inspections = $this->designs->inspect(true);
        foreach ($inspections as $id => $inspection) {
            $entries[] = $this->describe((string) $id, $inspection, $inspections);
        }

        return $entries;
    }

    /**
     * @return Entry
     * @throws StripDesignException not_found
     */
    public function get(string $id): array
    {
        // Another design can be the reason why this one is not used.
        $inspections = $this->designs->inspect(true);
        $inspection = $inspections[$id] ?? null;
        self::assert($inspection !== null, StripDesignException::NOT_FOUND, 'This design does not exist anymore.');

        return $this->describe($id, $inspection, $inspections);
    }

    /**
     * Keeps a copy of an uploaded PNG or JPG in the size of a strip or a sheet, and suggests how to use it.
     *
     * @param string $file Path of the upload. The caller made sure that it is one.
     * @param bool $isFullSheet True for the whole paper without a cut. No boxes are suggested then.
     * @return Picture "name" is the templateImage for save(), cutOut(), suggestSlots(), and renderPreview()
     * @throws StripDesignException picture_type, picture_damaged, picture_too_large, picture_too_small, picture_shape, storage
     */
    public function importTemplate(string $file, bool $isFullSheet = false): array
    {
        ['image' => $image, 'isUnchanged' => $isUnchanged, 'extension' => $extension] = StripTemplateUtility::open($file, $isFullSheet);
        $name = $this->addPicture(
            static fn (string $temporary): bool => $isUnchanged ? @copy($file, $temporary) : StripTemplateUtility::savePng($image, $temporary),
            'template-',
            $isUnchanged ? $extension : 'png'
        );

        return $this->describePicture($name, $this->directory . DIRECTORY_SEPARATOR . self::PICTURES, $image, isFullSheet: $isFullSheet);
    }

    /**
     * Keeps a copy of an uploaded picture for the Template Editor.
     *
     * @param string $file Path of the upload. The caller made sure that it is one.
     * @return array{name: string, url: string, width: int, height: int} "name" is for the artwork of save()
     * @throws StripDesignException picture_type, picture_damaged, picture_too_large, storage
     */
    public function importArtworkPicture(string $file): array
    {
        $picture = StripTemplateUtility::openAny($file, StripArtwork::MAX_SIDE);
        $isPng = $picture['extension'] === 'png';
        // Always saved again, so nothing else in the file is kept, for example the place of a photo.
        $name = $this->addPicture(
            static fn (string $temporary): bool => $isPng ? StripTemplateUtility::savePng($picture['image'], $temporary) : @imagejpeg($picture['image'], $temporary, 95),
            'art-',
            $picture['extension']
        );

        return ['name' => $name, 'url' => $this->getUrl($this->getPictureDirectory(), $name), 'width' => imagesx($picture['image']), 'height' => imagesy($picture['image'])];
    }

    /**
     * Fonts that staff have uploaded, for the Template Editor.
     *
     * @return array<string, string> Name of the file and its address
     */
    public function getOwnFonts(): array
    {
        $fonts = [];
        foreach (self::scan(PathUtility::getAbsolutePath('private/fonts')) as $name) {
            if (preg_match('/\.ttf$/Di', $name) === 1) {
                $fonts[$name] = PathUtility::getPublicPath('private/fonts/' . rawurlencode($name));
            }
        }

        return $fonts;
    }

    /**
     * A design as a file: a ZIP with strip.json and the template, or only the template to change it in another program.
     *
     * The ZIP has nothing that belongs to this booth: the design is off, and a seasonal one has its original dates.
     *
     * @param bool $isForOlderVersion Leaves out everything that booths before 1.4.0 do not know. It changes no picture.
     * @return array{name: string, type: string, content: string} Name for the download, media type, and content
     * @throws StripDesignException invalid, not_found, picture_missing
     */
    public function export(string $id, bool $isPictureOnly, bool $isForOlderVersion = false): array
    {
        $inspection = $this->designs->inspect(true)[$id] ?? null;
        self::assert($inspection !== null, StripDesignException::NOT_FOUND, 'This design does not exist anymore.');
        $design = $inspection['design'];
        self::assert($design !== null, StripDesignException::INVALID, (string) $inspection['reason']);
        $content = $extension = null;
        if ($design['template'] !== null) {
            $content = @file_get_contents($design['template']);
            self::assert($content !== false && hash('sha256', $content) === $design['templateHash'], StripDesignException::PICTURE_MISSING, 'The picture was changed just now.');
            $extension = str_ends_with(strtolower($design['template']), '.png') ? 'png' : 'jpg';
        }
        if ($isPictureOnly) {
            self::assert($content !== null, StripDesignException::PICTURE_MISSING, 'This design has no picture.');

            return ['name' => 'strip-' . $id . '.' . $extension, 'type' => $extension === 'png' ? 'image/png' : 'image/jpeg', 'content' => $content];
        }
        if ($inspection['isSeasonal']) {
            $design['season'] = is_array($inspection['data']) && isset($inspection['data']['season']) ? StripDesignService::checkSeason($inspection['data']['season']) : null;
        }
        $isForOlderVersion = $isForOlderVersion && $design['sheetMode'] !== StripDesignService::FULL_SHEET;
        $artwork = $design['artwork'] === null || $isForOlderVersion ? null : StripArtwork::check($design['artwork']);
        $design['artwork'] = $artwork;
        $data = StripDesignService::toData($design, false);
        $pictures = [];
        if ($content !== null) {
            // Pictures that were added by hand can have names that a design file does not allow.
            $data['templateImage'] = 'template.' . $extension;
            $pictures[$data['templateImage']] = $content;
        }
        foreach ($artwork === null ? [] : StripArtwork::getPictures($artwork) as $picture) {
            $file = @file_get_contents($this->getFolder($id, $inspection['isSeasonal']) . DIRECTORY_SEPARATOR . $picture);
            self::assert($file !== false, StripDesignException::PICTURE_MISSING, 'A picture of the design is missing: ' . $picture);
            $pictures[$picture] = $file;
        }
        if ($isForOlderVersion) {
            $data = self::withoutNewFields($data);
        }

        return [
            'name' => 'strip-' . $id . '.zip',
            'type' => 'application/zip',
            'content' => DesignPackage::create(self::FILE, self::withoutDefaults($data), $pictures),
        ];
    }

    /**
     * Checks an uploaded design file and keeps its picture. Nothing is changed until save() gets the data.
     *
     * "data" is for save(), and always turned off. It has an ID if that can be kept.
     * "existing" is the design with the ID of the file, or null. With its token and ID, save() replaces it. A seasonal
     * one cannot be replaced.
     * "newName" is for adding it beside the existing one: without an ID, and with this name as "group" if there is a group.
     * So the versions with 3 and 4 photos of a seasonal design come together again.
     * "isCovered" is true if the picture covers the photos, so they were put in front of it.
     *
     * @param string $file Path of the upload. The caller made sure that it is one.
     * @return Upload
     * @throws DesignPackageException
     * @throws StripDesignException invalid, picture_damaged, picture_too_large, picture_too_small, picture_shape, storage
     */
    public function readPackage(string $file): array
    {
        $package = DesignPackage::open($file, self::FILE, 4);
        $data = $package->data;
        if (($data['schemaVersion'] ?? null) === 1) {
            $data = array_replace($data, ['schemaVersion' => 2, 'sheetMode' => StripDesignService::SINGLE_STRIP, 'renderLayer' => StripDesignService::OVERLAY]);
            if (array_key_exists('overlayPng', $data)) {
                $data['templateImage'] = $data['overlayPng'];
                unset($data['overlayPng']);
            }
        }
        $picture = $data['templateImage'] ?? null;
        self::assert($picture === null || is_string($picture), StripDesignException::INVALID, 'templateImage must be the name of a PNG or JPG file.');
        $artwork = isset($data['artwork']) ? StripArtwork::check($data['artwork']) : null;
        $artworkPictures = $artwork === null ? [] : StripArtwork::getPictures($artwork);
        $package->expectPictures([...($picture === null ? [] : [$picture]), ...$artworkPictures]);
        if ($artwork !== null) {
            $names = [];
            foreach ($artworkPictures as $name) {
                $names[$name] = $this->unpack($package, $name, fn (string $file): string => $this->importArtworkPicture($file)['name']);
            }
            $data['artwork'] = StripArtwork::renamePictures($artwork, $names);
        }
        if ($picture !== null) {
            $data['templateImage'] = $this->savePictureAgain($package, $picture, ($data['sheetMode'] ?? null) === StripDesignService::FULL_SHEET);
        }
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        ['design' => $design, 'isCovered' => $isCovered] = $this->fitLayer($data, $id, $this->getPictureDirectory());
        $data = StripDesignService::toData($design, false);

        $inspections = $this->designs->inspect(true);
        $inspection = $inspections[$id] ?? null;
        $existing = $inspection === null ? null : $this->describe($id, $inspection, $inspections);
        if ($existing === null && preg_match(self::RESERVED_IDS, $id) === 1) {
            unset($data['id']);
        }

        return [
            'data' => $data,
            'existing' => $existing === null ? null : array_intersect_key($existing, ['id' => 0, 'name' => 0, 'token' => 0, 'enabled' => 0, 'isSeasonal' => 0]),
            'newName' => $existing === null ? $design['name'] : $this->createCopyName($design['name'], $design['group'] === null ? null : $design['shotCount']),
            'isCovered' => $isCovered,
        ];
    }

    /**
     * An own design with another picture and the same boxes, dates, and settings. Nothing is changed until save() gets the data.
     *
     * @param string $picture Name of an imported picture
     * @return array{data: array<string, mixed>, isCovered: bool} "isCovered" as in readPackage()
     * @throws StripDesignException invalid, not_found, picture_missing, picture_damaged, picture_format
     */
    public function proposePicture(string $id, string $picture): array
    {
        $inspection = $this->designs->inspect(true)[$id] ?? null;
        self::assert($inspection !== null, StripDesignException::NOT_FOUND, 'This design does not exist anymore.');
        self::assert(!$inspection['isSeasonal'], StripDesignException::INVALID, 'A design of the app cannot be changed. Make a copy.');
        self::assert($inspection['design'] !== null, StripDesignException::INVALID, (string) $inspection['reason']);
        [$image, $path] = $this->openPicture($picture, $id);
        $canvas = $inspection['design']['canvas'];
        self::assert([imagesx($image), imagesy($image)] === array_values($canvas), StripDesignException::PICTURE_FORMAT, 'The picture must be ' . $canvas['width'] . ' x ' . $canvas['height'] . ' px.');
        unset($image);
        // The items of the Template Editor do not belong to another picture.
        $before = array_replace($inspection['design'], ['artwork' => null]);
        $data = array_replace(StripDesignService::toData($before, $inspection['enabled']), ['templateImage' => $picture]);
        ['design' => $design, 'isCovered' => $isCovered] = $this->fitLayer($data, $id, dirname($path));

        return ['data' => StripDesignService::toData($design, $inspection['enabled']), 'isCovered' => $isCovered];
    }

    /**
     * Boxes for the photos around the see-through areas of a picture, or around the empty photo frames of Canva.
     * shotCount is 0 if there are none.
     *
     * @param string $picture Name of an imported, cut, or saved picture
     * @param string $id Design with the picture, or empty for a new one
     * @return Suggestion See StripTemplateUtility::suggestSlots()
     * @throws StripDesignException picture_missing, picture_damaged
     */
    public function suggestSlots(string $picture, string $id = ''): array
    {
        return self::explain(StripTemplateUtility::suggestSlots($this->openPicture($picture, $id)[0]), $picture);
    }

    /**
     * Makes the empty photo frames of Canva see-through, with their round corners and soft edges, and saves the result
     * as a new picture. The given picture stays as it is.
     *
     * @param string $picture As for cutOut()
     * @return Picture "front" is "kept" if artwork in front of a frame stays there, or "lost" if it was cut off
     * @throws StripDesignException no_area, picture_missing, picture_damaged, storage
     */
    public function cutFrames(string $picture, string $id = ''): array
    {
        [$source, $path] = $this->openPicture($picture, $id);
        $image = StripTemplateUtility::prepareForCutting($source);
        unset($source);
        $suggestion = StripTemplateUtility::cutFrames($image);
        self::assert($suggestion !== null, StripDesignException::NO_AREA, 'The picture has no empty photo frames that can be told apart.');

        return $this->addCutPicture($image, $picture, $path, $suggestion);
    }

    /**
     * Makes photo areas see-through and saves the result as a new picture. The given picture stays as it is.
     *
     * @param string $picture Name of an imported, cut, or saved picture. Use "original" to start again.
     * @param mixed $boxes List of x, y, w, and h in pixels of the canvas, for example the slots
     * @param bool $isColor False for whole boxes. True for the largest connected area in the main color of each box.
     * @param int $radius Corner radius of whole boxes in pixels, 0 to 900
     * @param int $tolerance Allowed difference to the main color, 0 to 100 percent
     * @param string $id Design with the picture, or empty for a new one
     * @return Picture
     * @throws StripDesignException invalid, no_area, picture_missing, picture_damaged, storage
     */
    public function cutOut(string $picture, mixed $boxes, bool $isColor = false, int $radius = 0, int $tolerance = 12, string $id = ''): array
    {
        [$source, $path] = $this->openPicture($picture, $id);
        self::assert(is_array($boxes) && array_is_list($boxes) && $boxes !== [] && count($boxes) <= StripDesignService::MAX_SLOTS, StripDesignException::INVALID, 'Between 1 and ' . StripDesignService::MAX_SLOTS . ' boxes are needed.');
        self::assert($radius >= 0 && $radius <= 900, StripDesignException::INVALID, 'The radius must be 0 to 900 px.');
        self::assert($tolerance >= 0 && $tolerance <= 100, StripDesignException::INVALID, 'The tolerance must be 0 to 100 percent.');
        $areas = [];
        foreach ($boxes as $number => $box) {
            self::assert(is_array($box), StripDesignException::INVALID, 'Box ' . $number + 1 . ' must be an object.');
            StripDesignService::checkBox($box, ['width' => imagesx($source), 'height' => imagesy($source)], 'Box ' . $number + 1);
            $areas[] = ['x' => (int) $box['x'], 'y' => (int) $box['y'], 'w' => (int) $box['w'], 'h' => (int) $box['h']];
        }

        $image = StripTemplateUtility::prepareForCutting($source);
        unset($source);
        foreach ($areas as $number => $box) {
            if ($isColor) {
                self::assert(StripTemplateUtility::cutColor($image, $box, $tolerance), StripDesignException::NO_AREA, 'Box ' . $number + 1 . ' has no area in one color.');
            } else {
                StripTemplateUtility::cutBox($image, $box, $radius);
            }
        }

        return $this->addCutPicture($image, $picture, $path);
    }

    /**
     * @param string $picture The picture that was cut
     * @param Suggestion|null $suggestion Boxes, or null to look for the holes
     * @return Picture
     */
    private function addCutPicture(\GdImage $image, string $picture, string $path, ?array $suggestion = null): array
    {
        // The picture that everything was cut from is kept, so staff can start again.
        $original = self::getOriginalHash($picture);
        if ($original === null) {
            $name = $this->addPicture(static fn (string $temporary): bool => @copy($path, $temporary), 'template-', str_ends_with(strtolower($path), '.png') ? 'png' : 'jpg');
            $original = (string) self::getOriginalHash($name);
        } else {
            foreach ($this->getRelatedPictures($picture, dirname($path)) as $related) {
                $this->copyPicture(dirname($path) . DIRECTORY_SEPARATOR . $related, $this->getPictureDirectory());
            }
        }
        $name = $this->addPicture(static fn (string $temporary): bool => StripTemplateUtility::savePng($image, $temporary), 'cut-' . $original . '-', 'png');

        return $this->describePicture($name, $this->directory . DIRECTORY_SEPARATOR . self::PICTURES, $image, $suggestion);
    }

    /**
     * The finished strip or sheet with sample photos and the date of today, drawn by the renderer of the booth.
     * PrintSheetUtility::create() makes the print sheet from it.
     *
     * @param mixed $data Content of a strip.json, saved or not. ID and name may be missing.
     * @param list<\GdImage|string>|null $photos Pictures or their server paths, one per photo. Null for the sample photos.
     * @param ImageFilterEnum|null $filter Filter that guests choose
     * @throws StripDesignException invalid, picture_missing
     */
    public function renderPreview(mixed $data, ?array $photos = null, ?ImageFilterEnum $filter = null): \GdImage
    {
        self::assert(is_array($data), StripDesignException::INVALID, 'The design must be an object.');
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        $data = ['id' => 'preview', 'name' => 'Preview'] + $data + ['schemaVersion' => 3];
        $design = $this->designs->validate($data, 'preview', $this->findFolderOf($data, $id));

        $config = ConfigurationService::getInstance()->getConfiguration();
        $config['collage'] = StripDesignService::applyTo($config['collage'], $design);
        $rendered = Collage::renderCollagePreview(
            $config,
            $photos ?? ImageUtility::getDemoImages($design['shotCount'], random: false),
            $filter,
            CollageConfigFactory::fromConfig($config)
        );
        if ($rendered === false) {
            throw new \RuntimeException('Failed to draw the preview.');
        }

        return $rendered[0];
    }

    /**
     * Adds or replaces a design. Files with version 1 become version 2, or a later one if the design needs it.
     *
     * @param mixed $data Content of a strip.json with version 2 to 4. Without an ID, a new design gets one from its name.
     * @param string|null $token "token" of the design as it was opened, or null for a new design
     * @param bool $isOldKept True to keep the old version for 30 days, like a deleted design
     * @return Entry
     * @throws StripDesignException invalid, picture_missing, exists, not_found, stale, storage
     */
    public function save(mixed $data, ?string $token = null, bool $isOldKept = false): array
    {
        self::assert(is_array($data), StripDesignException::INVALID, 'The design must be an object.');
        $data += ['schemaVersion' => 3];
        self::assert(in_array($data['schemaVersion'], [2, 3, 4], true), StripDesignException::INVALID, 'schemaVersion must be 2, 3, or 4.');
        if (isset($data['artwork'])) {
            $data['artwork'] = StripArtwork::check($data['artwork']);
        }
        if ($token === null || $isOldKept) {
            $this->removeOldFiles();
        }

        return $this->locked(function () use ($data, $token, $isOldKept): array {
            $id = $data['id'] ?? '';
            if ($token === null && $id === '') {
                $id = $data['id'] = $this->createId($data['name'] ?? '');
            }
            self::assert(is_string($id) && preg_match('/^[a-z0-9-]{1,40}$/D', $id) === 1, StripDesignException::INVALID, 'id must have 1 to 40 characters: a-z, 0-9, and -.');
            if ($token === null) {
                self::assert(preg_match(self::RESERVED_IDS, $id) !== 1, StripDesignException::INVALID, 'Windows does not allow this ID.');
                self::assert(!file_exists($this->directory . DIRECTORY_SEPARATOR . $id) && !$this->isSeasonalId($id), StripDesignException::EXISTS, 'There is already a design with this ID.');
            } else {
                $this->checkToken($id, $token);
            }

            $source = $this->findFolderOf($data, $token === null ? '' : $id);
            $design = $this->designs->validate($data, $id, $source);
            // The page for the photo boxes only knows strips.
            self::assert($design['sheetMode'] !== StripDesignService::FULL_SHEET || $design['artwork'] !== null, StripDesignException::INVALID, 'A full-sheet needs the items of the Template Editor.');
            $json = self::encode(StripDesignService::toData($design, $data['enabled'] ?? true));
            self::assert(strlen($json) <= StripDesignService::MAX_JSON_BYTES, StripDesignException::INVALID, 'The design has too many items.');
            $pictures = $this->getFiles($design, $source, $token === null ? '' : $id);
            if ($token === null) {
                $this->createFolder($id, $json, $pictures);
            } else {
                if ($isOldKept) {
                    $this->keepOldVersion($id);
                }
                $this->replaceContent($id, $json, $pictures);
            }

            return $this->get($id);
        });
    }

    /**
     * A copy with its own ID. It is turned off, because guests could not tell the two apart.
     *
     * A copy of a seasonal design gets a group with its own name. So copies of its versions with 3 and 4 photos
     * belong together if they get the same name, and the originals can stay on.
     *
     * @param string $name Name of the copy, or empty for the old name with a number
     * @return Entry
     * @throws StripDesignException invalid, not_found, storage
     */
    public function duplicate(string $id, string $name = ''): array
    {
        return $this->locked(function () use ($id, $name): array {
            $inspection = $this->designs->inspect(true)[$id] ?? null;
            self::assert($inspection !== null, StripDesignException::NOT_FOUND, 'This design does not exist anymore.');
            $design = $inspection['design'];
            self::assert($design !== null, StripDesignException::INVALID, 'A broken design cannot be copied. ' . $inspection['reason']);

            $source = $this->getFolder($id, $inspection['isSeasonal']);
            $design['name'] = $name === '' ? $this->createCopyName($design['name']) : $name;
            $design['id'] = $this->createId($design['name']);
            $design['group'] = $inspection['isSeasonal'] ? $design['name'] : $design['group'];
            $data = StripDesignService::toData($design, false);
            $this->designs->validate($data, $design['id'], $source);
            $this->createFolder($design['id'], self::encode($data), $this->getFiles($design, $source, $id));

            return $this->get($design['id']);
        });
    }

    /**
     * Turns a design on or off. Only a design without mistakes can be turned on.
     *
     * @return Entry
     * @throws StripDesignException invalid, not_found, stale, storage
     */
    public function setEnabled(string $id, bool $isEnabled, string $token): array
    {
        return $this->locked(function () use ($id, $isEnabled, $token): array {
            $inspection = $this->checkToken($id, $token);
            self::assert(!$isEnabled || $inspection['design'] !== null, StripDesignException::INVALID, (string) $inspection['reason']);
            $this->change($id, $inspection['data'], ['enabled' => $isEnabled]);

            return $this->get($id);
        });
    }

    /**
     * Sets the days on which guests can choose an own design, every year.
     *
     * @param mixed $season "from" and "to" in the form MM-DD, or null for all year
     * @return Entry
     * @throws StripDesignException invalid, not_found, stale, storage
     */
    public function setSeason(string $id, mixed $season, string $token): array
    {
        $season = $season === null ? null : StripDesignService::checkSeason($season);

        return $this->locked(function () use ($id, $season, $token): array {
            $this->change($id, $this->checkToken($id, $token)['data'], ['season' => $season]);

            return $this->get($id);
        });
    }

    /**
     * Turns seasonal designs on or off together, or sets their dates. Broken ones are not turned on.
     *
     * Without tokens, because all pages may change these few choices, and the last one counts.
     *
     * @param mixed $ids List of IDs of seasonal designs
     * @param array{enabled?: bool, season?: mixed} $changes "season" as in setSeason()
     * @throws StripDesignException invalid, not_found, storage
     */
    public function changeSeasonal(mixed $ids, array $changes): void
    {
        self::assert(is_array($ids) && array_is_list($ids) && $ids !== [], StripDesignException::INVALID, 'A list of designs is needed.');
        if (isset($changes['season'])) {
            $changes['season'] = StripDesignService::checkSeason($changes['season']);
        }
        $this->locked(function () use ($ids, $changes): void {
            $inspections = $this->designs->inspect(true);
            // Choices for designs of another version of the app are kept.
            $choices = $this->designs->getChoices();
            foreach ($ids as $id) {
                $inspection = is_string($id) ? $inspections[$id] ?? null : null;
                self::assert($inspection !== null && $inspection['isSeasonal'], StripDesignException::NOT_FOUND, 'This design does not exist anymore.');
                if (($changes['enabled'] ?? false) === false || $inspection['design'] !== null) {
                    $choices[$id] = array_replace($choices[$id] ?? ['enabled' => false], $changes);
                }
            }
            ksort($choices);
            self::replaceFile($this->directory . DIRECTORY_SEPARATOR . StripDesignService::CHOICES, self::encode($choices));
        });
    }

    /**
     * Removes a design. Its folder is kept in private/strips/.deleted for 30 days.
     *
     * @throws StripDesignException not_found, stale, storage
     */
    public function delete(string $id, string $token): void
    {
        $this->removeOldFiles();
        $this->locked(function () use ($id, $token): void {
            $this->checkToken($id, $token);
            self::move($this->directory . DIRECTORY_SEPARATOR . $id, $this->getDeletedFolder($id));
        });
    }

    private function getDeletedFolder(string $id): string
    {
        $directory = $this->directory . DIRECTORY_SEPARATOR . self::DELETED;
        FileUtility::createDirectory($directory);

        return $directory . DIRECTORY_SEPARATOR . time() . '-' . bin2hex(random_bytes(3)) . '-' . $id;
    }

    /**
     * Copies the design to the deleted ones. The design itself stays in its place until its new strip.json is
     * there, so after a power cut the booth has either the old or the new one.
     */
    private function keepOldVersion(string $id): void
    {
        $source = $this->directory . DIRECTORY_SEPARATOR . $id;
        // Removed after a day if the copy is not finished
        $copy = $this->directory . DIRECTORY_SEPARATOR . '.new-' . bin2hex(random_bytes(6));
        FileUtility::createDirectory($copy);
        try {
            foreach (self::scan($source) as $name) {
                $file = $source . DIRECTORY_SEPARATOR . $name;
                if (is_file($file) && !is_link($file) && !str_ends_with($name, '.tmp')) {
                    $this->copyPicture($file, $copy);
                }
            }
            self::move($copy, $this->getDeletedFolder($id));
        } catch (\Throwable $e) {
            (new Filesystem())->remove($copy);
            throw $e;
        }
    }

    /**
     * Checks a design. If the picture would cover the photos, they are put in front of it.
     *
     * @param array<string, mixed> $data
     * @return array{design: Design, isCovered: bool}
     */
    private function fitLayer(array $data, string $id, string $folder): array
    {
        try {
            return ['design' => $this->designs->validate($data, $id, $folder), 'isCovered' => false];
        } catch (StripDesignException $e) {
            if (($data['renderLayer'] ?? null) !== StripDesignService::OVERLAY || !isset($data['templateImage'])) {
                throw $e;
            }
        }
        try {
            // Only the layer differs, so if this works, the picture has no holes for the photos.
            return ['design' => $this->designs->validate(array_replace($data, ['renderLayer' => StripDesignService::UNDERLAY]), $id, $folder), 'isCovered' => true];
        } catch (StripDesignException) {
            throw $e;
        }
    }

    /**
     * Unpacks a picture and saves what can be seen on it as a new file, so nothing else in the file is kept.
     * It becomes a PNG, because a JPG would lose quality each time.
     */
    private function savePictureAgain(DesignPackage $package, string $name, bool $isFullSheet): string
    {
        $image = $this->unpack($package, $name, static fn (string $file): \GdImage => StripTemplateUtility::open($file, $isFullSheet)['image']);

        return $this->addPicture(static fn (string $temporary): bool => StripTemplateUtility::savePng($image, $temporary), 'template-', 'png');
    }

    /**
     * @template T
     * @param \Closure(string): T $read Gets the path of the unpacked picture, which is deleted afterwards
     * @return T
     */
    private function unpack(DesignPackage $package, string $name, \Closure $read): mixed
    {
        $file = $this->getPictureDirectory() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $package->extract($name, $file);

            return $read($file);
        } finally {
            @unlink($file);
        }
    }

    /**
     * @param Inspection $inspection
     * @param array<string, Inspection> $inspections All designs
     * @return Entry
     */
    private function describe(string $id, array $inspection, array $inspections): array
    {
        $isUsable = static fn (array $entry): bool => $entry['enabled'] && $entry['isToday'] && $entry['design'] !== null && $entry['reason'] === null;
        $usable = array_filter(array_map(static fn (array $entry): ?array => $isUsable($entry) ? $entry['design'] : null, $inspections));
        $waitsForPaper = isset($usable[$id]) && !isset(StripDesignService::filterByPaper($usable)[$id]);
        $design = $inspection['design'];
        $name = is_array($inspection['data']) && is_string($inspection['data']['name'] ?? null) ? $inspection['data']['name'] : $id;
        $folder = $this->getFolder($id, $inspection['isSeasonal']);
        $template = $design === null || $design['template'] === null ? null : basename($design['template']);
        $original = $template === null ? null : $this->findOriginal($template, $folder);
        $artworkUrls = [];
        foreach (($design['artwork'] ?? null) === null ? [] : array_filter(self::scan($folder), StripArtwork::isPicture(...)) as $picture) {
            $artworkUrls[$picture] = $this->getUrl($folder, $picture);
        }

        return [
            'id' => $id,
            'name' => mb_substr(mb_scrub($name), 0, 40),
            'enabled' => $inspection['enabled'],
            'used' => isset($usable[$id]) && !$waitsForPaper,
            'waitsForPaper' => $waitsForPaper,
            'isSeasonal' => $inspection['isSeasonal'],
            'isToday' => $inspection['isToday'],
            'season' => $design['season'] ?? null,
            'reason' => $inspection['reason'],
            'token' => $inspection['token'],
            'data' => $design === null ? null : StripDesignService::toData($design, $inspection['enabled']),
            'templateUrl' => $template === null ? null : $this->getUrl($folder, $template),
            'original' => $original,
            'originalUrl' => $original === null ? null : $this->getUrl($folder, $original),
            'artworkUrls' => $artworkUrls,
        ];
    }

    /**
     * @param Suggestion|null $suggestion Boxes, or null to look for them
     * @return Picture
     */
    private function describePicture(string $name, string $folder, \GdImage $image, ?array $suggestion = null, bool $isFullSheet = false): array
    {
        $original = $this->findOriginal($name, $folder);
        if ($isFullSheet) {
            // Only the Template Editor uses it, and it knows its boxes.
            $suggestion ??= ['shotCount' => 0, 'slots' => [], 'source' => null, 'problem' => null, 'front' => CanvaFrameUtility::FRONT_NONE];
        }
        $suggestion ??= self::explain(StripTemplateUtility::suggestSlots($image), $name);
        $sheetMode = $isFullSheet ? StripDesignService::FULL_SHEET : (imagesx($image) === StripDesignService::CANVAS[StripDesignService::TWO_UP_SHEET]['width'] ? StripDesignService::TWO_UP_SHEET : StripDesignService::SINGLE_STRIP);

        return [
            'name' => $name,
            'url' => $this->getUrl($folder, $name),
            'original' => $original,
            'originalUrl' => $this->getUrl($folder, $original),
            'sheetMode' => $sheetMode,
            'renderLayer' => $suggestion['source'] === 'holes' ? StripDesignService::OVERLAY : StripDesignService::UNDERLAY,
            'canvas' => ['width' => imagesx($image), 'height' => imagesy($image)],
        ] + $suggestion + ['cutLine' => $isFullSheet ? null : CanvaFrameUtility::findCutLine($image)];
    }

    /**
     * A JPG mixes the colors at the edges, so frames are hard to find in it.
     *
     * @param Suggestion $suggestion
     * @return Suggestion
     */
    private static function explain(array $suggestion, string $picture): array
    {
        if ($suggestion['problem'] === CanvaFrameUtility::SHAPE && !str_ends_with(strtolower($picture), '.png')) {
            $suggestion['problem'] = 'jpg';
        }

        return $suggestion;
    }

    private function getUrl(string $folder, string $picture): string
    {
        $file = $folder . DIRECTORY_SEPARATOR . $picture;

        $parent = dirname($folder) === dirname($this->getFolder('x', true)) ? StripDesignService::SEASONAL_DIRECTORY : StripDesignService::DIRECTORY;

        return PathUtility::getPublicPath($parent . '/' . basename($folder) . '/' . rawurlencode($picture))
            // The name of an own picture already changes with its content.
            . (!self::isHashed($picture) ? '?v=' . @filemtime($file) . '-' . @filesize($file) : '');
    }

    /** True if the name of a picture has a hash of its content, so this app made it */
    private static function isHashed(string $picture): bool
    {
        return self::getOriginalHash($picture) !== null || StripArtwork::isPicture($picture);
    }

    /** Part of the names of a picture and everything that was cut from it, or null for pictures added by hand */
    private static function getOriginalHash(string $picture): ?string
    {
        return preg_match(self::PICTURE_NAME, $picture, $match) === 1 ? $match[1] . ($match[2] ?? '') : null;
    }

    private function findOriginal(string $picture, string $folder): string
    {
        return $this->getRelatedPictures($picture, $folder)[1] ?? $picture;
    }

    /**
     * @return list<string> The picture, and the one that it was cut from if it is there
     */
    private function getRelatedPictures(string $picture, string $folder): array
    {
        $hash = self::getOriginalHash($picture);
        $result = [$picture];
        foreach ($hash === null ? [] : self::scan($folder) as $name) {
            if ($name === 'template-' . $hash . '.png' || $name === 'template-' . $hash . '.jpg') {
                $result[] = $name;
                break;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * Everything that belongs to a design beside its strip.json.
     *
     * @param Design $design
     * @param string $source Folder with the template
     * @param string $id Design that may have the pictures of the artwork, or empty
     * @return list<string> Paths
     */
    private function getFiles(array $design, string $source, string $id): array
    {
        $names = $design['template'] === null ? [] : $this->getRelatedPictures(basename($design['template']), $source);
        $files = array_map(static fn (string $name): string => $source . DIRECTORY_SEPARATOR . $name, $names);
        if ($design['artwork'] !== null) {
            foreach (StripArtwork::getPictures(StripArtwork::check($design['artwork'])) as $name) {
                $files[] = $this->findPicture($name, $id) . DIRECTORY_SEPARATOR . $name;
            }
        }

        return $files;
    }

    private function getPictureDirectory(): string
    {
        $directory = $this->directory . DIRECTORY_SEPARATOR . self::PICTURES;
        FileUtility::createDirectory($directory);

        return $directory;
    }

    /**
     * @param \Closure(string): bool $write Writes the file with the given path
     */
    private function addPicture(\Closure $write, string $prefix, string $extension): string
    {
        $this->removeOldFiles();
        $directory = $this->getPictureDirectory();
        $temporary = $directory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.tmp';
        try {
            self::assert($write($temporary) && self::flush($temporary), StripDesignException::STORAGE, 'The picture cannot be saved.');
            $size = @filesize($temporary);
            self::assert($size !== false && $size > 0 && $size <= StripDesignService::MAX_PICTURE_BYTES, StripDesignException::PICTURE_TOO_LARGE, 'The picture is larger than ' . intdiv(StripDesignService::MAX_PICTURE_BYTES, 1048576) . ' MB.');
            $name = $prefix . substr((string) hash_file('sha256', $temporary), 0, 16) . '.' . $extension;
            $target = $directory . DIRECTORY_SEPARATOR . $name;
            if (@filesize($target) === $size) {
                // The same picture again
                touch($target);
            } else {
                self::move($temporary, $target);
            }
        } finally {
            @unlink($temporary);
        }

        return $name;
    }

    /**
     * @return array{\GdImage, string} Picture and path
     */
    private function openPicture(string $picture, string $id): array
    {
        $path = $this->findPicture($picture, $id) . DIRECTORY_SEPARATOR . $picture;
        $size = @getimagesize($path);
        $isKnownSize = $size !== false && in_array(['width' => $size[0], 'height' => $size[1]], [...array_values(StripDesignService::CANVAS), ...StripDesignService::FULL_CANVASES], true);
        $content = $isKnownSize ? @file_get_contents($path) : false;
        $image = $content === false ? false : @imagecreatefromstring($content);
        self::assert($image !== false, StripDesignException::PICTURE_DAMAGED, 'The picture is damaged.');

        return [$image, $path];
    }

    /**
     * Looks for a picture in the folder of the design, then among the imported ones.
     *
     * @return string Folder
     */
    private function findPicture(string $picture, string $id): string
    {
        $folders = [$this->directory . DIRECTORY_SEPARATOR . self::PICTURES];
        if ($id !== '' && in_array($id, self::scan($this->directory), true) && preg_match('/^[a-z0-9-]{1,40}$/D', $id) === 1) {
            array_unshift($folders, $this->directory . DIRECTORY_SEPARATOR . $id);
        }
        foreach ($folders as $folder) {
            $file = $folder . DIRECTORY_SEPARATOR . $picture;
            if (preg_match('/\.(?:png|jpe?g)$/Di', $picture) === 1 && in_array($picture, self::scan($folder), true) && is_file($file) && !is_link($file)) {
                if (basename($folder) === self::PICTURES) {
                    // Still needed
                    @touch($file);
                }

                return $folder;
            }
        }

        throw new StripDesignException(StripDesignException::PICTURE_MISSING, 'The picture is not there anymore. Import it again.');
    }

    /**
     * @param array<mixed> $data
     */
    private function findFolderOf(array $data, string $id): string
    {
        $picture = $data['templateImage'] ?? $data['overlayPng'] ?? null;

        // validate() explains what is wrong with other values.
        return is_string($picture) && preg_match('/\.(?:png|jpe?g)$/Di', $picture) === 1
            ? $this->findPicture($picture, $id)
            : $this->directory;
    }

    /**
     * @return Inspection
     */
    private function checkToken(string $id, string $token): array
    {
        $inspection = $this->designs->inspect(true)[$id] ?? null;
        self::assert($inspection !== null && preg_match('/^[a-z0-9-]{1,40}$/D', $id) === 1, StripDesignException::NOT_FOUND, 'This design does not exist anymore.');
        self::assert(!$inspection['isSeasonal'], StripDesignException::INVALID, 'A design of the app cannot be changed. Make a copy.');
        self::assert(!is_link($this->directory . DIRECTORY_SEPARATOR . $id), StripDesignException::INVALID, 'The folder must not be a link.');
        self::assert(hash_equals($inspection['token'], $token), StripDesignException::STALE, 'This design was changed since it was opened.');

        return $inspection;
    }

    /**
     * @param list<string> $pictures Paths
     */
    private function createFolder(string $id, string $json, array $pictures): void
    {
        StripFolderService::getInstance()->forget($id);
        // Guests see the design only when it is complete.
        $folder = $this->directory . DIRECTORY_SEPARATOR . '.new-' . bin2hex(random_bytes(6));
        FileUtility::createDirectory($folder);
        try {
            foreach ($pictures as $picture) {
                $this->copyPicture($picture, $folder);
            }
            self::replaceFile($folder . DIRECTORY_SEPARATOR . 'strip.json', $json);
            self::move($folder, $this->directory . DIRECTORY_SEPARATOR . $id);
        } catch (\Throwable $e) {
            (new Filesystem())->remove($folder);
            throw $e;
        }
    }

    /**
     * @param list<string> $pictures Paths
     */
    private function replaceContent(string $id, string $json, array $pictures): void
    {
        $folder = $this->directory . DIRECTORY_SEPARATOR . $id;
        $before = $this->designs->inspect(true)[$id]['design'] ?? null;
        $oldPictures = [];
        if ($before !== null) {
            $oldPictures = $before['template'] === null ? [] : $this->getRelatedPictures(basename($before['template']), $folder);
            $oldPictures = [...$oldPictures, ...array_filter(self::scan($folder), StripArtwork::isPicture(...))];
        }
        foreach ($pictures as $picture) {
            $this->copyPicture($picture, $folder);
        }
        self::replaceFile($folder . DIRECTORY_SEPARATOR . 'strip.json', $json);
        $pictures = array_map(basename(...), $pictures);

        // Open pages and strips that begin right now may still ask for the old pictures, so they stay for a day.
        foreach (array_diff($oldPictures, $pictures) as $picture) {
            if (self::isHashed($picture)) {
                @touch($folder . DIRECTORY_SEPARATOR . $picture);
            }
        }
        foreach (array_diff(self::scan($folder), $pictures) as $name) {
            if (self::isHashed($name) || str_ends_with($name, '.tmp')) {
                self::removeIfOlder($folder . DIRECTORY_SEPARATOR . $name, self::DAY);
            }
        }
    }

    private function copyPicture(string $source, string $folder): void
    {
        $target = $folder . DIRECTORY_SEPARATOR . basename($source);
        if (dirname($source) === $folder) {
            return;
        }
        $hash = @hash_file('sha256', $source);
        if ($hash !== false && is_file($target) && hash_file('sha256', $target) === $hash) {
            return;
        }
        $temporary = $folder . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.tmp';
        try {
            self::assert($hash !== false && @copy($source, $temporary) && self::flush($temporary) && hash_file('sha256', $temporary) === $hash, StripDesignException::STORAGE, 'The picture cannot be copied.');
            self::move($temporary, $target);
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * Waits until the file is on the disk. After a power cut, strip.json must not name a picture that is empty.
     */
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

    /**
     * The file has the old or the new content, also after a power cut.
     *
     * @throws StripDesignException storage
     */
    public static function replaceFile(string $path, string $content): void
    {
        $temporary = dirname($path) . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $handle = @fopen($temporary, 'xb');
            $isWritten = $handle !== false && fwrite($handle, $content) === strlen($content) && fflush($handle) && fsync($handle);
            if ($handle !== false) {
                fclose($handle);
            }
            self::assert($isWritten, StripDesignException::STORAGE, 'The design cannot be saved.');
            self::move($temporary, $path);
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * On Windows, renaming fails for a moment while another program reads the old file.
     */
    private static function move(string $from, string $to): void
    {
        for ($i = 0; $i < 20; $i++) {
            if (@rename($from, $to)) {
                clearstatcache();

                return;
            }
            usleep(50000);
        }
        throw new StripDesignException(StripDesignException::STORAGE, 'The design is in use by another program. Try again.');
    }

    private function removeOldFiles(): void
    {
        $pictures = $this->directory . DIRECTORY_SEPARATOR . self::PICTURES;
        foreach (self::scan($pictures) as $name) {
            if (self::isHashed($name) || str_ends_with($name, '.tmp')) {
                self::removeIfOlder($pictures . DIRECTORY_SEPARATOR . $name, self::PICTURE_DAYS * self::DAY);
            }
        }
        $deleted = $this->directory . DIRECTORY_SEPARATOR . self::DELETED;
        foreach (self::scan($deleted) as $name) {
            if (preg_match('/^(\d+)-[0-9a-f]{6}-/', $name, $match) === 1 && (int) $match[1] < time() - self::DELETED_DAYS * self::DAY) {
                try {
                    (new Filesystem())->remove($deleted . DIRECTORY_SEPARATOR . $name);
                } catch (\Exception) {
                    // Tried again next time
                }
            }
        }
        foreach (self::scan($this->directory) as $name) {
            if (str_starts_with($name, '.new-') && (int) @filemtime($this->directory . DIRECTORY_SEPARATOR . $name) < time() - self::DAY) {
                try {
                    (new Filesystem())->remove($this->directory . DIRECTORY_SEPARATOR . $name);
                } catch (\Exception) {
                    // Tried again next time
                }
            }
        }
    }

    private static function removeIfOlder(string $file, int $seconds): void
    {
        $modified = @filemtime($file);
        if ($modified !== false && $modified < time() - $seconds) {
            @unlink($file);
        }
    }

    /**
     * @return list<string>
     */
    private static function scan(string $directory): array
    {
        $names = is_dir($directory) ? @scandir($directory) : [];

        return array_values(array_diff($names ?: [], ['.', '..']));
    }

    private function getFolder(string $id, bool $isSeasonal): string
    {
        return ($isSeasonal ? PathUtility::getAbsolutePath(StripDesignService::SEASONAL_DIRECTORY) : $this->directory) . DIRECTORY_SEPARATOR . $id;
    }

    private function isSeasonalId(string $id): bool
    {
        return is_dir($this->getFolder($id, true));
    }

    /**
     * Changes these fields of an own design and nothing else, also in version 1.
     *
     * @param array{enabled?: bool, season?: ?Season} $changes
     */
    private function change(string $id, mixed $data, array $changes): void
    {
        self::assert(is_array($data) && !array_is_list($data), StripDesignException::INVALID, 'strip.json is not a valid JSON object.');
        $data = array_replace($data, $changes);
        if (array_key_exists('season', $changes) && $changes['season'] === null) {
            unset($data['season']);
        }
        self::replaceFile($this->getFolder($id, false) . DIRECTORY_SEPARATOR . 'strip.json', self::encode($data));
    }

    private function createId(mixed $name): string
    {
        $slug = is_string($name) ? str_replace('_', '-', SlugUtility::create(mb_scrub($name))) : '';
        $slug = trim(substr((string) preg_replace('/[^a-z0-9-]/', '', $slug), 0, 34), '-');
        $slug = $slug === '' || $slug === 'n-a' ? 'design' : $slug;
        $id = $slug;
        for ($i = 2; file_exists($this->directory . DIRECTORY_SEPARATOR . $id) || $this->isSeasonalId($id) || preg_match(self::RESERVED_IDS, $id) === 1; $i++) {
            $id = $slug . '-' . $i;
        }

        return $id;
    }

    /**
     * The name with the next free number.
     *
     * @param int|null $shotCount For a design with its name as group: the same name again, if only this number of photos is missing there
     */
    private function createCopyName(string $name, ?int $shotCount = null): string
    {
        $used = [];
        foreach ($this->designs->inspect(true) as $inspection) {
            if (is_array($inspection['data']) && is_string($inspection['data']['name'] ?? null)) {
                $used[$inspection['data']['name']][] = $inspection;
            }
        }
        $isFree = static fn (string $copy): bool => array_all(
            $used[$copy] ?? [],
            static fn (array $other): bool => $shotCount !== null && !$other['isSeasonal'] && ($other['design']['group'] ?? null) === $copy && $other['design']['shotCount'] !== $shotCount
        );
        $hasNumber = preg_match('/^(.+) (\d{1,3})$/D', $name, $match) === 1;
        for ($i = $hasNumber ? (int) $match[2] + 1 : 2; ; $i++) {
            $copy = mb_substr($hasNumber ? $match[1] : $name, 0, 39 - strlen((string) $i)) . ' ' . $i;
            if ($isFree($copy)) {
                return $copy;
            }
        }
    }

    /**
     * Readable for staff who open the file. Settings that change nothing are left out.
     *
     * @param array<string, mixed> $data
     */
    private static function encode(array $data): string
    {
        return json_encode(self::withoutDefaults($data), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function withoutDefaults(array $data): array
    {
        if (in_array($data['schemaVersion'] ?? null, [2, 3, 4], true) && is_array($data['slots'] ?? null)) {
            $defaults = StripDesignService::SLOT_DEFAULTS + StripDesignService::SLOT_LINKS;
            $data['slots'] = array_map(
                static fn (mixed $slot): mixed => is_array($slot)
                    ? array_filter($slot, static fn (mixed $value, int|string $field): bool => !array_key_exists($field, $defaults) || $value != $defaults[$field], ARRAY_FILTER_USE_BOTH)
                    : $slot,
                $data['slots']
            );
            foreach (['cutGuide' => StripDesignService::CUT_GUIDE, 'printCalibration' => StripDesignService::PRINT_CALIBRATION] as $field => $default) {
                if (($data[$field] ?? null) == $default) {
                    unset($data[$field]);
                }
            }
            if ($data['schemaVersion'] === 3 && self::withoutNewFields($data)['slots'] === $data['slots'] && !isset($data['cutGuide']) && !isset($data['printCalibration'])) {
                // An older booth can still read it.
                $data['schemaVersion'] = 2;
            }
        }

        return $data;
    }

    /**
     * The same design in version 2
     *
     * @param array<string, mixed> $data Checked content with version 3
     * @return array<string, mixed>
     */
    private static function withoutNewFields(array $data): array
    {
        $data['schemaVersion'] = 2;
        $data['slots'] = array_map(static fn (array $slot): array => array_diff_key($slot, StripDesignService::SLOT_LINKS), $data['slots']);

        return array_diff_key($data, ['cutGuide' => 0, 'printCalibration' => 0, 'artwork' => 0]);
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
            throw new StripDesignException(StripDesignException::STORAGE, 'The folder private/strips cannot be used.', $e);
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
    private static function assert(bool $condition, string $reason, string $message): void
    {
        if (!$condition) {
            throw new StripDesignException($reason, $message);
        }
    }
}
