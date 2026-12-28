<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Exception\DesignPackageException;
use Photobooth\Exception\ScreenDesignException;
use Photobooth\Exception\StripDesignException;
use Photobooth\Service\LoggerService;
use Photobooth\Service\ScreenDesignService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Utility\DesignPackage;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Own booth screens: files that are uploaded, changed, and shown to guests.
 *
 * @phpstan-import-type Entry from ScreenDesignService
 */
final class ScreenDesignServiceTest extends TestCase
{
    private const REPOSITORY = __DIR__ . '/../../..';
    private const DATA = [
        'schemaVersion' => 1,
        'id' => 'fiesta',
        'name' => 'Fiesta',
        'season' => 'summer',
        'colors' => ['background' => '#EFE8D2', 'text' => '#4b3420', 'button' => '#b8472a', 'buttonText' => '#ffffff'],
        'logo' => 'cream',
        'pictures' => ['start' => 'start.jpg'],
        'layers' => [['picture' => 'star.png', 'motion' => 'sway']],
    ];

    /** @var array<string, string> */
    private static array $pictures = [];

    private ?string $previousRoot;
    /** @var array<string, mixed> */
    private array $previousGlobals = [];
    private string $root;
    private ScreenDesignService $service;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        foreach ([LoggerService::class, ScreenDesignService::class] as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
        }
        $GLOBALS[LoggerService::class] = $this->createStub(LoggerService::class);
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-screen-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir($this->root . '/private', 0700);
        $files->dumpFile($this->root . '/' . ScreenDesignService::STYLESHEET, '/* static */');
        $files->mirror(self::REPOSITORY . '/resources/screens/halloween-c', $this->root . '/resources/screens/halloween-c');
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        $this->service = new ScreenDesignService();
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->previousRoot;
        foreach ($this->previousGlobals as $class => $service) {
            if ($service === null) {
                unset($GLOBALS[$class]);
            } else {
                $GLOBALS[$class] = $service;
            }
        }
        (new Filesystem())->remove($this->root);
    }

    /**
     * @param array{int, int, int, int}|null $clear Everything outside of this box is see-through
     */
    private static function draw(string $type, int $width = 1920, int $height = 1080, ?array $clear = null): string
    {
        $key = json_encode(func_get_args(), JSON_THROW_ON_ERROR);
        if (!isset(self::$pictures[$key])) {
            $image = imagecreatetruecolor(max(1, $width), max(1, $height));
            self::assertNotFalse($image);
            imagesavealpha($image, true);
            imagealphablending($image, false);
            imagefilledrectangle($image, 0, 0, $width, $height, $clear === null ? 0x336699 : 0x7F000000);
            if ($clear !== null) {
                imagefilledrectangle($image, $clear[0], $clear[1], $clear[2], $clear[3], 0xEFE8D2);
            }
            ob_start();
            $type === 'png' ? imagepng($image) : imagejpeg($image);
            self::$pictures[$key] = (string) ob_get_clean();
        }

        return self::$pictures[$key];
    }

    private static function star(): string
    {
        return self::draw('png', clear: [300, 0, 500, 400]);
    }

    private function put(string $content): string
    {
        $file = $this->root . '/upload-' . bin2hex(random_bytes(4));
        file_put_contents($file, $content);

        return $file;
    }

    /**
     * @param array<string, mixed> $changes
     * @param array<string, string>|null $pictures
     */
    private function pack(array $changes = [], ?array $pictures = null): string
    {
        return $this->put(DesignPackage::create('screen.json', array_replace(self::DATA, $changes), $pictures ?? ['start.jpg' => self::draw('jpg'), 'star.png' => self::star()]));
    }

    /** @return Entry */
    private function add(): array
    {
        return $this->service->save($this->service->readPackage($this->pack())['data'], null);
    }

    /** @param \Closure(): mixed $job */
    private function assertRefused(string $reason, \Closure $job, ?string $detail = null): void
    {
        try {
            $job();
            self::fail('It was accepted: ' . $reason);
        } catch (ScreenDesignException | DesignPackageException $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
            if ($detail !== null) {
                self::assertSame($detail, $e->detail);
            }
        }
    }

    public function testAnUploadedScreenIsSavedAndShown(): void
    {
        $timeLimit = ini_get('max_execution_time');
        $upload = $this->service->readPackage($this->pack());
        self::assertSame($timeLimit, ini_get('max_execution_time'), 'Without a time limit, none is set.');
        self::assertNull($upload['existing']);
        self::assertSame([], $this->service->list(), 'Nothing is saved without a question.');
        self::assertSame('#efe8d2', $upload['data']['colors']['background']);
        // Pictures of a design file are always saved again as PNG. The star hangs from the top at 400 of 1920 px.
        self::assertMatchesRegularExpression('/^screen-[0-9a-f]{16}\.png$/', $upload['data']['pictures']['start']);
        self::assertMatchesRegularExpression('/^layer-[0-9a-f]{16}-21-0\.png$/', $upload['data']['layers'][0]['picture']);

        $entry = $this->service->save($upload['data'], null);
        self::assertSame(['fiesta', 'Fiesta', 'own:fiesta', 'summer', null], [$entry['id'], $entry['name'], $entry['look'], $entry['season'], $entry['reason']]);
        self::assertCount(1, $this->service->list());

        $style = (string) $this->service->getStyle('own:fiesta:' . $entry['token']);
        self::assertStringContainsString("html[data-season='own:fiesta:" . $entry['token'] . "'] {", $style);
        self::assertStringContainsString('--own-button-text: #ffffff;', $style);
        self::assertStringContainsString('private/screens/fiesta/' . $upload['data']['pictures']['start'], $style);
        self::assertStringContainsString('logo-cream.png', $style);
        self::assertStringContainsString('transform-origin: 21% 0%; animation: season-sway', $style);
        self::assertStringEndsWith('/* static */', $style);
        // An address of an older version shows nothing.
        self::assertNull($this->service->getStyle('own:fiesta:' . str_repeat('0', 32)));
        foreach (['own:fiesta', 'fiesta', "own:x'}:0", 'own:../fiesta:0', ''] as $look) {
            self::assertNull($this->service->getStyle($look));
        }
    }

    /** @return array<string, array{array<string, mixed>, string, 2?: string}> */
    public static function wrongData(): array
    {
        $colors = self::DATA['colors'];

        return [
            'styles in a color' => [['colors' => ['background' => 'red;} body{display:none'] + $colors], ScreenDesignException::INVALID, 'colors.background'],
            'line after a color' => [['colors' => ['text' => "#4b3420\n"] + $colors], ScreenDesignException::INVALID, 'colors.text'],
            'more colors' => [['colors' => $colors + ['link' => '#ffffff']], ScreenDesignException::INVALID, 'colors.link'],
            'missing color' => [['colors' => ['text' => '#000000']], ScreenDesignException::INVALID, 'colors.background'],
            'unknown logo' => [['logo' => '../logo'], ScreenDesignException::INVALID, 'logo'],
            'logo as a list' => [['logo' => ['cream']], ScreenDesignException::INVALID, 'logo'],
            'unknown season' => [['season' => 'easter'], ScreenDesignException::INVALID, 'season'],
            'unknown motion' => [['layers' => [['picture' => 'star.png', 'motion' => 'spin 1s']]], ScreenDesignException::INVALID, 'layers.motion'],
            'picture in a folder' => [['pictures' => ['start' => '../start.jpg']], ScreenDesignException::INVALID, 'pictures.start'],
            'SVG' => [['pictures' => ['start' => 'start.svg']], ScreenDesignException::INVALID, 'pictures.start'],
            'picture for another page' => [['pictures' => ['start' => 'start.jpg', 'camera' => 'start.jpg']], ScreenDesignException::INVALID, 'pictures.camera'],
            'JPG as layer' => [['layers' => [['picture' => 'start.jpg', 'motion' => 'none']]], ScreenDesignException::INVALID, 'layers.picture'],
            'seven layers' => [['layers' => array_fill(0, 7, ['picture' => 'star.png', 'motion' => 'none'])], ScreenDesignException::INVALID, 'layers'],
            'long name' => [['name' => str_repeat('a', 41)], ScreenDesignException::NAME],
            'name that turns the text' => [['name' => "a\u{202E}b"], ScreenDesignException::NAME],
            'ID with a path' => [['id' => '../fiesta'], ScreenDesignException::INVALID, 'id'],
            'unknown field' => [['css' => 'body{}'], ScreenDesignException::INVALID, 'css'],
            'first version is 1' => [['schemaVersion' => '1'], ScreenDesignException::INVALID, 'schemaVersion'],
            'newer app' => [['schemaVersion' => 2], DesignPackageException::NEWER],
            'missing picture' => [['pictures' => ['start' => 'other.png']], DesignPackageException::MISSING_FILE, 'other.png'],
            'picture that is not used' => [['layers' => []], DesignPackageException::EXTRA_FILE, 'star.png'],
        ];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('wrongData')]
    public function testAWrongFileIsRefused(array $changes, string $reason, string $detail = ''): void
    {
        $this->assertRefused($reason, fn () => $this->service->readPackage($this->pack($changes)), $detail === '' ? null : $detail);
        self::assertSame([], $this->service->list());
    }

    public function testWrongPicturesAreRefused(): void
    {
        $use = fn (string $start, ?string $star = null): \Closure => fn () => $this->service->readPackage($this->pack(pictures: ['start.jpg' => $start, 'star.png' => $star ?? self::star()]));
        $this->assertRefused(StripDesignException::PICTURE_SHAPE, $use(self::draw('jpg', 1080, 1920)), 'start.jpg');
        $this->assertRefused(StripDesignException::PICTURE_TOO_SMALL, $use(self::draw('jpg', 1280, 720)), 'start.jpg');
        $this->assertRefused(StripDesignException::PICTURE_DAMAGED, $use(substr(self::draw('jpg'), 0, 5000)), 'start.jpg');
        $this->assertRefused(DesignPackageException::PICTURE_TYPE, $use(self::draw('png')), 'start.jpg');
        // Nothing behind this layer could be seen.
        $this->assertRefused(ScreenDesignException::LAYER_COVERS, $use(self::draw('jpg'), self::draw('png')), 'star.png');
        self::assertSame([], glob($this->root . '/private/screens/.pictures/*.tmp'));
    }

    public function testTextHasToBeReadable(): void
    {
        // Staff can correct the colors in the form, so the file itself is accepted.
        $data = $this->service->readPackage($this->pack(['colors' => ['text' => '#c8b89a'] + self::DATA['colors']]))['data'];
        $this->assertRefused(ScreenDesignException::CONTRAST_TEXT, fn () => $this->service->save($data, null), '1.5');
        $data['colors'] = array_replace($data['colors'], ['text' => '#000000', 'button' => '#777777']);
        // 4.48, so it must not be shown as 4.5
        $this->assertRefused(ScreenDesignException::CONTRAST_BUTTON, fn () => $this->service->save($data, null), '4.4');
        $data['colors']['button'] = '#767676';
        self::assertNull($this->service->save($data, null)['reason']);
        self::assertEqualsWithDelta(21, ScreenDesignService::getContrast('#ffffff', '#000000'), 0.001);
    }

    public function testASinglePictureStaysAsItIsAndALargeOneIsScaled(): void
    {
        ['name' => $name] = $this->service->importPicture($this->put(self::draw('jpg')), false);
        self::assertStringEndsWith('.jpg', $name);
        self::assertSame(self::draw('jpg'), file_get_contents($this->root . '/private/screens/.pictures/' . $name));
        ['name' => $name] = $this->service->importPicture($this->put(self::draw('jpg', 3840, 2160)), false);
        self::assertSame([1920, 1080], array_slice((array) getimagesize($this->root . '/private/screens/.pictures/' . $name), 0, 2));
        // Standing on the lower edge
        self::assertStringEndsWith('-50-100.png', $this->service->importPicture($this->put(self::draw('png', clear: [900, 600, 1020, 1079])), true)['name']);
        $this->assertRefused(ScreenDesignException::LAYER_COVERS, fn () => $this->service->importPicture($this->put(self::draw('jpg')), true));
    }

    public function testLargePicturesFitIntoTheMemoryOfTheWindowsBooth(): void
    {
        $file = $this->root . '/large.png';
        // 33 megapixels. As a palette, the test itself needs little memory.
        $image = imagecreate(7680, 4320);
        self::assertNotFalse($image);
        imagecolortransparent($image, (int) imagecolorallocate($image, 0, 0, 0));
        imagefilledrectangle($image, 3000, 0, 4680, 2000, (int) imagecolorallocate($image, 239, 232, 210));
        imagepng($image, $file);
        unset($image);
        $code = sprintf(
            'require %s; ini_set("memory_limit", "128M"); Photobooth\Utility\PathUtility::$rootPathCache = %s; echo (new Photobooth\Service\ScreenDesignService())->importPicture(%s, true)["name"];',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export($this->root . DIRECTORY_SEPARATOR, true),
            var_export($file, true)
        );
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        self::assertMatchesRegularExpression('/^layer-[0-9a-f]{16}-50-0\.png$/', $output);
    }

    public function testReplacingNeedsTheTokenAndKeepsTheOldVersion(): void
    {
        $entry = $this->add();
        $upload = $this->service->readPackage($this->pack(['name' => 'Fiesta', 'logo' => 'none']));
        self::assertSame(['id' => 'fiesta', 'name' => 'Fiesta', 'token' => $entry['token'], 'isApp' => false], $upload['existing']);
        self::assertSame('Fiesta 2', $upload['newName']);
        $this->assertRefused(ScreenDesignException::EXISTS, fn () => $this->service->save($upload['data'], null));
        $this->assertRefused(ScreenDesignException::STALE, fn () => $this->service->save($upload['data'], str_repeat('0', 32)));

        $new = $this->service->save($upload['data'], $entry['token']);
        self::assertSame(['fiesta', 'none'], [$new['id'], $new['data']['logo'] ?? null]);
        self::assertNotSame($entry['token'], $new['token']);
        self::assertCount(1, $this->service->list());
        $old = glob($this->root . '/private/screens/.deleted/*-fiesta/screen.json') ?: [];
        self::assertCount(1, $old);
        self::assertStringContainsString('"cream"', (string) file_get_contents($old[0]));

        // Beside it, with an ID from its new name
        unset($upload['data']['id']);
        self::assertSame('fiesta-2', $this->service->save(['name' => 'Fiesta 2'] + $upload['data'], null)['id']);
    }

    public function testReplacedPicturesStayForADayHoweverOldTheyAre(): void
    {
        $entry = $this->add();
        $folder = $this->root . '/private/screens/fiesta/';
        $data = $entry['data'];
        self::assertNotNull($data);
        $old = [$data['pictures']['start'] ?? '', $data['layers'][0]['picture'] ?? ''];
        foreach ([...$old, 'mine.png'] as $name) {
            touch($folder . $name, time() - 5 * 86400);
        }
        $entry = $this->service->save(array_replace($data, ['pictures' => [], 'layers' => []]), $entry['token']);
        foreach ($old as $name) {
            self::assertFileExists($folder . $name, 'Open pages may still show it');
        }

        // Saved again a day later
        touch($folder . $old[0], time() - 2 * 86400);
        self::assertNotNull($entry['data']);
        $this->service->save(['name' => 'Other'] + $entry['data'], $entry['token']);
        self::assertFileDoesNotExist($folder . $old[0]);
        self::assertFileExists($folder . $old[1]);
        self::assertFileExists($folder . 'mine.png');
    }

    public function testALookOfTheAppIsDownloadedCopiedAndNeverReplaced(): void
    {
        $file = $this->service->export('halloween-c', true);
        self::assertSame('screen-halloween-c.zip', $file['name']);
        $upload = $this->service->readPackage($this->put($file['content']));
        self::assertTrue($upload['existing']['isApp'] ?? null);
        self::assertSame('Star Web 2', $upload['newName']);
        $this->assertRefused(ScreenDesignException::EXISTS, fn () => $this->service->save($upload['data'], null));
        $this->assertRefused(ScreenDesignException::NOT_FOUND, fn () => $this->service->save($upload['data'], 'none'));
        $this->assertRefused(ScreenDesignException::NOT_FOUND, fn () => $this->service->delete('halloween-c', 'none'));

        $copy = $this->service->duplicate('halloween-c', true);
        self::assertSame(['star-web-2', 'Star Web 2', 'halloween', null], [$copy['id'], $copy['name'], $copy['season'], $copy['reason']]);
        self::assertSame('Star Web 3', $this->service->duplicate('star-web-2', false)['name']);
        foreach (['../halloween-c', 'summer-d', ''] as $id) {
            $this->assertRefused(ScreenDesignException::NOT_FOUND, fn () => $this->service->export($id, true));
        }
    }

    public function testADownloadHasOnlyTheScreen(): void
    {
        $this->add();
        $package = DesignPackage::open($this->put($this->service->export('fiesta', false)['content']), 'screen.json', 1);
        self::assertSame(['start.png', 'layer-1.png'], $package->getPictures());
        self::assertSame(array_replace(self::DATA, [
            'colors' => ['background' => '#efe8d2'] + self::DATA['colors'],
            'pictures' => ['start' => 'start.png'],
            'layers' => [['picture' => 'layer-1.png', 'motion' => 'sway']],
        ]), $package->data);
    }

    public function testBrokenFilesGiveTheNormalScreens(): void
    {
        $entry = $this->add();
        $folder = $this->root . '/private/screens/fiesta/';
        $look = 'own:fiesta:' . $entry['token'];
        self::assertNotNull($this->service->find('fiesta'));
        $picture = $folder . ($entry['data']['pictures']['start'] ?? '');
        rename($picture, $picture . '.old');
        self::assertNull($this->service->find('fiesta'));
        self::assertNull($this->service->getStyle($look));
        self::assertStringContainsString('missing', (string) $this->service->list()[0]['reason']);
        file_put_contents($picture, 'no picture');
        self::assertNull($this->service->find('fiesta'));
        rename($picture . '.old', $picture);
        self::assertNotNull($this->service->find('fiesta'));

        $json = (string) file_get_contents($folder . 'screen.json');
        foreach (['', '{', '[]', '"x"', str_replace('"fiesta"', '"other"', $json), str_replace('#4b3420', '#efe8d2', $json), str_replace('sway', "x;}'", $json)] as $content) {
            file_put_contents($folder . 'screen.json', $content);
            self::assertNull($this->service->find('fiesta'), $content);
        }
        // It can still be deleted.
        $this->service->delete('fiesta', $this->service->list()[0]['token']);
        self::assertSame([], $this->service->list());
        self::assertNull($this->service->find('fiesta'));
        self::assertCount(1, glob($this->root . '/private/screens/.deleted/*-fiesta') ?: []);
    }

    public function testEveryLookOfTheAppHasItsFile(): void
    {
        PathUtility::$rootPathCache = realpath(self::REPOSITORY) . DIRECTORY_SEPARATOR;
        $service = new ScreenDesignService();
        foreach (SeasonLookService::LOOKS as $season => $looks) {
            foreach ($looks as $look) {
                $package = DesignPackage::open($this->put($service->export($look, true)['content']), 'screen.json', 1);
                self::assertSame([$look, $season], [$package->data['id'], $package->data['season']]);
            }
        }
    }
}
