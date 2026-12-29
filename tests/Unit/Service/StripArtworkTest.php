<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Exception\StripDesignException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\StripDesignEditorService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\DesignPackage;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\QrCodeUtility;
use Photobooth\Utility\StripArtwork;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Designs of the Template Editor: their items are kept beside the template that the booth uses.
 */
final class StripArtworkTest extends TestCase
{
    private const COMMON = ['x' => 10, 'y' => 20.5, 'w' => 100, 'h' => 50, 'rotation' => 0, 'opacity' => 100, 'locked' => false, 'hidden' => false];
    private const TEXT = ['id' => 'item-2', 'type' => 'text'] + self::COMMON + [
        'stroke' => '#000000', 'strokeWidth' => 0, 'text' => "Maria & José\n12 June", 'font' => 'great-vibes', 'size' => 60, 'color' => '#4c371c',
        'align' => 'center', 'bold' => false, 'italic' => false, 'spacing' => 0, 'leading' => 120,
    ];

    private ?string $previousRoot;
    private mixed $previousDocumentRoot;
    /** @var array<string, mixed> */
    private array $previousServices = [];
    private string $root;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'photobooth-artwork-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0700, true);
        mkdir($this->root . '/private', 0700, true);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach ([ConfigurationService::class, StripDesignService::class] as $service) {
            $this->previousServices[$service] = $GLOBALS[$service] ?? null;
            unset($GLOBALS[$service]);
        }
        $this->previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
    }

    protected function tearDown(): void
    {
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

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function createPicture(int $width, int $height, int $color): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, $color);
        $file = $this->root . '/upload-' . bin2hex(random_bytes(3)) . '.png';
        imagepng($image, $file);

        return $file;
    }

    /**
     * @return array<string, mixed>
     */
    private function createDesign(StripDesignEditorService $editor, int $color = 0x3060A0): array
    {
        $image = imagecreatetruecolor(600, 1800);
        imagealphablending($image, false);
        imagefill($image, 0, 0, $color);
        imagefilledrectangle($image, 60, 60, 539, 419, 127 << 24);
        imagesavealpha($image, true);
        imagepng($image, $this->root . '/template.png');
        $picture = $editor->importArtworkPicture($this->createPicture(300, 200, 0xFF0000 | $color));

        return [
            'schemaVersion' => 4, 'name' => 'Wedding', 'enabled' => false, 'shotCount' => 1, 'sheetMode' => 'single-strip', 'renderLayer' => 'overlay',
            'canvas' => ['width' => 600, 'height' => 1800], 'templateImage' => $editor->importTemplate($this->root . '/template.png')['name'],
            'slots' => [['index' => 1, 'x' => 60, 'y' => 60, 'w' => 480, 'h' => 360, 'fit' => 'cover']],
            'artwork' => ['background' => '#efe8d3', 'items' => [
                ['id' => 'item-1', 'type' => 'picture'] + self::COMMON + ['picture' => $picture['name'], 'radius' => 0, 'flip' => 'none'],
                self::TEXT,
            ]],
        ];
    }

    public function testADesignKeepsItsItems(): void
    {
        $editor = $this->editor();
        $data = $this->createDesign($editor);
        $picture = $data['artwork']['items'][0]['picture'];
        $saved = $editor->save($data);
        self::assertSame(4, $saved['data']['schemaVersion'] ?? null);
        self::assertEquals($data['artwork'], $saved['data']['artwork'] ?? null);
        self::assertSame([$picture], array_keys($saved['artworkUrls']));
        self::assertFileExists($this->root . '/private/strips/wedding/' . $picture);

        // The version of the picture does not depend on the items, because the booth does not use them.
        $service = new StripDesignService(new NullLogger());
        $before = $service->inspectOne('wedding')['design'] ?? null;
        $next = $data;
        $next['artwork']['items'][1]['text'] = 'New';
        $next['id'] = 'wedding';
        $again = $editor->save($next, $saved['token']);
        self::assertSame($before['version'] ?? null, ($service->inspectOne('wedding')['design'] ?? [])['version'] ?? '');

        $copy = $editor->duplicate('wedding');
        self::assertSame('New', $copy['data']['artwork']['items'][1]['text'] ?? null);
        self::assertFileExists($this->root . '/private/strips/' . $copy['id'] . '/' . $picture);

        // Another program made the new template, so the items do not belong to it anymore.
        imagepng(imagecreatetruecolor(600, 1800), $this->root . '/other.png');
        $proposal = $editor->proposePicture('wedding', $editor->importTemplate($this->root . '/other.png')['name']);
        self::assertArrayNotHasKey('artwork', $proposal['data']);

        // Without items, a design is one for older booths again.
        unset($next['artwork']);
        $plain = $editor->save(['schemaVersion' => 3] + $next, $again['token']);
        self::assertSame([], $plain['artworkUrls']);
        self::assertSame(2, json_decode((string) file_get_contents($this->root . '/private/strips/wedding/strip.json'), true)['schemaVersion']);
    }

    public function testADesignFileHasTheItems(): void
    {
        $editor = $this->editor();
        $data = $this->createDesign($editor);
        $editor->save($data);
        $file = $editor->export('wedding', false);
        file_put_contents($this->root . '/wedding.zip', $file['content']);
        self::assertCount(2, DesignPackage::open($this->root . '/wedding.zip', 'strip.json', 4)->getPictures());

        // As on another booth
        (new Filesystem())->remove($this->root . '/private/strips');
        $upload = $this->editor()->readPackage($this->root . '/wedding.zip');
        $saved = $this->editor()->save($upload['data']);
        self::assertSame("Maria & José\n12 June", $saved['data']['artwork']['items'][1]['text'] ?? null);
        self::assertCount(1, $saved['artworkUrls']);

        file_put_contents($this->root . '/old.zip', $this->editor()->export('wedding', false, true)['content']);
        $old = DesignPackage::open($this->root . '/old.zip', 'strip.json', 2);
        self::assertArrayNotHasKey('artwork', $old->data);
        self::assertCount(1, $old->getPictures());
    }

    public function testAMissingPictureIsRefused(): void
    {
        $editor = $this->editor();
        $data = $this->createDesign($editor);
        $data['artwork']['items'][0]['picture'] = 'art-0123456789abcdef.png';
        $this->expectException(StripDesignException::class);
        $this->expectExceptionMessage('not there anymore');
        $editor->save($data);
    }

    public function testLargePicturesAreMadeSmaller(): void
    {
        $picture = $this->editor()->importArtworkPicture($this->createPicture(4000, 1000, 0x112233));
        self::assertSame([2400, 600], [$picture['width'], $picture['height']]);
        $small = $this->editor()->importArtworkPicture($this->createPicture(30, 20, 0x112233));
        self::assertSame([30, 20], [$small['width'], $small['height']]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideWrongItems(): iterable
    {
        yield 'unknown type' => [['type' => 'script']];
        yield 'unknown field' => [['onclick' => 'x']];
        yield 'color' => [['color' => 'red']];
        yield 'size' => [['size' => 9000]];
        yield 'number as text' => [['x' => '10']];
        yield 'text too long' => [['text' => str_repeat('a', 201)]];
        yield 'control character' => [['text' => "a\x00"]];
        yield 'font with a folder' => [['font' => '../../x.ttf']];
        yield 'font of another kind' => [['font' => 'x.php']];
        yield 'ID' => [['id' => 'A B']];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('provideWrongItems')]
    public function testWrongItemsAreRefused(array $changes): void
    {
        StripArtwork::check(['background' => '#ffffff', 'items' => [self::TEXT, ['id' => 'b', 'font' => 'My Font.ttf'] + self::TEXT]]);
        $this->expectException(StripDesignException::class);
        StripArtwork::check(['background' => '#ffffff', 'items' => [array_replace(self::TEXT, $changes)]]);
    }

    public function testFontsAreThere(): void
    {
        foreach (StripArtwork::FONTS as $font) {
            foreach ($font['files'] as $file) {
                self::assertFileExists(dirname(__DIR__, 3) . '/resources/fonts/' . $file);
            }
        }
    }

    public function testCodeHasTheMarksInItsCorners(): void
    {
        $rows = QrCodeUtility::getRows('https://example.com');
        self::assertCount(strlen($rows[0]), $rows);
        self::assertStringStartsWith('11111110', $rows[0]);
        self::assertStringEndsWith('01111111', $rows[0]);
        self::assertStringStartsWith('11111110', $rows[count($rows) - 1]);
    }
}
