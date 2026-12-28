<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Collage;
use Photobooth\Exception\DesignPackageException;
use Photobooth\Exception\StripDesignException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\StripDesignEditorService;
use Photobooth\Service\StripDesignService;
use Photobooth\Tests\Unit\CanvaSheet;
use Photobooth\Utility\DesignPackage;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrintSheetUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class StripDesignEditorServiceTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/strips';
    private const RED = 0xB02020;
    private const BLUE = 0x2040A0;
    private const GRAY = 0xE0E0E0;

    private ?string $previousRoot;
    private mixed $previousDocumentRoot;
    /** @var array<string, mixed> */
    private array $previousServices = [];
    private string $root;
    private string $strips;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-editor-' . bin2hex(random_bytes(6));
        $this->strips = $this->root . '/private/strips';
        mkdir($this->root . '/config', 0700, true);
        mkdir($this->root . '/resources/img', 0700, true);
        mkdir($this->root . '/private/images/demo', 0700, true);
        foreach ([0xFF0000, 0x00FF00] as $number => $color) {
            $photo = imagecreatetruecolor(400, 300);
            imagefill($photo, 0, 0, $color);
            imagepng($photo, $this->root . '/private/images/demo/' . $number . '.png');
        }
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach ([ConfigurationService::class, StripDesignService::class, StripDesignEditorService::class] as $service) {
            $this->previousServices[$service] = $GLOBALS[$service] ?? null;
            unset($GLOBALS[$service]);
        }
        $this->previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
    }

    protected function tearDown(): void
    {
        Collage::reset();
        PathUtility::$rootPathCache = $this->previousRoot;
        $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        foreach ($this->previousServices as $name => $service) {
            if ($service === null) {
                unset($GLOBALS[$name]);
            } else {
                $GLOBALS[$name] = $service;
            }
        }
        (new Filesystem())->remove($this->root);
    }

    private function editor(): StripDesignEditorService
    {
        return new StripDesignEditorService(new StripDesignService(new NullLogger()));
    }

    private function useFixture(string $id): void
    {
        (new Filesystem())->mirror(self::FIXTURES . '/' . $id, $this->strips . '/' . $id);
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function sheetData(string $picture, array $changes = []): array
    {
        $data = json_decode((string) file_get_contents(self::FIXTURES . '/sheet-4/strip.json'), true);
        unset($data['id']);

        return array_replace($data, ['templateImage' => $picture], $changes);
    }

    /**
     * @param \Closure(): mixed $call
     */
    private static function assertRefused(string $reason, \Closure $call, string $message = ''): void
    {
        try {
            $call();
        } catch (StripDesignException $e) {
            self::assertSame($reason, $e->reason, $message . ' ' . $e->getMessage());

            return;
        }
        self::fail('Not refused: ' . $reason . ' ' . $message);
    }

    /**
     * Left half red and right half blue, with see-through holes.
     *
     * @param list<array{int, int, int, int}> $holes Left, top, right, bottom
     */
    private function saveTemplate(string $name, int $width, int $height, array $holes = []): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height, self::RED);
        imagefilledrectangle($image, intdiv($width, 2), 0, $width, $height, self::BLUE);
        foreach ($holes as $hole) {
            imagefilledrectangle($image, $hole[0], $hole[1], $hole[2], $hole[3], 0x7F000000);
        }
        $file = $this->root . '/' . $name;
        str_ends_with($name, '.png') ? imagepng($image, $file) : imagejpeg($image, $file, 100);

        return $file;
    }

    private function open(string $url): \GdImage
    {
        $image = imagecreatefromstring((string) file_get_contents($this->root . (string) parse_url($url, PHP_URL_PATH)));
        self::assertNotFalse($image);

        return $image;
    }

    private static function assertColor(int $expected, \GdImage $image, int $x, int $y, int $delta = 0): void
    {
        $actual = imagecolorat($image, $x, $y);
        foreach ([24, 16, 8, 0] as $shift) {
            self::assertEqualsWithDelta($expected >> $shift & 0xFF, $actual >> $shift & 0xFF, $delta, sprintf('%08X at %d x %d', $actual, $x, $y));
        }
    }

    public function testAPictureInTheRightSizeIsKeptByteByByte(): void
    {
        $file = self::FIXTURES . '/sheet-4/template.png';
        $picture = $this->editor()->importTemplate($file);

        self::assertMatchesRegularExpression('~^template-[0-9a-f]{16}\.png$~', $picture['name']);
        self::assertSame('/private/strips/.pictures/' . $picture['name'], $picture['url']);
        self::assertSame([$picture['name'], $picture['url']], [$picture['original'], $picture['originalUrl']]);
        self::assertSame(['two-up-sheet', 'underlay', ['width' => 1200, 'height' => 1800], 0, []], [$picture['sheetMode'], $picture['renderLayer'], $picture['canvas'], $picture['shotCount'], $picture['slots']]);
        self::assertFileEquals($file, $this->strips . '/.pictures/' . $picture['name']);
        self::assertSame($picture, $this->editor()->importTemplate($file));
        self::assertCount(1, glob($this->strips . '/.pictures/*') ?: []);
        self::assertSame([], $this->editor()->list(), 'An import is no design');
        self::assertStringNotContainsString($this->root, json_encode($picture, JSON_THROW_ON_ERROR));
    }

    public function testLargerPicturesAreScaledAndStaySeeThrough(): void
    {
        $picture = $this->editor()->importTemplate($this->saveTemplate('strip.png', 1200, 3600, [[100, 200, 1099, 1199], [100, 2000, 1099, 2999]]));
        self::assertSame(['single-strip', 'overlay', 2], [$picture['sheetMode'], $picture['renderLayer'], $picture['shotCount']]);
        self::assertSame(['index' => 1, 'x' => 48, 'y' => 98, 'w' => 504, 'h' => 504, 'fit' => 'cover'], $picture['slots'][0]);
        self::assertSame(['index' => 2, 'x' => 48, 'y' => 998, 'w' => 504, 'h' => 504, 'fit' => 'cover'], $picture['slots'][1]);

        $image = $this->open($picture['url']);
        self::assertSame([600, 1800], [imagesx($image), imagesy($image)]);
        self::assertColor(self::RED, $image, 10, 10);
        self::assertColor(self::RED, $image, 49, 300);
        self::assertSame(127, imagecolorat($image, 50, 300) >> 24);
        self::assertColor(self::BLUE, $image, 590, 1790);
    }

    public function testALargePngFitsIntoTheMemoryOfTheWindowsBooth(): void
    {
        $file = $this->root . '/large.png';
        $image = imagecreatetruecolor(4000, 6000);
        imagefilledellipse($image, 2000, 3000, 900, 900, self::RED);
        imagepng($image, $file);
        unset($image);
        $code = sprintf(
            'require %s; ini_set("memory_limit", "128M"); echo Photobooth\Utility\StripTemplateUtility::open(%s)["sheetMode"];',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export($file, true)
        );
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        self::assertSame('two-up-sheet', $output);
    }

    public function testPicturesFromAPhoneAreTurnedUpright(): void
    {
        $file = $this->saveTemplate('phone.jpg', 1800, 1200);
        self::assertRefused('picture_shape', fn (): array => $this->editor()->importTemplate($file));
        // Camera data: turn a quarter to the right. This puts the left half on top.
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $content = (string) file_get_contents($file);
        file_put_contents($file, substr($content, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($content, 2));

        $picture = $this->editor()->importTemplate($file);
        self::assertSame('two-up-sheet', $picture['sheetMode']);
        $image = $this->open($picture['url']);
        self::assertSame([1200, 1800], [imagesx($image), imagesy($image)]);
        self::assertColor(self::RED, $image, 1190, 10, 3);
        self::assertColor(self::BLUE, $image, 10, 1790, 3);
    }

    public function testWrongPicturesAreRefusedWithTheReason(): void
    {
        $cases = [
            'poster with strips' => ['picture_shape', $this->saveTemplate('poster.png', 1078, 1032)],
            'landscape sheet' => ['picture_shape', $this->saveTemplate('landscape.png', 1800, 1200)],
            'square' => ['picture_shape', $this->saveTemplate('square.jpg', 2000, 2000)],
            'almost a sheet' => ['picture_shape', $this->saveTemplate('almost.png', 1240, 1800)],
            'small strip' => ['picture_too_small', $this->saveTemplate('small.png', 599, 1799)],
            'small sheet' => ['picture_too_small', $this->saveTemplate('small.jpg', 800, 1200)],
        ];
        $file = $this->root . '/';
        imagegif(imagecreatetruecolor(600, 1800), $file . 'gif.png');
        $cases['GIF'] = ['picture_type', $file . 'gif.png'];
        file_put_contents($file . 'text.png', '<?php echo 1;');
        $cases['text'] = ['picture_type', $file . 'text.png'];
        file_put_contents($file . 'empty.png', '');
        $cases['empty'] = ['picture_damaged', $file . 'empty.png'];
        $cases['missing'] = ['picture_damaged', $file . 'missing.png'];
        foreach (['png', 'jpg'] as $extension) {
            $content = (string) file_get_contents($this->saveTemplate('full.' . $extension, 1200, 1800));
            file_put_contents($file . 'half.' . $extension, substr($content, 0, intdiv(strlen($content), 2)));
            $cases['half ' . $extension] = ['picture_damaged', $file . 'half.' . $extension];
        }
        // The header alone promises 20000 x 60000 px. It has to be refused before any memory is used.
        $header = pack('N2', 20000, 60000) . "\x08\x06\0\0\0";
        file_put_contents($file . 'bomb.png', "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . $header . pack('N', crc32('IHDR' . $header)));
        $cases['too many pixels'] = ['picture_too_large', $file . 'bomb.png'];
        $handle = fopen($file . 'huge.png', 'wb');
        self::assertIsResource($handle);
        fwrite($handle, (string) file_get_contents($file . 'full.png'));
        ftruncate($handle, 41943041);
        fclose($handle);
        $cases['too many bytes'] = ['picture_too_large', $file . 'huge.png'];

        foreach ($cases as $name => [$reason, $path]) {
            self::assertRefused($reason, fn (): array => $this->editor()->importTemplate($path), $name);
        }
        self::assertSame([], glob($this->strips . '/.pictures/*') ?: []);
    }

    public function testSlotsAreSuggestedForBothHalves(): void
    {
        $file = $this->saveTemplate('sheet.png', 1200, 1800, [
            // The right half has two places next to each other in the first row.
            [900, 105, 1099, 304], [650, 100, 849, 299], [650, 400, 1149, 799],
            [50, 900, 549, 1299], [50, 100, 549, 499],
            // Too small, and a hole across the cut
            [10, 10, 30, 30], [500, 1500, 699, 1699],
        ]);
        $picture = $this->editor()->importTemplate($file);

        self::assertSame(4, $picture['shotCount']);
        self::assertSame(
            [[1, 48, 98, 504, 404], [2, 48, 898, 504, 404], [3, 498, 1498, 102, 204], [1, 648, 98, 204, 204], [2, 898, 103, 204, 204], [3, 648, 398, 504, 404], [4, 600, 1498, 102, 204]],
            array_map(static fn (array $slot): array => array_values(array_slice($slot, 0, 5)), $picture['slots'])
        );
        self::assertSame(['shotCount' => 4, 'slots' => $picture['slots'], 'source' => 'holes', 'problem' => null, 'front' => 'none'], $this->editor()->suggestSlots($picture['name']));

        // A see-through edge around everything is no place for a photo.
        $picture = $this->editor()->importTemplate($this->saveTemplate('edge.png', 600, 1800, [[0, 0, 599, 9], [0, 1790, 599, 1799], [0, 0, 9, 1799], [590, 0, 599, 1799]]));
        self::assertSame(['underlay', 0, []], [$picture['renderLayer'], $picture['shotCount'], $picture['slots']]);
    }

    private function saveSheet(string $name, \GdImage $image): string
    {
        $file = $this->root . '/' . $name;
        str_ends_with($name, 'png') ? imagepng($image, $file) : imagejpeg($image, $file, 80);

        return $file;
    }

    public function testFramesOfCanvaBecomeLinkedBoxesAndHoles(): void
    {
        $sheet = CanvaSheet::draw();
        // The line of the artwork stays where it is.
        imagefilledrectangle($sheet, 604, 0, 605, 1799, 0xFFFFFF);
        $editor = $this->editor();
        $picture = $editor->importTemplate($this->saveSheet('canva.png', $sheet));

        self::assertSame(['underlay', 'frames', null, 'none', 3], [$picture['renderLayer'], $picture['source'], $picture['problem'], $picture['front'], $picture['shotCount']]);
        self::assertSame([1, 2, 3, 1, 2, 3], array_column($picture['slots'], 'index'));
        self::assertSame(['left-1', 'left-2', 'left-3', 'right-1', 'right-2', 'right-3'], array_column($picture['slots'], 'id'));
        self::assertSame(['right-1', 'right-2', 'right-3', 'left-1', 'left-2', 'left-3'], array_column($picture['slots'], 'linkedSlotId'));
        foreach ($picture['slots'] as $number => $slot) {
            // Each half keeps its own position.
            self::assertEqualsWithDelta(CanvaSheet::FRAMES[$number], [$slot['x'], $slot['y'], $slot['w'], $slot['h']], 2);
        }
        self::assertNotNull($picture['cutLine']);
        self::assertSame([true, false], [$picture['cutLine']['isStraight'], $picture['cutLine']['isCentered']]);

        $cut = $editor->cutFrames($picture['name']);
        self::assertSame(['overlay', 'holes', $picture['name']], [$cut['renderLayer'], $cut['source'], $cut['original']]);
        self::assertSame(array_column($picture['slots'], 'linkedSlotId'), array_column($cut['slots'], 'linkedSlotId'));
        self::assertFileExists($this->strips . '/.pictures/' . $picture['name']);
        $holes = $editor->suggestSlots($cut['name']);
        self::assertSame('holes', $holes['source']);
        foreach ($holes['slots'] as $number => $slot) {
            self::assertEqualsWithDelta(array_values(array_slice($cut['slots'][$number], 1, 4)), [$slot['x'], $slot['y'], $slot['w'], $slot['h']], 3);
        }
        self::assertRefused('no_area', fn (): array => $editor->cutFrames($cut['name']));

        $saved = $editor->save(self::sheetData($cut['name'], ['name' => 'Canva', 'schemaVersion' => 3, 'shotCount' => 3, 'renderLayer' => 'overlay', 'slots' => $cut['slots']]));
        self::assertSame(['left-1', 'right-1', 'left-2', 'right-2', 'left-3', 'right-3'], array_column($saved['data']['slots'] ?? [], 'id'));

        // A JPG has other colors at the edges.
        $picture = $editor->importTemplate($this->saveSheet('canva.jpg', CanvaSheet::draw()));
        if ($picture['source'] === null) {
            self::assertSame('jpg', $picture['problem']);
        }
    }

    public function testHalvesWithOtherPlacesAreNotLinked(): void
    {
        $slots = $this->editor()->importTemplate($this->saveTemplate('other.png', 1200, 1800, [[50, 100, 549, 499], [650, 900, 1149, 1299]]))['slots'];
        self::assertCount(2, $slots);
        self::assertSame([], array_column($slots, 'linkedSlotId'));
    }

    public function testNewFieldsAreKeptAndOnlyWrittenIfTheyAreUsed(): void
    {
        $editor = $this->editor();
        $picture = $editor->importTemplate($this->saveTemplate('sheet.png', 1200, 1800))['name'];
        $read = fn (string $id): array => (array) json_decode((string) file_get_contents($this->strips . '/' . $id . '/strip.json'), true);

        $plain = $editor->save(self::sheetData($picture, ['name' => 'Plain', 'schemaVersion' => 3, 'cutGuide' => ['safeZone' => 24], 'printCalibration' => ['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 100]]));
        self::assertSame(2, $read($plain['id'])['schemaVersion'], 'The booth before can read it');
        self::assertArrayNotHasKey('printCalibration', $read($plain['id']));
        self::assertSame(['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 100], $plain['data']['printCalibration'] ?? null);

        $slots = self::sheetData($picture)['slots'];
        $left = array_key_first(array_filter($slots, static fn (array $slot): bool => $slot['x'] < 600 && $slot['index'] === 1));
        $right = array_key_first(array_filter($slots, static fn (array $slot): bool => $slot['x'] >= 600 && $slot['index'] === 1));
        $slots[$left] += ['id' => 'a', 'linkedSlotId' => 'b'];
        $slots[$right] += ['id' => 'b', 'linkedSlotId' => 'a'];
        $changes = ['name' => 'New', 'schemaVersion' => 3, 'slots' => $slots, 'cutGuide' => ['safeZone' => 40], 'printCalibration' => ['offsetX' => -5, 'offsetY' => 7, 'bleedScale' => 98.5]];
        $new = $editor->save(self::sheetData($picture, $changes));
        self::assertSame(3, $read($new['id'])['schemaVersion']);
        self::assertSame($changes['printCalibration'], $read($new['id'])['printCalibration']);

        $check = static function (?array $data) use ($changes): void {
            self::assertNotNull($data);
            self::assertSame([$changes['cutGuide'], $changes['printCalibration']], [$data['cutGuide'], $data['printCalibration']]);
            self::assertEqualsCanonicalizing(['a', 'b'], array_values(array_filter(array_column($data['slots'], 'linkedSlotId'))));
        };
        $check($new['data']);
        $check($editor->duplicate($new['id'])['data']);
        $check($editor->readPackage($this->savePackage($editor->export($new['id'], false)['content']))['data']);
        $check($editor->setEnabled($new['id'], false, $new['token'])['data']);

        $old = DesignPackage::open($this->savePackage($editor->export($new['id'], false, true)['content']), 'strip.json', 2);
        self::assertSame(2, $old->data['schemaVersion']);
        self::assertSame([], array_column($old->data['slots'], 'id'));
        self::assertArrayNotHasKey('cutGuide', $old->data);
        self::assertArrayNotHasKey('printCalibration', $old->data);
    }

    public function testWholeBoxesAreCutOutOfACopy(): void
    {
        $editor = $this->editor();
        $picture = $editor->importTemplate($this->saveTemplate('sheet.jpg', 1200, 1800));
        $before = hash_file('sha256', $this->strips . '/.pictures/' . $picture['name']);
        $cut = $editor->cutOut($picture['name'], [['x' => 100, 'y' => 100, 'w' => 400, 'h' => 300], ['index' => 1, 'x' => 700, 'y' => 100, 'w' => 400, 'h' => 300, 'fit' => 'cover']], radius: 40);

        self::assertMatchesRegularExpression('~^cut-[0-9a-f]{16}-[0-9a-f]{16}\.png$~', $cut['name']);
        self::assertSame([$picture['name'], 'overlay', 1], [$cut['original'], $cut['renderLayer'], $cut['shotCount']]);
        self::assertSame($before, hash_file('sha256', $this->strips . '/.pictures/' . $picture['name']));
        $image = $this->open($cut['url']);
        $source = $this->open($picture['url']);
        self::assertSame(imagecolorat($source, 102, 102), imagecolorat($image, 102, 102), 'Round corner');
        self::assertSame(imagecolorat($source, 99, 250), imagecolorat($image, 99, 250));
        foreach ([[100, 250], [499, 250], [300, 100], [300, 399], [113, 113], [900, 250]] as [$x, $y]) {
            self::assertSame(127, imagecolorat($image, $x, $y) >> 24, $x . ' x ' . $y);
        }

        // Cut again from the result: both cuts, and the way back stays.
        $again = $editor->cutOut($cut['name'], [['x' => 100, 'y' => 600, 'w' => 400, 'h' => 300]]);
        self::assertSame([$picture['name'], 2], [$again['original'], $again['shotCount']]);

        foreach ([[], 'x', ['a' => 1], [1], array_fill(0, 13, ['x' => 0, 'y' => 0, 'w' => 60, 'h' => 60]), [['x' => 0, 'y' => 0, 'w' => 49, 'h' => 60]], [['x' => 1150, 'y' => 0, 'w' => 60, 'h' => 60]], [['x' => 0.5, 'y' => 0, 'w' => 60, 'h' => 60]]] as $boxes) {
            self::assertRefused('invalid', fn (): array => $editor->cutOut($picture['name'], $boxes));
        }
        self::assertRefused('invalid', fn (): array => $editor->cutOut($picture['name'], [['x' => 0, 'y' => 0, 'w' => 60, 'h' => 60]], radius: -1));
        self::assertRefused('invalid', fn (): array => $editor->cutOut($picture['name'], [['x' => 0, 'y' => 0, 'w' => 60, 'h' => 60]], true, tolerance: 101));
    }

    public function testPlainAreaIsCutOutWithoutTheArtworkAroundIt(): void
    {
        $image = imagecreatetruecolor(600, 1800);
        imagefill($image, 0, 0, self::RED);
        imagefilledellipse($image, 300, 400, 400, 400, self::GRAY);
        imagefilledrectangle($image, 280, 380, 320, 420, 0x000000);
        // Slightly different, as in a JPG, and the same color without a connection
        imagefilledrectangle($image, 200, 450, 250, 500, 0xE8E4DC);
        imagefilledrectangle($image, 110, 210, 125, 225, self::GRAY);
        imagepng($image, $this->root . '/circle.png');
        $picture = $this->editor()->importTemplate($this->root . '/circle.png');

        $box = [['x' => 90, 'y' => 190, 'w' => 420, 'h' => 420]];
        $cut = $this->editor()->cutOut($picture['name'], $box, true, tolerance: 5);
        self::assertSame(['overlay', 1], [$cut['renderLayer'], $cut['shotCount']]);
        $result = $this->open($cut['url']);
        foreach ([[300, 210], [220, 470], [110, 400]] as [$x, $y]) {
            self::assertSame(127, imagecolorat($result, $x, $y) >> 24, $x . ' x ' . $y);
        }
        self::assertColor(self::RED, $result, 100, 200);
        self::assertColor(self::GRAY, $result, 115, 215);
        self::assertColor(0x000000, $result, 300, 400);
        self::assertColor(self::RED, $result, 300, 1000);

        self::assertColor(0xE8E4DC, $this->open($this->editor()->cutOut($picture['name'], $box, true, tolerance: 1)['url']), 220, 470);

        // Only stripes of one pixel: nothing is connected.
        for ($y = 1000; $y < 1200; $y++) {
            imageline($image, 0, $y, 599, $y, [0x000000, 0xFFFFFF][$y % 2]);
        }
        imagepng($image, $this->root . '/stripes.png');
        $picture = $this->editor()->importTemplate($this->root . '/stripes.png');
        self::assertRefused('no_area', fn (): array => $this->editor()->cutOut($picture['name'], [['x' => 100, 'y' => 1010, 'w' => 100, 'h' => 100]], true));
    }

    public function testANewDesignIsSavedAndUsed(): void
    {
        $editor = $this->editor();
        $picture = $editor->importTemplate(self::FIXTURES . '/sheet-4/template.png');
        $data = self::sheetData($picture['name'], ['name' => 'Fröhliche Weihnachten!', 'group' => 'holidays']);
        $data['slots'][7] += ['zoom' => 1.25, 'rotation' => 0, 'filter' => 'grayscale'];
        $entry = $editor->save($data);

        self::assertSame(['frohliche-weihnachten', 'Fröhliche Weihnachten!', true, true, null], [$entry['id'], $entry['name'], $entry['enabled'], $entry['used'], $entry['reason']]);
        self::assertSame('/private/strips/frohliche-weihnachten/' . $picture['name'], $entry['templateUrl']);
        self::assertSame($picture['name'], $entry['original']);
        self::assertSame(1.25, $entry['data']['slots'][7]['zoom'] ?? null);
        self::assertSame([$entry], $editor->list());
        self::assertStringNotContainsString($this->root, json_encode($entry, JSON_THROW_ON_ERROR));

        $json = (string) file_get_contents($this->strips . '/' . $entry['id'] . '/strip.json');
        self::assertStringContainsString('"name": "Fröhliche Weihnachten!"', $json);
        self::assertStringEndsWith("}\n", $json);
        self::assertSame(['index' => 4, 'x' => 660, 'y' => 1260, 'w' => 480, 'h' => 360, 'fit' => 'cover', 'zoom' => 1.25, 'filter' => 'grayscale'], json_decode($json, true)['slots'][7]);
        self::assertSame([$entry['id']], array_column((new StripDesignService(new NullLogger()))->getMenu(), 'id'));

        // The next one with this name gets another ID, and an ID is used only once.
        self::assertSame('frohliche-weihnachten-2', $editor->save(['group' => 'b'] + $data)['id']);
        self::assertRefused('exists', fn (): array => $editor->save(['id' => $entry['id']] + $data));
        self::assertSame('2026', $editor->save(['name' => '2026', 'group' => 'c'] + $data)['id']);
        self::assertTrue($editor->get('2026')['used']);
        self::assertSame('con-2', $editor->save(['name' => 'CON', 'group' => 'd'] + $data)['id']);
        self::assertSame([], glob($this->strips . '/.new-*'));
        self::assertSame([], glob($this->strips . '/*/*.tmp'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedData(): array
    {
        return [
            'path as ID' => [['id' => '../a'], 'invalid'],
            'Windows device' => [['id' => 'nul'], 'invalid'],
            'ID as list' => [['id' => ['a']], 'invalid'],
            'version 1' => [['schemaVersion' => 1], 'invalid'],
            'no name' => [['name' => ''], 'invalid'],
            'broken UTF-8' => [['name' => "a\xFF"], 'invalid'],
            'unknown field' => [['x' => 1], 'invalid'],
            'no slots' => [['slots' => []], 'invalid'],
            'other canvas' => [['canvas' => ['width' => 600, 'height' => 1800]], 'invalid'],
            'overlay without holes' => [['renderLayer' => 'overlay'], 'invalid'],
            'picture as list' => [['templateImage' => ['a.png']], 'invalid'],
            'picture is no picture' => [['templateImage' => 'strip.json'], 'invalid'],
            'picture in another folder' => [['templateImage' => '../sheet-4/template.png'], 'picture_missing'],
            'picture in another folder, Windows' => [['templateImage' => '..\\sheet-4\\template.png'], 'picture_missing'],
            'picture of another design' => [['templateImage' => 'template.png'], 'picture_missing'],
        ];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('refusedData')]
    public function testWrongDataIsNotSaved(array $changes, string $reason): void
    {
        $this->useFixture('sheet-4');
        $picture = $this->editor()->importTemplate(self::FIXTURES . '/sheet-4/template.png');
        self::assertRefused($reason, fn (): array => $this->editor()->save(self::sheetData($picture['name'], ['name' => 'B', ...$changes])));
        self::assertSame(['.', '..', '.pictures', 'sheet-4'], scandir($this->strips));

        $token = $this->editor()->get('sheet-4')['token'];
        if (!isset($changes['id']) && $changes !== ['templateImage' => 'template.png']) {
            self::assertRefused($reason, fn (): array => $this->editor()->save(self::sheetData('template.png', ['id' => 'sheet-4', ...$changes]), $token));
            self::assertFileEquals(self::FIXTURES . '/sheet-4/strip.json', $this->strips . '/sheet-4/strip.json');
        }
    }

    public function testAnOldPageDoesNotReplaceANewerDesign(): void
    {
        $this->useFixture('sheet-4');
        $editor = $this->editor();
        $opened = $editor->get('sheet-4');
        self::assertNotNull($opened['data']);
        $saved = $editor->save(['name' => 'First'] + $opened['data'], $opened['token']);
        self::assertSame('First', $saved['name']);
        self::assertNotSame($opened['token'], $saved['token']);

        self::assertRefused('stale', fn (): array => $editor->save(['name' => 'Second'] + $opened['data'], $opened['token']));
        self::assertRefused('stale', fn (): array => $editor->setEnabled('sheet-4', false, $opened['token']));
        self::assertRefused('stale', fn () => $editor->delete('sheet-4', $opened['token']));
        self::assertSame($saved, $editor->get('sheet-4'));

        self::assertSame('Second', $editor->save(['name' => 'Second'] + $opened['data'], $saved['token'])['name']);
        $editor->delete('sheet-4', $editor->get('sheet-4')['token']);
        self::assertRefused('not_found', fn (): array => $editor->save($opened['data'], $saved['token']));
        self::assertRefused('not_found', fn (): array => $editor->get('sheet-4'));
        foreach (['', '..', '.pictures', 'sheet-4/..'] as $id) {
            self::assertRefused('not_found', fn () => $editor->delete($id, 'none'));
        }
    }

    public function testOnlyOneOfTwoPagesCanSaveAtTheSameTime(): void
    {
        $this->useFixture('sheet-4');
        $entry = $this->editor()->get('sheet-4');
        $script = $this->root . '/save.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';
            Photobooth\Utility\PathUtility::$rootPathCache = ' . var_export(PathUtility::$rootPathCache, true) . ';
            [$data, $token] = json_decode(stream_get_contents(STDIN), true);
            $editor = new Photobooth\Service\StripDesignEditorService(new Photobooth\Service\StripDesignService(new Psr\Log\NullLogger()));
            $data["name"] = "Page " . $argv[1];
            while (microtime(true) < (float) $argv[2]) { usleep(500); }
            try { echo "saved " . $editor->save($data, $token)["name"]; } catch (Photobooth\Exception\StripDesignException $e) { echo $e->reason; }');

        $run = function (mixed $input) use ($script): array {
            $start = (string) (microtime(true) + 0.7);
            $processes = [];
            for ($i = 1; $i <= 5; $i++) {
                $process = proc_open([PHP_BINARY, $script, (string) $i, $start], [['pipe', 'r'], ['pipe', 'w'], ['file', $this->root . '/errors.txt', 'a']], $pipes);
                self::assertIsResource($process);
                fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                $processes[] = [$process, $pipes[1]];
            }
            $results = [];
            foreach ($processes as [$process, $output]) {
                $results[] = (string) stream_get_contents($output);
                fclose($output);
                proc_close($process);
            }
            self::assertSame('', file_get_contents($this->root . '/errors.txt'));

            return $results;
        };

        $results = $run([$entry['data'], $entry['token']]);
        $saved = array_values(array_filter($results, static fn (string $result): bool => str_starts_with($result, 'saved')));
        self::assertCount(1, $saved, implode(', ', $results));
        self::assertCount(4, array_keys($results, 'stale', true));
        self::assertSame($saved[0], 'saved ' . $this->editor()->get('sheet-4')['name']);

        // Five new designs with the same ID
        $picture = $this->editor()->importTemplate(self::FIXTURES . '/sheet-4/template.png');
        $results = $run([self::sheetData($picture['name'], ['id' => 'new']), null]);
        self::assertCount(1, array_filter($results, static fn (string $result): bool => str_starts_with($result, 'saved')), implode(', ', $results));
        self::assertCount(4, array_keys($results, 'exists', true));
    }

    public function testPicturesThatAreNotNeededAnymoreAreRemovedLater(): void
    {
        $editor = $this->editor();
        $folder = $this->strips . '/a/';
        $boxes = array_slice(self::sheetData('')['slots'], 0);
        $original = $editor->importTemplate(self::FIXTURES . '/sheet-4/template.png')['name'];
        $first = $editor->cutOut($original, $boxes)['name'];
        $entry = $editor->save(self::sheetData($first, ['id' => 'a', 'renderLayer' => 'overlay']));
        self::assertSame([$first, $original], [$entry['data']['templateImage'] ?? null, $entry['original']]);
        copy($folder . $original, $folder . 'my artwork.png');

        // Cut again from the picture in the folder of the design, long after the import is gone.
        array_map(unlink(...), glob($this->strips . '/.pictures/*') ?: []);
        self::assertNotNull($entry['original']);
        $second = $editor->cutOut($entry['original'], $boxes, radius: 30, id: 'a')['name'];
        self::assertNotSame($first, $second);
        foreach ([$first, $original, 'my artwork.png'] as $name) {
            touch($folder . $name, time() - 5 * 86400);
        }
        $entry = $editor->save(['templateImage' => $second] + $entry['data'], $entry['token']);
        self::assertSame($original, $entry['original']);
        self::assertFileExists($folder . $first, 'Open pages may still show it');

        touch($folder . $first, time() - 2 * 86400);
        self::assertNotNull($entry['data']);
        $editor->save(['name' => 'B'] + $entry['data'], $entry['token']);
        self::assertSame([$second, 'my artwork.png', 'strip.json', $original], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));

        // Imports that were never saved stay for a week.
        $waiting = $this->strips . '/.pictures/' . $second;
        touch($waiting, time() - 6 * 86400);
        $editor->importTemplate(self::FIXTURES . '/sheet-4/template.png');
        self::assertFileExists($waiting);
        touch($waiting, time() - 8 * 86400);
        $editor->importTemplate(self::FIXTURES . '/sheet-4/template.png');
        self::assertFileDoesNotExist($waiting);
    }

    public function testOldAndBrokenDesignsAreListedAndCanBeRepaired(): void
    {
        $this->useFixture('test-3');
        $this->useFixture('test-4');
        rename($this->strips . '/test-4', $this->strips . '/broken');
        mkdir($this->strips . '/empty');
        mkdir($this->strips . '/text');
        file_put_contents($this->strips . '/text/strip.json', '{"name": "Text",');
        $editor = $this->editor();
        $entries = array_column($editor->list(), null, 'id');

        self::assertSame(['broken', 'empty', 'test-3', 'text'], array_keys($entries));
        self::assertSame([true, false, null], [$entries['broken']['enabled'], $entries['broken']['used'], $entries['broken']['data']]);
        self::assertStringContainsString('folder name', (string) $entries['broken']['reason']);
        self::assertStringContainsString('missing', (string) $entries['empty']['reason']);
        self::assertStringContainsString('JSON', (string) $entries['text']['reason']);
        self::assertRefused('invalid', fn (): array => $editor->setEnabled('text', false, $entries['text']['token']));
        self::assertRefused('invalid', fn (): array => $editor->setEnabled('broken', true, $entries['broken']['token']));
        self::assertRefused('invalid', fn (): array => $editor->duplicate('broken'));
        self::assertFalse($editor->setEnabled('broken', false, $entries['broken']['token'])['enabled']);
        $editor->delete('empty', $entries['empty']['token']);
        $editor->delete('text', $entries['text']['token']);

        // An old file stays version 1 until it is saved.
        $entry = $entries['test-3'];
        self::assertSame([3, 'single-strip', 'overlay', 'overlay.png'], [$entry['data']['schemaVersion'] ?? null, $entry['data']['sheetMode'] ?? null, $entry['data']['renderLayer'] ?? null, $entry['data']['templateImage'] ?? null]);
        $entry = $editor->setEnabled('test-3', false, $entry['token']);
        self::assertSame([false, false, null], [$entry['enabled'], $entry['used'], $entry['reason']]);
        self::assertStringContainsString('"schemaVersion": 1', (string) file_get_contents($this->strips . '/test-3/strip.json'));
        self::assertNotNull($entry['data']);
        $entry = $editor->save(['enabled' => true] + $entry['data'], $entry['token']);
        self::assertTrue($entry['used']);
        self::assertStringContainsString('"schemaVersion": 2', (string) file_get_contents($this->strips . '/test-3/strip.json'));
        self::assertFileEquals(self::FIXTURES . '/test-3/overlay.png', $this->strips . '/test-3/overlay.png');

        // Pictures added by hand can be cut as well. A copy is kept for the way back.
        $cut = $editor->cutOut('overlay.png', [['x' => 0, 'y' => 0, 'w' => 600, 'h' => 50]], id: 'test-3');
        self::assertMatchesRegularExpression('~^template-~', $cut['original']);
        self::assertRefused('picture_missing', fn (): array => $editor->cutOut('overlay.png', [['x' => 0, 'y' => 0, 'w' => 600, 'h' => 50]]));
    }

    public function testCopiesAndTheSwitch(): void
    {
        $this->useFixture('sheet-4');
        $editor = $this->editor();
        $copy = $editor->duplicate('sheet-4');
        self::assertSame(['sheet-5', 'Sheet 5', false, false], [$copy['id'], $copy['name'], $copy['enabled'], $copy['used']]);
        self::assertFileEquals($this->strips . '/sheet-4/template.png', $this->strips . '/sheet-5/template.png');
        self::assertSame('beach', $editor->duplicate('sheet-4', 'Beach')['id']);
        self::assertRefused('invalid', fn (): array => $editor->duplicate('sheet-4', str_repeat('a', 41)));
        self::assertRefused('not_found', fn (): array => $editor->duplicate('gone'));

        self::assertTrue($editor->setEnabled('sheet-5', true, $copy['token'])['used']);
        // Two with the same group and number of photos: the first one by ID is used, and the page can say why.
        foreach (['sheet-4', 'sheet-5'] as $id) {
            $entry = $editor->get($id);
            self::assertNotNull($entry['data']);
            $editor->save(['group' => 'x'] + $entry['data'], $entry['token']);
        }
        self::assertTrue($editor->get('sheet-4')['used']);
        self::assertFalse($editor->get('sheet-5')['used']);
        self::assertStringContainsString('sheet-4', (string) $editor->get('sheet-5')['reason']);
        self::assertNotNull($editor->get('sheet-5')['data']);

        $editor->delete('sheet-4', $editor->get('sheet-4')['token']);
        self::assertTrue($editor->get('sheet-5')['used']);
        $deleted = glob($this->strips . '/.deleted/*-sheet-4') ?: [];
        self::assertCount(1, $deleted);
        self::assertFileExists($deleted[0] . '/strip.json');
        rename($deleted[0], $this->strips . '/.deleted/' . (time() - 31 * 86400) . '-abcdef-sheet-4');
        $editor->delete('beach', $editor->get('beach')['token']);
        self::assertSame([], glob($this->strips . '/.deleted/*-sheet-4'));
    }

    public function testPreviewOfUnsavedDataWithSamplePhotos(): void
    {
        $editor = $this->editor();
        $picture = $editor->importTemplate(self::FIXTURES . '/sheet-4/template.png');
        $data = self::sheetData($picture['name'], ['shotCount' => 2, 'slots' => [
            ['index' => 1, 'x' => 100, 'y' => 100, 'w' => 400, 'h' => 600, 'fit' => 'cover'],
            ['index' => 2, 'x' => 700, 'y' => 100, 'w' => 400, 'h' => 600, 'fit' => 'cover', 'filter' => 'negate'],
        ]]);
        unset($data['name'], $data['schemaVersion']);

        $preview = $editor->renderPreview($data);
        self::assertSame([1200, 1800], [imagesx($preview), imagesy($preview)]);
        self::assertColor(self::RED, $preview, 10, 10);
        self::assertColor(self::BLUE, $preview, 1190, 10);
        self::assertColor(0xFF0000, $preview, 300, 400);
        self::assertColor(0xFF00FF, $preview, 900, 400);
        self::assertSame([1200, 1800], [imagesx(PrintSheetUtility::create($preview)), imagesy(PrintSheetUtility::create($preview))]);

        $photo = imagecreatetruecolor(300, 300);
        imagefill($photo, 0, 0, 0x123456);
        self::assertColor(0x123456, $editor->renderPreview($data, [$photo, $photo]), 300, 400);
        self::assertRefused('invalid', fn (): \GdImage => $editor->renderPreview(['slots' => []] + $data));
        self::assertRefused('invalid', fn (): \GdImage => $editor->renderPreview('x'));
        self::assertRefused('picture_missing', fn (): \GdImage => $editor->renderPreview(['templateImage' => 'template-0123456789abcdef.png'] + $data));
        self::assertSame([], $editor->list());
    }

    private function savePackage(string $content): string
    {
        $file = $this->root . '/upload.zip';
        file_put_contents($file, $content);

        return $file;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function seasonalDesigns(): iterable
    {
        foreach (glob(dirname(__DIR__, 3) . '/resources/strips/*', GLOB_ONLYDIR) ?: [] as $folder) {
            yield basename($folder) => [basename($folder)];
        }
    }

    public function testThereAreEighteenSeasonalDesigns(): void
    {
        self::assertCount(18, iterator_to_array(self::seasonalDesigns()));
    }

    #[DataProvider('seasonalDesigns')]
    public function testASeasonalDesignIsTheSameAfterDownloadAndUpload(string $id): void
    {
        $shipped = $this->root . '/resources/strips/' . $id;
        (new Filesystem())->mirror(dirname(__DIR__, 3) . '/resources/strips/' . $id, $shipped);
        $editor = $this->editor();
        // A choice of this booth, which is not for others
        $editor->changeSeasonal([$id], ['enabled' => true, 'season' => ['from' => '02-01', 'to' => '02-02']]);

        $file = $editor->export($id, false);
        self::assertSame(['strip-' . $id . '.zip', 'application/zip'], [$file['name'], $file['type']]);
        $upload = $editor->readPackage($this->savePackage($file['content']));
        self::assertSame([$id, true], [$upload['existing']['id'] ?? null, $upload['existing']['isSeasonal'] ?? null]);
        self::assertFalse($upload['isCovered']);
        $data = array_replace($upload['data'], ['name' => $upload['newName'], 'group' => $upload['newName']]);
        unset($data['id']);
        $saved = $editor->save($data);

        self::assertFalse($saved['enabled'], 'Off until staff turn it on');
        self::assertFalse($saved['isSeasonal']);
        $before = json_decode((string) file_get_contents($shipped . '/strip.json'), true);
        self::assertIsArray($saved['data']);
        self::assertSame($before['name'] . ' 2', $saved['name']);
        self::assertSame($before['season'], $saved['season']);
        foreach (['shotCount', 'sheetMode', 'renderLayer', 'canvas'] as $field) {
            self::assertSame($before[$field], $saved['data'][$field]);
        }
        self::assertSame($before['slots'], array_map(static fn (array $slot): array => array_slice($slot, 0, 6), $saved['data']['slots']));
        self::assertSamePicture($shipped . '/template.png', $this->strips . '/' . $saved['id'] . '/' . $saved['data']['templateImage']);

        // Once more, now as an own design
        $again = $editor->readPackage($this->savePackage($editor->export($saved['id'], false)['content']));
        self::assertSame($saved['data'], $again['data'], 'Also the same picture');
        self::assertSame($saved['token'], $again['existing']['token'] ?? null);
        self::assertFileEquals($shipped . '/template.png', $this->savePackage($editor->export($id, true)['content']));
    }

    private static function assertSamePicture(string $expected, string $actual): void
    {
        [$a, $b] = [imagecreatefrompng($expected), imagecreatefrompng($actual)];
        self::assertNotFalse($a);
        self::assertNotFalse($b);
        self::assertSame([imagesx($a), imagesy($a)], [imagesx($b), imagesy($b)]);
        imagepalettetotruecolor($a);
        imagepalettetotruecolor($b);
        for ($y = 0; $y < imagesy($a); $y += 3) {
            for ($x = 0; $x < imagesx($a); $x += 3) {
                if (imagecolorat($a, $x, $y) !== imagecolorat($b, $x, $y)) {
                    self::fail('Another color at ' . $x . ', ' . $y);
                }
            }
        }
    }

    public function testTheOldVersionOfAReplacedDesignIsKept(): void
    {
        $this->useFixture('test-4');
        $editor = $this->editor();
        $old = $editor->get('test-4');
        $picture = $editor->importTemplate($this->saveTemplate('full.png', 600, 1800))['name'];
        $data = $editor->proposePicture('test-4', $picture)['data'];
        $getKept = fn (): array => glob($this->strips . '/.deleted/*') ?: [];

        self::assertRefused(StripDesignException::STALE, static fn () => $editor->save($data, 'old', true));
        self::assertRefused(StripDesignException::INVALID, static fn () => $editor->save(['shotCount' => 0] + $data, $old['token'], true));
        self::assertSame([], $getKept(), 'Only if something is replaced');
        // A folder that cannot be made: the old design stays as it is.
        file_put_contents($this->strips . '/.deleted', '');
        chmod($this->strips . '/.deleted', 0666);
        self::assertRefused(StripDesignException::STORAGE, static fn () => $editor->save($data, $old['token'], true));
        self::assertSame($old, $editor->get('test-4'));
        self::assertSame([], glob($this->strips . '/.new-*') ?: []);
        unlink($this->strips . '/.deleted');

        $new = $editor->save($data, $old['token'], true);
        self::assertSame($picture, $new['data']['templateImage'] ?? null);
        self::assertCount(1, $getKept());
        $kept = $getKept()[0];
        self::assertMatchesRegularExpression('/^\d+-[0-9a-f]{6}-test-4$/D', basename($kept));
        foreach (['strip.json', 'overlay.png'] as $name) {
            self::assertFileEquals(self::FIXTURES . '/test-4/' . $name, $kept . '/' . $name);
        }
        $new = $editor->save($data, $new['token']);
        self::assertCount(1, $getKept(), 'Not for each change in the editor');

        // Back again as the guide says
        $editor->delete('test-4', $new['token']);
        rename($kept, $this->strips . '/test-4');
        $restored = $editor->get('test-4');
        self::assertSame([$old['token'], $old['data'], $old['used']], [$restored['token'], $restored['data'], $restored['used']]);

        rename($getKept()[0], $this->strips . '/.deleted/' . (time() - 31 * 86400) . '-abcdef-test-4');
        $editor->save($data, $old['token'], true);
        self::assertCount(1, $getKept(), 'Gone after 30 days');
        self::assertStringNotContainsString('abcdef', $getKept()[0]);
    }

    public function testVersionsForThreeAndFourPhotosComeTogetherAgain(): void
    {
        foreach (['summer-a', 'summer-a-3'] as $id) {
            (new Filesystem())->mirror(dirname(__DIR__, 3) . '/resources/strips/' . $id, $this->root . '/resources/strips/' . $id);
        }
        $editor = $this->editor();
        $names = [];
        foreach (['summer-a', 'summer-a-3', 'summer-a-3'] as $id) {
            $upload = $editor->readPackage($this->savePackage($editor->export($id, false)['content']));
            $names[] = $upload['newName'];
            $data = array_replace($upload['data'], ['name' => $upload['newName'], 'group' => $upload['newName']]);
            unset($data['id']);
            $editor->save($data);
        }
        self::assertSame($names[0], $names[1]);
        self::assertNotSame($names[0], $names[2]);
    }

    public function testAnUploadedDesignReplacesOnlyWithTheTokenAndKeepsAStartedStrip(): void
    {
        $this->useFixture('test-4');
        $editor = $this->editor();
        $designs = new StripDesignService(new NullLogger());
        $started = $designs->forStrip('a.jpg', 'test-4', true);
        $content = $editor->export('test-4', false)['content'];
        self::assertStringNotContainsString('overlay.png', $content, 'The picture is called template.png');

        $upload = $editor->readPackage($this->savePackage($content));
        self::assertSame([], glob($this->strips . '/.pictures/*.tmp') ?: []);
        self::assertSame('test-4', $upload['data']['id']);
        self::assertRefused(StripDesignException::EXISTS, static fn () => $editor->save($upload['data']));
        self::assertRefused(StripDesignException::STALE, static fn () => $editor->save($upload['data'], 'old'));
        self::assertTrue($editor->get('test-4')['enabled'], 'Nothing is changed before');
        $saved = $editor->save($upload['data'], $upload['existing']['token'] ?? '');
        self::assertFalse($saved['enabled']);
        self::assertSame($started, $designs->forStrip('a.jpg', 'test-4'));

        // Deleted since then: it is added again with its ID, and the deleted one stays in the bin.
        $editor->delete('test-4', $saved['token']);
        $upload = $editor->readPackage($this->savePackage($content));
        self::assertNull($upload['existing']);
        self::assertSame('test-4', $editor->save($upload['data'])['id']);
        self::assertCount(1, glob($this->strips . '/.deleted/*-test-4') ?: []);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedPackages(): array
    {
        return [
            'unknown field' => [['script' => 'x'], StripDesignException::INVALID],
            'ID with a path' => [['id' => '../a'], StripDesignException::INVALID],
            'no ID' => [['id' => null], StripDesignException::INVALID],
            'box outside' => [['slots' => [['index' => 1, 'x' => 9000, 'y' => 0, 'w' => 100, 'h' => 100, 'fit' => 'cover']], 'shotCount' => 1], StripDesignException::INVALID],
            'picture as a list' => [['templateImage' => ['a']], StripDesignException::INVALID],
            'version 0' => [['schemaVersion' => 0], StripDesignException::INVALID],
            'other picture' => [['templateImage' => '../template.png'], DesignPackageException::MISSING_FILE],
            'no picture' => [['templateImage' => null], DesignPackageException::EXTRA_FILE],
            'newer' => [['schemaVersion' => 4], DesignPackageException::NEWER],
        ];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('refusedPackages')]
    public function testADesignFileIsCheckedLikeASavedDesign(array $changes, string $reason): void
    {
        $data = array_replace((array) json_decode((string) file_get_contents(self::FIXTURES . '/sheet-4/strip.json'), true), $changes);
        $file = $this->savePackage(DesignPackage::create('strip.json', $data, ['template.png' => (string) file_get_contents(self::FIXTURES . '/sheet-4/template.png')]));
        try {
            $this->editor()->readPackage($file);
        } catch (StripDesignException|DesignPackageException $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
            self::assertSame([], glob($this->strips . '/*') ?: []);

            return;
        }
        self::fail('Not refused');
    }

    public function testChangedPicturesInADesignFile(): void
    {
        $data = (array) json_decode((string) file_get_contents(self::FIXTURES . '/test-4/strip.json'), true);
        $read = fn (string $name, string $picture): array => $this->editor()->readPackage($this->savePackage(DesignPackage::create('strip.json', array_replace($data, ['overlayPng' => $name]), [$name => (string) file_get_contents($picture)])));

        // From Canva without a transparent background, and larger
        $upload = $read('template.png', $this->saveTemplate('full.png', 1200, 3600));
        self::assertTrue($upload['isCovered']);
        self::assertSame([3, 'underlay'], [$upload['data']['schemaVersion'], $upload['data']['renderLayer']]);
        self::assertSame([600, 1800], array_slice((array) getimagesize($this->strips . '/.pictures/' . $upload['data']['templateImage']), 0, 2));
        self::assertSame('test-4', $this->editor()->save($upload['data'])['id']);

        // A JPG is saved again as a PNG with the same colors, and with nothing else of the file.
        $image = imagecreatefrompng($this->root . '/full.png');
        self::assertNotFalse($image);
        imagejpeg(imagescale($image, 600, 1800) ?: $image, $this->root . '/full.jpg', 95);
        file_put_contents($this->root . '/full.jpg', '<?php evil' . "\xFF\xD9", FILE_APPEND);
        $upload = $read('template.jpg', $this->root . '/full.jpg');
        self::assertStringEndsWith('.png', $upload['data']['templateImage']);
        self::assertStringNotContainsString('evil', (string) file_get_contents($this->strips . '/.pictures/' . $upload['data']['templateImage']));

        self::assertRefused(StripDesignException::INVALID, static fn () => $read('template.png', self::FIXTURES . '/sheet-4/template.png'), 'A sheet for a strip');
        self::assertRefused(StripDesignException::PICTURE_SHAPE, fn () => $read('template.png', $this->saveTemplate('lying.png', 1800, 600)));
        self::assertRefused(StripDesignException::PICTURE_TOO_SMALL, fn () => $read('template.png', $this->saveTemplate('small.png', 300, 900)));
        file_put_contents($this->root . '/cut.png', substr((string) file_get_contents(self::FIXTURES . '/test-4/overlay.png'), 0, 300));
        self::assertRefused(StripDesignException::PICTURE_DAMAGED, fn () => $read('template.png', $this->root . '/cut.png'));
        self::assertSame([], glob($this->strips . '/.pictures/*.tmp') ?: []);
    }

    public function testAnotherPictureKeepsTheBoxesAndTheOldPictureUntilItIsSaved(): void
    {
        $this->useFixture('test-4');
        $editor = $this->editor();
        $before = $editor->setSeason('test-4', ['from' => '01-01', 'to' => '12-31'], $editor->get('test-4')['token']);
        $picture = $editor->importTemplate($this->saveTemplate('full.png', 600, 1800))['name'];

        ['data' => $data, 'isCovered' => $isCovered] = $editor->proposePicture('test-4', $picture);
        self::assertTrue($isCovered);
        self::assertSame($before, $editor->get('test-4'), 'Nothing is changed before');
        $saved = $editor->save($data, $before['token']);
        self::assertIsArray($before['data']);
        self::assertSame(array_replace($before['data'], ['templateImage' => $picture, 'renderLayer' => 'underlay']), $saved['data']);
        self::assertTrue($saved['used']);
        self::assertFileExists($this->strips . '/test-4/overlay.png');
        self::assertRefused(StripDesignException::STALE, static fn () => $editor->save($data, $before['token']));

        // The holes of the old picture
        $same = $editor->importTemplate(self::FIXTURES . '/test-4/overlay.png')['name'];
        $this->useFixture('test-4');
        self::assertFalse($editor->proposePicture('test-4', $same)['isCovered']);

        $sheet = $editor->importTemplate(self::FIXTURES . '/sheet-4/template.png')['name'];
        self::assertRefused(StripDesignException::PICTURE_FORMAT, static fn () => $editor->proposePicture('test-4', $sheet));
        self::assertRefused(StripDesignException::PICTURE_MISSING, static fn () => $editor->proposePicture('test-4', '../test-4/overlay.png'));
        self::assertRefused(StripDesignException::NOT_FOUND, static fn () => $editor->proposePicture('../a', $sheet));
        self::assertRefused(StripDesignException::NOT_FOUND, static fn () => $editor->export('../a', false));
    }
}
