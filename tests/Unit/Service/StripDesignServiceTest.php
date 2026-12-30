<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Collage;
use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;

final class StripDesignServiceTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/strips';
    private const RED = 0xC81E1E;
    private const GREEN = 0x1EC81E;
    private const BLUE = 0x1E1EC8;
    private const YELLOW = 0xC8C81E;

    private ?string $previousRoot;
    private mixed $previousDocumentRoot;
    private string $root;
    /** @var array<int, string> */
    private array $errors = [];

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-strips-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/private/strips', 0700, true);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        unset($GLOBALS[StripDesignService::class]);
        $this->previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
    }

    protected function tearDown(): void
    {
        Collage::reset();
        unset($GLOBALS[StripDesignService::class]);
        PathUtility::$rootPathCache = $this->previousRoot;
        $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        (new Filesystem())->remove($this->root);
    }

    private function service(): StripDesignService
    {
        $this->errors = [];

        return new StripDesignService(new class ($this->errors) extends AbstractLogger {
            /** @param array<int, string> $errors */
            public function __construct(private array &$errors)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors[] = (string) $message;
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function add(string $fixture, string $id = '', array $changes = [], string $prefix = ''): string
    {
        $id = $id === '' ? $fixture : $id;
        $directory = $this->root . '/private/strips/' . $id;
        (new Filesystem())->mirror(self::FIXTURES . '/' . $fixture, $directory);
        $data = array_replace(self::fixture($fixture), ['id' => $id], $changes);
        file_put_contents($directory . '/strip.json', $prefix . json_encode($data, JSON_THROW_ON_ERROR));

        return $directory;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fixture(string $id): array
    {
        return json_decode((string) file_get_contents(self::FIXTURES . '/' . $id . '/strip.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<int>|list<\GdImage> $photos
     */
    private function draw(string $id, array $photos, array $settings = [], ?ImageFilterEnum $filter = null): \GdImage
    {
        $design = $this->service()->getDesigns()[$id] ?? null;
        self::assertNotNull($design, implode($this->errors));
        $config = array_replace_recursive((new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]), $settings);
        $config['collage'] = StripDesignService::applyTo($config['collage'], $design);
        $images = array_map(static function (int|\GdImage $photo): \GdImage {
            if ($photo instanceof \GdImage) {
                return $photo;
            }
            $image = imagecreatetruecolor(960, 640);
            imagefill($image, 0, 0, $photo);

            return $image;
        }, $photos);
        $rendered = Collage::renderCollagePreview($config, $images, $filter, CollageConfigFactory::fromConfig($config), compositeText: true);
        self::assertNotFalse($rendered);
        self::assertSame([600, 1800], [imagesx($rendered[0]), imagesy($rendered[0])]);

        return $rendered[0];
    }

    private static function assertColor(int $expected, \GdImage $image, int $x, int $y, string $message = ''): void
    {
        self::assertSame(sprintf('%06X', $expected), sprintf('%06X', (int) imagecolorat($image, $x, $y) & 0xFFFFFF), $message);
    }

    public function testMenuDescribesTheDesignsWithoutServerPaths(): void
    {
        $this->add('test-3');
        $this->add('test-4');

        $menu = $this->service()->getMenu();

        self::assertSame(['test-3', 'test-4'], array_column($menu, 'id'));
        self::assertSame(['id', 'name', 'group', 'shotCount', 'sheetMode', 'renderLayer', 'canvas', 'slots', 'templateUrl', 'folder'], array_keys($menu[0]));
        self::assertSame([1, 2, 3], array_column($menu[0]['slots'], 'index'));
        self::assertSame(['width' => 600, 'height' => 1800], $menu[0]['canvas']);
        self::assertSame(['single-strip', 'overlay'], [$menu[0]['sheetMode'], $menu[0]['renderLayer']]);
        self::assertSame(
            ['index' => 2, 'x' => 40, 'y' => 560, 'w' => 520, 'h' => 460, 'fit' => 'contain', 'zoom' => 1, 'panX' => 0, 'panY' => 0, 'rotation' => 0, 'flip' => 'none', 'filter' => null],
            $menu[0]['slots'][1]
        );
        self::assertMatchesRegularExpression('~^/private/strips/test-3/overlay\.png\?v=[0-9a-f]{12}$~', (string) $menu[0]['templateUrl']);
        self::assertStringNotContainsString(basename($this->root), json_encode($menu, JSON_THROW_ON_ERROR));

        // A new picture gets a new URL.
        copy(self::FIXTURES . '/test-4/overlay.png', $this->root . '/private/strips/test-3/overlay.png');
        file_put_contents($this->root . '/private/strips/test-3/overlay.png', 'x', FILE_APPEND);
        self::assertNotSame($menu[0]['templateUrl'], $this->service()->getMenu()[0]['templateUrl'] ?? null);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function brokenDesigns(): array
    {
        $slots = self::fixture('test-4')['slots'];
        $slot = static fn (array $changes): array => ['slots' => array_replace($slots, [1 => array_replace($slots[1], $changes)])];

        return [
            'other version' => [['schemaVersion' => 5], 'schemaVersion'],
            'version as text' => [['schemaVersion' => '1'], 'schemaVersion'],
            'other id' => [['id' => 'other'], 'folder name'],
            'path as id' => [['id' => '../a'], 'id must have'],
            'id with a line break' => [['id' => "a\n"], 'id must have'],
            'no name' => [['name' => ' '], 'name'],
            'long name' => [['name' => str_repeat('â', 41)], 'name'],
            'control character in the name' => [['name' => "a\nb"], 'name'],
            'enabled as text' => [['enabled' => 'false'], 'enabled'],
            'empty group' => [['group' => ''], 'group'],
            'too many photos' => [['shotCount' => 7], 'shotCount'],
            'no photos' => [['shotCount' => 0, 'slots' => []], 'shotCount'],
            'fraction as count' => [['shotCount' => 4.5], 'shotCount'],
            'fewer photos than slots' => [['shotCount' => 3], 'slots'],
            'slots by name' => [['slots' => ['a' => $slots[0], 'b' => $slots[1], 'c' => $slots[2], 'd' => $slots[3]]], 'slots'],
            'slot is no object' => [['slots' => [1, 2, 3, 4]], 'slot'],
            'other size' => [['canvas' => ['width' => 1200, 'height' => 1800]], 'canvas'],
            'canvas as text' => [['canvas' => '600x1800'], 'canvas'],
            'photo number twice' => [$slot(['index' => 1]), 'slots.index'],
            'photo number 0' => [$slot(['index' => 0]), 'slots.index'],
            'photo number too high' => [$slot(['index' => 5]), 'slots.index'],
            'fraction of a pixel' => [$slot(['x' => 40.5]), 'whole pixels'],
            'number as text' => [$slot(['x' => '40']), 'whole pixels'],
            'too narrow' => [$slot(['w' => 49]), '50 px'],
            'too flat' => [$slot(['h' => 49]), '50 px'],
            'left of the canvas' => [$slot(['x' => -1]), 'inside'],
            'right of the canvas' => [$slot(['x' => 81]), 'inside'],
            'below the canvas' => [$slot(['y' => 1441]), 'inside'],
            'huge number' => [$slot(['x' => PHP_INT_MAX]), 'inside'],
            'zoom needs version 2' => [$slot(['zoom' => 2]), 'Unknown field: slots.zoom'],
            'template needs version 2' => [['templateImage' => 'overlay.png'], 'Unknown field: templateImage'],
            'other fit' => [$slot(['fit' => 'stretch']), 'fit'],
            'typing mistake' => [['overlay' => 'overlay.png'], 'Unknown field: overlay'],
            'picture in another folder' => [['overlayPng' => '../test-3/overlay.png'], 'overlayPng'],
            'picture in another folder, Windows' => [['overlayPng' => '..\\test-3\\overlay.png'], 'overlayPng'],
            'picture by drive' => [['overlayPng' => 'C:overlay.png'], 'overlayPng'],
            'other file type' => [['overlayPng' => 'overlay.php'], 'overlayPng'],
            'missing picture' => [['overlayPng' => 'none.png'], 'missing'],
        ];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('brokenDesigns')]
    public function testBrokenDesignIsLoggedAndLeftOut(array $changes, string $reason): void
    {
        $this->add('test-3');
        $this->add('test-4', changes: $changes);

        self::assertSame(['test-3'], array_keys($this->service()->getDesigns()));
        self::assertCount(1, $this->errors);
        self::assertStringContainsString('test-4', $this->errors[0]);
        self::assertStringContainsString($reason, $this->errors[0]);
    }

    public function testEachRequiredFieldIsNeeded(): void
    {
        $data = self::fixture('test-4');
        foreach (['schemaVersion', 'id', 'name', 'shotCount', 'canvas', 'slots'] as $field) {
            try {
                $this->service()->validate(array_diff_key($data, [$field => 0]), 'test-4', self::FIXTURES . '/test-4');
                self::fail($field . ' was not needed.');
            } catch (\InvalidArgumentException $e) {
                self::assertSame($field . ' is missing.', $e->getMessage());
            }
        }
        unset($data['slots'][2]['fit']);
        $this->expectExceptionMessage('slots.fit is missing.');
        $this->service()->validate($data, 'test-4', self::FIXTURES . '/test-4');
    }

    public function testDamagedFilesAreLeftOut(): void
    {
        $directory = $this->add('test-4', 'text');
        file_put_contents($directory . '/strip.json', '{"schemaVersion": 1,');
        $directory = $this->add('test-4', 'huge');
        file_put_contents($directory . '/strip.json', str_repeat(' ', 70000), FILE_APPEND);
        mkdir($this->root . '/private/strips/empty');
        $this->add('test-4', 'Upper');
        $directory = $this->add('test-4', 'broken-png');
        file_put_contents($directory . '/overlay.png', substr((string) file_get_contents($directory . '/overlay.png'), 0, 400));
        $directory = $this->add('test-4', 'jpeg');
        imagejpeg(imagecreatetruecolor(600, 1800), $directory . '/overlay.png');
        $directory = $this->add('test-4', 'small-png');
        imagepng(imagecreatetruecolor(300, 900), $directory . '/overlay.png');
        $directory = $this->add('test-4', 'opaque');
        imagepng(imagecreatetruecolor(600, 1800), $directory . '/overlay.png');
        file_put_contents($this->root . '/private/strips/notes.txt', '');

        self::assertSame([], $this->service()->getDesigns());
        self::assertCount(8, $this->errors, implode("\n", $this->errors));
        self::assertStringContainsString('not transparent where photo 1 shows', implode($this->errors));
    }

    public function testLinksAreNotFollowed(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Links need more rights on Windows.');
        }
        (new Filesystem())->mirror(self::FIXTURES . '/test-3', $this->root . '/outside/test-3');
        symlink($this->root . '/outside/test-3', $this->root . '/private/strips/test-3');
        $directory = $this->add('test-4');
        unlink($directory . '/overlay.png');
        symlink($this->root . '/outside/test-3/overlay.png', $directory . '/overlay.png');

        self::assertSame([], $this->service()->getDesigns());
        self::assertCount(2, $this->errors);
    }

    public function testDesignsThatAreOffAreLeftOutQuietly(): void
    {
        $this->add('test-3', changes: ['enabled' => false]);
        $this->add('test-4', changes: ['enabled' => true], prefix: "\xEF\xBB\xBF");

        self::assertSame(['test-4'], array_keys($this->service()->getDesigns()));
        self::assertSame([], $this->errors);
    }

    public function testDesignsOfAGroupNeedAnotherNumberOfPhotos(): void
    {
        $this->add('test-4', 'a');
        $this->add('test-4', 'b');
        $this->add('test-4', 'c', ['group' => 'other']);
        $this->add('test-3');

        self::assertSame(['a', 'c', 'test-3'], array_keys($this->service()->getDesigns()));
        self::assertCount(1, $this->errors);
    }

    public function testFallbackRules(): void
    {
        self::assertNull($this->service()->resolve('test-3'));
        self::assertNull($this->service()->resolve(null));

        $this->add('test-3');
        foreach (['test-3', 'unknown', '', null, '../test-3', ['test-3'], 'TEST-3'] as $requested) {
            self::assertSame('test-3', $this->service()->resolve($requested)['id'] ?? null);
        }

        $this->add('test-4');
        self::assertSame('test-4', $this->service()->resolve('test-4')['id'] ?? null);
        foreach (['unknown', '', null, '../strips/test-4', 'test-4/', ['test-4']] as $requested) {
            self::assertNull($this->service()->resolve($requested));
        }
    }

    public function testAStripKeepsItsDesign(): void
    {
        $directory = $this->add('test-4');
        $first = $this->service()->forStrip('a.jpg', 'test-4', true);
        self::assertNotNull($first);
        self::assertSame($first, $this->service()->forStrip('a.jpg', 'test-4'));

        // Another choice, a changed picture, and a deleted design do not matter anymore.
        $this->add('test-3');
        self::assertSame($first, $this->service()->forStrip('a.jpg', 'test-3'));
        $hash = hash_file('sha256', (string) $first['template']);
        copy(self::FIXTURES . '/test-3/overlay.png', $directory . '/overlay.png');
        self::assertSame($hash, hash_file('sha256', (string) ($this->service()->forStrip('a.jpg', 'test-4')['template'] ?? '')));
        (new Filesystem())->remove($directory);
        self::assertSame($first, $this->service()->forStrip('a.jpg', 'test-4'));
        self::assertSame($first, $this->service()->recall('a.jpg'));
        self::assertNull($this->service()->recall('b.jpg'));

        // A new strip with the same name starts again.
        self::assertSame('test-3', $this->service()->forStrip('a.jpg', 'test-4', true)['id'] ?? null);

        // A strip without a design stays without one.
        (new Filesystem())->remove($this->root . '/private/strips/test-3');
        self::assertNull($this->service()->forStrip('c.jpg', '', true));
        $this->add('test-3');
        self::assertNull($this->service()->forStrip('c.jpg', 'test-3'));
    }

    public function testStripsFromBeforeVersion2KeepTheirDesign(): void
    {
        $this->add('test-4');
        $folder = $this->root . '/var/strips/';
        mkdir($folder, 0700, true);
        $picture = self::FIXTURES . '/test-3/overlay.png';
        $hash = (string) hash_file('sha256', $picture);
        copy($picture, $folder . $hash . '.png');
        $slots = [
            ['index' => 1, 'x' => 40, 'y' => 1060, 'w' => 520, 'h' => 460, 'fit' => 'cover'],
            ['index' => 2, 'x' => 40, 'y' => 560, 'w' => 520, 'h' => 460, 'fit' => 'contain'],
            ['index' => 3, 'x' => 40, 'y' => 60, 'w' => 520, 'h' => 460, 'fit' => 'cover'],
        ];
        $record = ['id' => 'test-3', 'name' => 'Test 3', 'group' => 'test', 'shotCount' => 3, 'slots' => $slots, 'overlay' => '/old/place/' . $hash . '.png', 'overlayHash' => $hash, 'version' => 'c188d146920fa1a7'];
        $save = static function (string $photo, mixed $design) use ($folder): void {
            file_put_contents($folder . hash('sha256', $photo) . '.php', "<?php exit; ?>\n" . json_encode(['design' => $design]));
        };
        $save('old.jpg', $record);
        $save('none.jpg', null);
        $save('damaged.jpg', ['slots' => 'x'] + $record);
        $save('later.jpg', ['schemaVersion' => 3, 'id' => 'test-3']);

        $design = $this->service()->forStrip('old.jpg', 'test-4');
        self::assertNotNull($design);
        self::assertSame([1, 'single-strip', 'overlay', realpath($folder . $hash . '.png'), 'c188d146920fa1a7'], [$design['schemaVersion'], $design['sheetMode'], $design['renderLayer'], realpath((string) $design['template']), $design['version']]);

        // The new code gives the same file the same version and the same layout.
        $this->add('test-3');
        $current = $this->service()->getDesigns()['test-3'];
        self::assertSame('c188d146920fa1a7', $current['version']);
        self::assertSame(array_diff_key(StripDesignService::toLayout($current), ['frame' => 0]), array_diff_key(StripDesignService::toLayout($design), ['frame' => 0]));
        self::assertSame(
            ['width', 'height', 'background_color', 'layout', 'fit', 'apply_frame', 'frame'],
            array_keys(StripDesignService::toLayout($design))
        );

        self::assertNull($this->service()->forStrip('none.jpg', 'test-4'));
        // Nothing usable: the page decides again.
        self::assertSame('test-4', $this->service()->forStrip('damaged.jpg', 'test-4')['id'] ?? null);
        self::assertSame('test-4', $this->service()->forStrip('later.jpg', 'test-4')['id'] ?? null);
    }

    public function testAPrintUsesTheCorrectionOfTheDesignAsItIsNow(): void
    {
        $correction = ['offsetX' => 4, 'offsetY' => -2, 'bleedScale' => 99];
        $new = json_decode((string) file_get_contents(self::FIXTURES . '/sheet-4/strip.json'), true);
        $this->add('sheet-4');
        $save = fn (array $changes): int|false => file_put_contents($this->root . '/private/strips/sheet-4/strip.json', json_encode(array_replace($new, $changes)));

        $first = $this->service()->forStrip('a.jpg', 'sheet-4', true);
        self::assertSame(StripDesignService::PRINT_CALIBRATION, $this->service()->getPrintCalibration('a.jpg'));
        $save(['schemaVersion' => 3, 'printCalibration' => $correction]);
        self::assertSame($correction, $this->service()->getPrintCalibration('a.jpg'), 'An older strip');
        self::assertSame($first, $this->service()->forStrip('a.jpg', 'sheet-4'), 'The strip itself stays the same');
        $save(['schemaVersion' => 3, 'printCalibration' => $correction, 'enabled' => false]);
        self::assertSame($correction, $this->service()->getPrintCalibration('a.jpg'), 'Off, but still there');
        self::assertNull($this->service()->getPrintCalibration('unknown.jpg'));

        // A strip that was started with version 3 can be finished by the booth before.
        $save(['schemaVersion' => 3, 'printCalibration' => $correction]);
        $second = $this->service()->forStrip('b.jpg', 'sheet-4', true);
        self::assertSame(2, $second['schemaVersion'] ?? null);
        self::assertSame($second, $this->service()->forStrip('b.jpg', 'sheet-4'));
        $record = (string) file_get_contents($this->root . '/var/strips/' . hash('sha256', 'b.jpg') . '.php');
        self::assertStringNotContainsString('linkedSlotId', $record);
        self::assertStringNotContainsString('printCalibration', $record);

        // The record stays as long as the photo, also if the copy of the artwork is gone.
        mkdir($this->root . '/data/images', 0700, true);
        file_put_contents($this->root . '/data/images/a.jpg', 'photo');
        foreach (glob($this->root . '/var/strips/*') ?: [] as $file) {
            touch($file, time() - 40 * 86400);
        }
        $save(['schemaVersion' => 3, 'printCalibration' => $correction, 'enabled' => false]);
        $this->service()->forStrip('c.jpg', '', true);
        self::assertSame([], glob($this->root . '/var/strips/*.png') ?: []);
        self::assertSame($correction, $this->service()->getPrintCalibration('a.jpg'));
        self::assertTrue($this->service()->isTwoUpSheet('a.jpg'));
        self::assertNull($this->service()->getPrintCalibration('b.jpg'), 'Its photo is gone');

        (new Filesystem())->remove($this->root . '/private/strips/sheet-4');
        self::assertNull($this->service()->getPrintCalibration('a.jpg'));
    }

    public function testCheckedPicturesAreOnlyRememberedWithTheirSlots(): void
    {
        $directory = $this->add('test-4');
        self::assertCount(1, $this->service()->getDesigns());
        self::assertCount(1, $this->service()->getDesigns());

        // The artwork is not see-through at this place.
        $slots = self::fixture('test-4')['slots'];
        $slots[0] = ['index' => 1, 'x' => 0, 'y' => 1750, 'w' => 600, 'h' => 50, 'fit' => 'cover'];
        file_put_contents($directory . '/strip.json', json_encode(array_replace(self::fixture('test-4'), ['slots' => $slots])));
        self::assertSame([], $this->service()->getDesigns());

        // The same slots with another picture
        $this->add('test-4');
        imagepng(imagecreatetruecolor(600, 1800), $directory . '/overlay.png');
        self::assertCount(0, $this->service()->getDesigns());
    }

    public function testPhotosGoToTheirNumberAndTheOverlayIsOnTop(): void
    {
        $this->add('test-3');
        $strip = $this->draw('test-3', [self::RED, self::GREEN, self::BLUE]);

        // Photo 1 belongs to the lowest place.
        self::assertColor(self::RED, $strip, 300, 1290);
        self::assertColor(self::GREEN, $strip, 300, 790);
        self::assertColor(self::BLUE, $strip, 300, 290);
        // The round corners cover the photos.
        foreach ([[10, 10], [590, 1790], [42, 62], [557, 1517], [42, 562], [300, 540]] as [$x, $y]) {
            self::assertColor(0x2F6F73, $strip, $x, $y, $x . ' x ' . $y);
        }
    }

    public function testHalfTransparentArtworkBlendsWithThePhoto(): void
    {
        $directory = $this->add('test-4');
        $overlay = imagecreatetruecolor(600, 1800);
        imagealphablending($overlay, false);
        imagesavealpha($overlay, true);
        imagefill($overlay, 0, 0, (int) imagecolorallocatealpha($overlay, 0, 0, 0, 127));
        imagefilledrectangle($overlay, 40, 40, 299, 399, (int) imagecolorallocatealpha($overlay, 0, 0, 0, 64));
        imagepng($overlay, $directory . '/overlay.png');

        $strip = $this->draw('test-4', [0xFFFFFF, self::GREEN, self::BLUE, self::YELLOW]);

        self::assertEqualsWithDelta(0x80, imagecolorat($strip, 100, 100) & 0xFF, 2, 'Applied once');
        self::assertColor(0xFFFFFF, $strip, 400, 100);
        self::assertColor(self::GREEN, $strip, 100, 600);
        self::assertColor(0xFFFFFF, $strip, 10, 10);
    }

    public function testCoverCropsAndContainKeepsTheWholePhoto(): void
    {
        $this->add('test-3');
        $photo = imagecreatetruecolor(960, 480);
        imagefilledrectangle($photo, 0, 0, 959, 479, self::GREEN);
        imagefilledrectangle($photo, 0, 0, 99, 479, self::RED);
        $strip = $this->draw('test-3', [$photo, $photo, $photo]);

        // 520 x 460 of a 2:1 photo: the red edge is cut off.
        self::assertColor(self::GREEN, $strip, 40, 1290);
        // The whole photo is 520 x 260, with 100 px of white above and below.
        self::assertColor(self::RED, $strip, 45, 790);
        self::assertColor(self::GREEN, $strip, 550, 790);
        self::assertColor(0xFFFFFF, $strip, 300, 655);
        self::assertColor(self::GREEN, $strip, 300, 665);
        self::assertColor(self::GREEN, $strip, 300, 915);
        self::assertColor(0xFFFFFF, $strip, 300, 925);
    }

    public function testStripWithoutAPictureIsWhiteAroundThePhotos(): void
    {
        $data = self::fixture('test-4');
        unset($data['overlayPng']);
        $directory = $this->add('test-4');
        file_put_contents($directory . '/strip.json', json_encode($data));
        self::assertNull($this->service()->getMenu()[0]['templateUrl']);

        $strip = $this->draw('test-4', [self::RED, self::GREEN, self::BLUE, self::YELLOW]);
        self::assertColor(self::YELLOW, $strip, 559, 1599);
        self::assertColor(0xFFFFFF, $strip, 560, 1599);
        self::assertColor(0xFFFFFF, $strip, 300, 1600);
    }

    public function testCollageSettingsDoNotChangeADesign(): void
    {
        $this->add('test-3');
        // This would also repeat the strip and draw a cutting line if it was used as a layout name.
        $this->add('test-3', '2x-test', ['group' => 'other']);
        imagepng(imagecreatetruecolor(60, 40), $this->root . '/private/black.png');
        $photos = [self::RED, self::GREEN, self::BLUE];
        $busy = [
            'collage' => [
                'orientation' => 'portrait',
                'take_frame' => 'always',
                'frame' => 'private/black.png',
                'background' => 'private/black.png',
                'background_color' => '#000000',
                'placeholder' => true,
                'placeholderposition' => 2,
                'placeholderpath' => 'private/black.png',
                'polaroid_effect' => true,
                'polaroid_rotation' => 10,
            ],
            'textoncollage' => ['enabled' => true, 'line1' => 'Text', 'font' => __DIR__ . '/../../../resources/fonts/GreatVibes-Regular.ttf'],
            'picture' => ['rotation' => 5],
        ];

        $expected = $this->draw('test-3', $photos);
        foreach ([$this->draw('test-3', $photos, $busy), $this->draw('2x-test', $photos, $busy)] as $strip) {
            $different = 0;
            for ($y = 0; $y < 1800; $y += 3) {
                for ($x = 0; $x < 600; $x += 3) {
                    $different += imagecolorat($expected, $x, $y) === imagecolorat($strip, $x, $y) ? 0 : 1;
                }
            }
            self::assertSame(0, $different);
        }
    }

    public function testCameraSettingsAndFiltersStillApply(): void
    {
        $this->add('test-4');
        $photo = imagecreatetruecolor(960, 640);
        imagefilledrectangle($photo, 0, 0, 959, 639, self::GREEN);
        imagefilledrectangle($photo, 0, 0, 479, 639, self::RED);
        $photos = [$photo, $photo, $photo, $photo];

        $strip = $this->draw('test-4', $photos, ['picture' => ['flip' => 'flip-horizontal']]);
        self::assertColor(self::GREEN, $strip, 100, 200);
        self::assertColor(self::RED, $strip, 500, 200);

        // Turned to the left, the right half is on top. 270 degrees is the other way.
        $strip = $this->draw('test-4', $photos, ['picture' => ['rotation' => 90]]);
        self::assertColor(self::GREEN, $strip, 42, 42);
        self::assertColor(self::RED, $strip, 557, 397);
        $strip = $this->draw('test-4', $photos, ['picture' => ['rotation' => 270]]);
        self::assertColor(self::RED, $strip, 42, 42);
        self::assertColor(self::GREEN, $strip, 557, 397);

        $strip = $this->draw('test-4', $photos, [], ImageFilterEnum::NEGATE);
        self::assertColor(0xFFFFFF ^ self::RED, $strip, 100, 200);
        self::assertColor(0x8A4B2A, $strip, 10, 10, 'The filter does not change the artwork');
    }
}
