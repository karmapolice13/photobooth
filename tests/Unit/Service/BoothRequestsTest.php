<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Utility\JpegUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests to the booth, also several at once.
 */
final class BoothRequestsTest extends TestCase
{
    private string $root;
    private string $baseUrl;
    private string $cookie = '';
    private string $csrf = '';
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The built-in server answers one request at a time on Windows.');
        }
        $repository = dirname(__DIR__, 3);
        $this->root = sys_get_temp_dir() . '/pb-requests-' . bin2hex(random_bytes(5));
        foreach (['config', 'data/images', 'data/tmp', 'resources/lang'] as $directory) {
            mkdir($this->root . '/' . $directory, 0775, true);
        }
        copy($repository . '/package.json', $this->root . '/package.json');
        copy($repository . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
        $this->configure();

        $router = $this->root . '/router.php';
        file_put_contents($router, sprintf(
            <<<'PHP'
                <?php
                require_once %1$s . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = %2$s . '/';
                chdir(%1$s . '/api');
                require %1$s . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
                PHP,
            var_export($repository, true),
            var_export($this->root, true)
        ));

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->baseUrl = 'http://' . $address . '/api/';
        $server = proc_open(
            // Tests change the settings, and OPcache would keep the old ones for two seconds.
            [PHP_BINARY, '-d', 'opcache.enable=0', '-S', $address, $router],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            $repository,
            ['PHP_CLI_SERVER_WORKERS' => '6'] + getenv()
        );
        self::assertIsResource($server);
        $this->server = $server;

        for ($i = 0; $i < 100 && $this->csrf === ''; $i++) {
            usleep(50000);
            $handle = curl_init($this->baseUrl . 'csrf.php');
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
            $response = (string) curl_exec($handle);
            if (preg_match('/PHPSESSID=[^;]+/', $response, $cookie) === 1 && preg_match('/"token":"(\w+)"/', $response, $token) === 1) {
                $this->cookie = $cookie[0];
                $this->csrf = $token[1];
            }
        }
        self::assertNotSame('', $this->csrf, 'The server did not start.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            // The workers are children of the server and outlive it.
            $pid = proc_get_status($this->server)['pid'];
            exec('pkill -P ' . $pid . ' 2>/dev/null');
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (isset($this->root)) {
            (new Filesystem())->remove($this->root);
        }
    }

    private function configure(array $config = []): void
    {
        $config = array_replace_recursive([
            'preview' => ['mode' => 'none', 'camTakesPic' => false],
            'dev' => ['loglevel' => 0],
            'picture' => ['keep_original' => false, 'take_frame' => false],
            'jpeg_quality' => ['image' => 100],
            'ftp' => ['enabled' => false],
        ], $config);
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php $config = ' . var_export($config, true) . ';');
    }

    /**
     * @param array<int, array{string, array<string, mixed>}> $requests
     * @return array<int, array{status: int, time: float, data: array<string, mixed>}>
     */
    private function send(array $requests, int $pause = 200000): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($requests as $key => [$endpoint, $data]) {
            $files = array_filter($data, static fn (mixed $value): bool => $value instanceof \CURLFile);
            $data['csrf'] = $this->csrf;
            $handles[$key] = curl_init($this->baseUrl . $endpoint);
            curl_setopt_array($handles[$key], [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie],
                CURLOPT_POSTFIELDS => $files === [] ? http_build_query($data) : $data,
                CURLOPT_TIMEOUT => 30,
            ]);
            curl_multi_add_handle($multi, $handles[$key]);
            curl_multi_exec($multi, $running);
            // Keep the order in which the requests arrive.
            usleep($pause);
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        } while ($running > 0);

        return array_map(static fn (\CurlHandle $handle): array => [
            'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'time' => (float) curl_getinfo($handle, CURLINFO_STARTTRANSFER_TIME),
            'data' => (array) json_decode((string) curl_multi_getcontent($handle), true),
        ], $handles);
    }

    private function savePhoto(string $name, int $color = 0x3366CC, bool $large = false): string
    {
        $file = $this->root . '/data/tmp/' . $name;
        $image = $large ? imagecreatetruecolor(3000, 2000) : imagecreatetruecolor(600, 400);
        imagefill($image, 0, 0, $color);
        imagejpeg($image, $file, 100);

        return $file;
    }

    public function testOtherRequestsDoNotWaitForTheCamera(): void
    {
        $this->savePhoto('source.jpg');
        $this->configure(['commands' => ['take_picture' => 'sleep 2 && cp ' . $this->root . '/data/tmp/source.jpg %s']]);

        [$capture, $check] = $this->send([
            ['capture.php', ['style' => 'photo', 'captureId' => '0123456789abcdef']],
            ['csrf.php', []],
        ]);

        self::assertSame('image', $capture['data']['success'] ?? null, json_encode($capture['data']) ?: '');
        self::assertGreaterThanOrEqual(2.0, $capture['time']);
        self::assertLessThan(1.5, $check['time']);
        self::assertSame($this->csrf, $check['data']['token'], 'The session is still the same');
    }

    public function testTheCameraTakesOnePhotoAtATime(): void
    {
        $this->savePhoto('source.jpg');
        // Fails when another command runs at the same time.
        $this->configure(['commands' => ['take_picture' => 'mkdir ' . $this->root . '/busy && sleep 1 && cp ' . $this->root . '/data/tmp/source.jpg %s; rmdir ' . $this->root . '/busy']]);

        [$first, $retry, $second] = $this->send([
            ['capture.php', ['style' => 'photo', 'captureId' => '0123456789abcdef']],
            ['capture.php', ['style' => 'photo', 'captureId' => '0123456789abcdef']],
            ['capture.php', ['style' => 'photo', 'captureId' => 'fedcba9876543210']],
        ]);

        self::assertArrayHasKey('file', $first['data'], json_encode($first['data']) ?: '');
        self::assertSame($first['data'], $retry['data']);
        self::assertArrayHasKey('file', $second['data'], json_encode($second['data']) ?: '');
        self::assertNotSame($first['data']['file'], $second['data']['file']);
        self::assertFileExists($this->root . '/data/tmp/' . $first['data']['file']);
        self::assertFileExists($this->root . '/data/tmp/' . $second['data']['file']);
    }

    public function testRepeatedProcessingReturnsOnePhoto(): void
    {
        $this->savePhoto('photo.jpg', 0x3366CC, true);
        $request = ['applyEffects.php', ['file' => 'photo.jpg', 'style' => 'photo', 'filter' => 'plain']];

        $results = $this->send([$request, $request]);
        $saved = file_get_contents($this->root . '/data/images/photo.jpg');
        $results[] = $this->send([$request])[0];

        foreach ($results as $result) {
            self::assertSame(['file' => 'photo.jpg', 'images' => ['photo.jpg']], $result['data']);
        }
        self::assertSame($saved, file_get_contents($this->root . '/data/images/photo.jpg'));
        self::assertSame('["photo.jpg"]', file_get_contents($this->root . '/data/db.txt'));

        // Another look needs the original, which is gone. The old look must not be sold as the new one.
        $request[1]['filter'] = 'grayscale';
        self::assertArrayHasKey('error', $this->send([$request])[0]['data']);

        // A deleted photo does not come back.
        unlink($this->root . '/data/images/photo.jpg');
        $request[1]['filter'] = 'plain';
        self::assertArrayHasKey('error', $this->send([$request])[0]['data']);
    }

    public function testKeptPhotoCanBeProcessedAgain(): void
    {
        $this->configure(['picture' => ['keep_original' => true]]);
        $this->savePhoto('photo.jpg', 0xCC0000);
        $send = fn (string $filter): array => $this->send([['applyEffects.php', ['file' => 'photo.jpg', 'style' => 'photo', 'filter' => $filter]]])[0]['data'];
        $image = $this->root . '/data/images/photo.jpg';

        self::assertSame('photo.jpg', $send('plain')['file']);
        $plain = file_get_contents($image);
        self::assertSame('photo.jpg', $send('grayscale')['file']);
        self::assertNotSame($plain, file_get_contents($image));
        self::assertSame('photo.jpg', $send('plain')['file']);
        self::assertSame($plain, file_get_contents($image));
    }

    public function testUnchangedPhotoIsCopiedAndCameraDataIsStillRemoved(): void
    {
        $this->configure(['picture' => ['keep_original' => true]]);
        $plain = $this->savePhoto('plain.jpg');
        $camera = $this->savePhoto('camera.jpg');
        $content = (string) file_get_contents($camera);
        file_put_contents($camera, substr($content, 0, 2) . "\xFF\xE1\x00\x0CExif\0\0GPS!" . substr($content, 2));

        $this->send([['applyEffects.php', ['file' => 'plain.jpg', 'style' => 'photo', 'filter' => 'plain']]]);
        $this->send([['applyEffects.php', ['file' => 'camera.jpg', 'style' => 'photo', 'filter' => 'plain']]]);

        self::assertFileEquals($plain, $this->root . '/data/images/plain.jpg');
        self::assertFileExists($this->root . '/data/thumbs/plain.jpg');
        self::assertStringNotContainsString('GPS!', (string) file_get_contents($this->root . '/data/images/camera.jpg'));
        self::assertTrue(JpegUtility::isPlain($this->root . '/data/images/camera.jpg'));
        $sizes = json_decode((string) file_get_contents($this->root . '/data/image_metadata_cache.json'), true);
        self::assertSame(['width' => 600, 'height' => 400], $sizes[$this->root . '/data/images/plain.jpg']);

        // A chosen quality still applies.
        $this->configure(['picture' => ['keep_original' => true], 'jpeg_quality' => ['image' => 50]]);
        $this->send([['applyEffects.php', ['file' => 'plain.jpg', 'style' => 'photo', 'filter' => 'plain']]]);
        self::assertFileNotEquals($plain, $this->root . '/data/images/plain.jpg');
    }

    public function testStripCanBeMadeAgainAfterAFailedSave(): void
    {
        $this->configure(['collage' => ['layout' => '1x4-02', 'keep_single_images' => true]]);
        (new Filesystem())->copy(dirname(__DIR__, 3) . '/template/collage/community/1x4-02.json', $this->root . '/private/collage/1x4-02.json');
        foreach ([0xFF0000, 0x00FF00, 0x0000FF, 0xFFFF00] as $number => $color) {
            $this->savePhoto('strip-' . $number . '.jpg', $color);
        }
        $request = ['applyEffects.php', ['file' => 'strip.jpg', 'style' => 'collage', 'filter' => 'plain', 'collageLayout' => '1x4-02']];

        // The third photo cannot be saved, after the strip and two photos were.
        mkdir($this->root . '/data/images/strip-2.jpg');
        self::assertArrayHasKey('error', $this->send([$request])[0]['data']);
        self::assertFileExists($this->root . '/data/images/strip-1.jpg');
        rmdir($this->root . '/data/images/strip-2.jpg');

        $results = $this->send([$request, $request]);
        $expected = ['file' => 'strip.jpg', 'images' => ['strip.jpg', 'strip-0.jpg', 'strip-1.jpg', 'strip-2.jpg', 'strip-3.jpg']];
        foreach ($results as $result) {
            self::assertSame($expected, $result['data']);
        }
        foreach ($expected['images'] as $image) {
            self::assertFileExists($this->root . '/data/images/' . $image);
            self::assertFileDoesNotExist($this->root . '/data/tmp/' . $image);
        }
        self::assertSame($expected['images'], json_decode((string) file_get_contents($this->root . '/data/db.txt'), true));
    }

    /**
     * @return array<string, mixed>
     */
    private function takeStripPhoto(int $number, string $file = '', ?string $design = null, int $limit = 4): array
    {
        $data = ['style' => 'collage', 'file' => $file, 'collageNumber' => $number, 'collageLimit' => $limit];

        return $this->send([['capture.php', $data + ($design === null ? [] : ['stripDesign' => $design])]], 0)[0]['data'];
    }

    private function useStripDesigns(string ...$ids): void
    {
        $this->savePhoto('source.jpg');
        $layout = '/private/collage/1x4-02.json';
        (new Filesystem())->copy(dirname(__DIR__, 3) . '/template/collage/community/1x4-02.json', $this->root . $layout);
        foreach ($ids as $id) {
            (new Filesystem())->mirror(dirname(__DIR__, 2) . '/fixtures/strips/' . $id, $this->root . '/private/strips/' . $id);
        }
        $this->configure([
            'collage' => ['layout' => '1x4-02', 'keep_single_images' => true, 'take_frame' => 'always', 'frame' => 'none.png'],
            'commands' => ['take_picture' => 'cp ' . $this->root . '/data/tmp/source.jpg %s'],
        ]);
    }

    public function testTheServerCountsThePhotosOfADesign(): void
    {
        $this->useStripDesigns('test-3', 'test-4');

        // The page says 4, but the design has 3.
        $first = $this->takeStripPhoto(0, '', 'test-3');
        self::assertSame([3, 'test-3'], [$first['limit'] ?? null, $first['stripDesign'] ?? null], json_encode($first) ?: '');
        $file = $first['file'];
        self::assertSame(3, $this->takeStripPhoto(1, $file, 'test-3')['limit']);
        // The design is changed and another one is asked for, but this strip has begun.
        (new Filesystem())->remove($this->root . '/private/strips/test-3');
        self::assertSame(3, $this->takeStripPhoto(2, $file, 'test-4')['limit']);
        self::assertArrayHasKey('error', $this->takeStripPhoto(3, $file, 'test-4'));
        self::assertSame(3, $this->takeStripPhoto(0, $file, 'test-3')['limit'], 'Retake');

        $request = ['applyEffects.php', ['file' => $file, 'style' => 'collage', 'filter' => 'plain', 'collageLayout' => '1x4-02', 'stripDesign' => 'test-4']];
        $results = $this->send([$request, $request]);
        $base = substr($file, 0, -4);
        foreach ($results as $result) {
            self::assertSame(['file' => $file, 'images' => [$file, $base . '-0.jpg', $base . '-1.jpg', $base . '-2.jpg']], $result['data']);
        }
        $strip = imagecreatefromjpeg($this->root . '/data/images/' . $file);
        self::assertNotFalse($strip);
        self::assertSame([600, 1800, [300, 300]], [imagesx($strip), imagesy($strip), imageresolution($strip)]);
        self::assertEqualsWithDelta(0x73, imagecolorat($strip, 10, 1000) & 0xFF, 3, 'The artwork of test-3');
        self::assertEqualsWithDelta(0xCC, imagecolorat($strip, 300, 1290) & 0xFF, 3, 'The photo');
        self::assertSame([600, 400], array_slice((array) getimagesize($this->root . '/data/images/' . $base . '-0.jpg'), 0, 2));
    }

    public function testASheetWithTwoStripsGoesThroughTheWholeBooth(): void
    {
        $this->useStripDesigns('sheet-4');
        $first = $this->takeStripPhoto(0, '', 'sheet-4', 8);
        self::assertSame(4, $first['limit'] ?? null, json_encode($first) ?: '');
        $file = $first['file'];
        $base = substr($file, 0, -4);
        foreach ([1, 2, 3] as $number) {
            self::assertArrayNotHasKey('error', $this->takeStripPhoto($number, $file, 'sheet-4'));
        }
        self::assertArrayHasKey('error', $this->takeStripPhoto(4, $file, 'sheet-4'), 'There are 8 places, but 4 photos');
        foreach ([0xFF0000, 0x00FF00, 0x0000FF, 0xFFFF00] as $number => $color) {
            $this->savePhoto($base . '-' . $number . '.jpg', $color);
        }

        $this->configure(['picture' => ['keep_original' => true], 'print' => ['method' => 'browser']]);
        $request = ['applyEffects.php', ['file' => $file, 'style' => 'collage', 'filter' => 'grayscale', 'stripDesign' => 'sheet-4']];
        self::assertSame($file, $this->send([$request])[0]['data']['file'] ?? null);
        self::assertSame([], glob($this->root . '/data/tmp/*-edit.jpg'));
        $request[1]['filter'] = 'plain';
        $result = $this->send([$request])[0]['data'];
        self::assertSame([$file], $result['images'] ?? null, json_encode($result) ?: '');
        self::assertSame([1200, 1800], array_slice((array) getimagesize($this->root . '/data/images/' . $file), 0, 2));
        $thumb = getimagesize($this->root . '/data/thumbs/' . $file);
        self::assertNotFalse($thumb);
        self::assertEqualsWithDelta(1.5, $thumb[1] / $thumb[0], 0.01);

        $print = $this->printOnce(['filename' => $file]);
        self::assertSame('ok', $print['status'] ?? null, json_encode($print) ?: '');
        $sheet = imagecreatefromjpeg($this->root . '/data/print/' . basename($print['sheet']['url']));
        self::assertNotFalse($sheet);
        self::assertSame([1200, 1800], [imagesx($sheet), imagesy($sheet)]);
        self::assertSame([300, 300], imageresolution($sheet));
        $picture = imagecreatefromjpeg($this->root . '/data/images/' . $file);
        self::assertNotFalse($picture);
        // Not doubled, not turned, and without a border
        foreach ([[5, 5, 0xB02020], [595, 1790, 0xB02020], [605, 5, 0x2040A0], [1195, 1795, 0x2040A0], [300, 200, 0xFF0000], [900, 200, 0xFF0000], [300, 1400, 0xFFFF00]] as [$x, $y, $color]) {
            foreach ([$picture, $sheet] as $image) {
                $actual = imagecolorat($image, $x, $y);
                foreach ([16, 8, 0] as $shift) {
                    self::assertEqualsWithDelta($color >> $shift & 0xFF, $actual >> $shift & 0xFF, 4, $x . ' x ' . $y);
                }
            }
        }

        // The correction of the design is added to that of the printer, and only the print changes.
        $before = md5_file($this->root . '/data/images/' . $file);
        $design = $this->root . '/private/strips/sheet-4/strip.json';
        file_put_contents($design, json_encode(
            ['schemaVersion' => 3, 'printCalibration' => ['offsetX' => -8, 'offsetY' => 10, 'bleedScale' => 100]] + json_decode((string) file_get_contents($design), true),
            JSON_THROW_ON_ERROR
        ));
        $this->configure(['print' => ['method' => 'browser', 'offset_x' => 28, 'offset_y' => 5]]);
        $print = $this->printOnce(['filename' => $file]);
        $moved = imagecreatefromjpeg($this->root . '/data/print/' . basename($print['sheet']['url'] ?? ''));
        self::assertNotFalse($moved);
        self::assertSame([1200, 1800, [300, 300]], [imagesx($moved), imagesy($moved), imageresolution($moved)]);
        foreach ([[615, 900], [625, 900], [320, 215], [920, 215]] as [$x, $y]) {
            self::assertEqualsWithDelta(imagecolorat($sheet, $x - 20, $y - 15) >> 16 & 0xFF, imagecolorat($moved, $x, $y) >> 16 & 0xFF, 4, $x . ' x ' . $y);
        }
        self::assertSame($before, md5_file($this->root . '/data/images/' . $file));

        // Saved on its own printer entry, because the driver of this entry cuts.
        $log = $this->root . '/printed.txt';
        $this->configure([
            'print' => ['method' => 'command', 'max_multi' => 1, 'printer' => 'photos', 'printer_strips' => 'strips'],
            'commands' => ['print' => 'echo {printer} >> ' . $log . '; : %s'],
        ]);
        $this->saveStrip();
        copy($this->root . '/data/images/' . $file, $this->root . '/data/images/other.jpg');
        copy($this->root . '/data/images/' . $file, $this->root . '/data/images/' . $base . '_ai_moon.jpg');
        foreach ([$file, 'strip.jpg', 'other.jpg', $base . '_ai_moon.jpg'] as $name) {
            self::assertSame('ok', $this->printOnce(['filename' => $name])['status'] ?? null, $name);
        }
        self::assertSame(['strips', 'strips', 'photos', 'strips'], array_map(static fn (string $line): string => trim($line, "'\" "), file($log, FILE_IGNORE_NEW_LINES) ?: []));
    }

    public function testWithoutAnIdOneDesignIsUsedAndSeveralAreNot(): void
    {
        $this->useStripDesigns('test-3');
        self::assertSame(3, $this->takeStripPhoto(0)['limit']);
        self::assertSame(3, $this->takeStripPhoto(0, '', 'gone')['limit']);

        $this->useStripDesigns('test-3', 'test-4');
        $first = $this->takeStripPhoto(0, '', 'gone', 3);
        self::assertSame([4, null], [$first['limit'], $first['stripDesign']], 'The number of photos of collage.layout');

        // Only one design is left now, but this strip has begun without one.
        (new Filesystem())->remove($this->root . '/private/strips/test-4');
        foreach ([1, 2, 3] as $number) {
            self::assertSame(4, $this->takeStripPhoto($number, $first['file'], 'gone')['limit']);
        }
        $result = $this->send([['applyEffects.php', ['file' => $first['file'], 'style' => 'collage', 'collageLayout' => '2x4-1', 'stripDesign' => 'gone']]])[0]['data'];
        self::assertCount(5, $result['images'] ?? [], json_encode($result) ?: '');
    }

    public function testThePageGetsTheDesignsButNoServerPaths(): void
    {
        $this->useStripDesigns('test-3', 'test-4');
        mkdir($this->root . '/private/strips/broken');

        $handle = curl_init($this->baseUrl . 'settings.php');
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie]]);
        $script = (string) curl_exec($handle);

        self::assertSame(1, preg_match('/^const config = (.*?);const environment = /s', $script, $match));
        $config = json_decode($match[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['test-3', 'test-4'], array_column($config['strip_designs'], 'id'));
        self::assertStringNotContainsString($this->root . '/private', json_encode(array_diff_key($config['strip_designs'][0], ['templateUrl' => 0]), JSON_THROW_ON_ERROR));
    }

    public function testSelfiesWithTheSameNameAreKeptApart(): void
    {
        $this->configure(['ui' => ['selfie_mode' => true]]);
        // Another guest is uploading a photo with the same name.
        $this->savePhoto('image.jpg', 0xFF0000);
        $selfie = $this->root . '/selfie.jpg';
        rename($this->savePhoto('mine.jpg', 0x00FF00), $selfie);

        $result = $this->send([['selfie.php', ['images[0]' => new \CURLFile($selfie, 'image/jpeg', 'image.jpg')]]])[0]['data'];

        self::assertTrue($result['success'], json_encode($result) ?: '');
        self::assertFileExists($this->root . '/data/tmp/image.jpg');
        $images = glob($this->root . '/data/images/*.jpg') ?: [];
        self::assertCount(1, $images);
        $image = imagecreatefromjpeg($images[0]);
        self::assertNotFalse($image);
        self::assertGreaterThan(200, imagecolorat($image, 5, 5) >> 8 & 0xFF);
    }

    public function testStrangersCannotDeletePhotos(): void
    {
        $photo = $this->root . '/data/images/photo.jpg';
        rename($this->savePhoto('photo.jpg'), $photo);
        $token = $this->csrf;

        $this->csrf = 'wrong';
        self::assertSame(403, $this->send([['deletePhoto.php', ['file' => 'photo.jpg']]])[0]['status']);
        self::assertFileExists($photo);

        // The built-in server does not set SERVER_ADDR, so this counts as another device.
        $this->csrf = $token;
        $this->configure(['login' => ['enabled' => true], 'protect' => ['index' => true]]);
        self::assertSame(401, $this->send([['deletePhoto.php', ['file' => 'photo.jpg']]])[0]['status']);
        self::assertFileExists($photo);

        $copies = ['tmp/photo.jpg', 'tmp/photo-1.jpg', 'tmp/deleted/photo-1.jpg', 'tmp/deleted/photo-1-68b1f0c2a3d4e.jpg', 'print/photo-0123456789abcdef0123456789abcdef.jpg', 'qrcodes/photo.png'];
        $others = ['tmp/photo2-1.jpg', 'print/photo2-0123456789abcdef0123456789abcdef.jpg', 'tmp/deleted/other-photo-1.jpg'];
        foreach ([...$copies, ...$others] as $file) {
            @mkdir(dirname($this->root . '/data/' . $file), 0775, true);
            file_put_contents($this->root . '/data/' . $file, 'x');
        }
        $this->configure(['picture' => ['keep_original' => true]]);
        self::assertTrue($this->send([['deletePhoto.php', ['file' => 'photo.jpg']]])[0]['data']['success']);
        self::assertFileDoesNotExist($photo);
        foreach ($copies as $file) {
            self::assertFileDoesNotExist($this->root . '/data/' . $file);
        }
        foreach ($others as $file) {
            self::assertFileExists($this->root . '/data/' . $file);
        }
    }

    public function testSelfiesNeedTheSelfieMode(): void
    {
        $selfie = $this->root . '/selfie.jpg';
        rename($this->savePhoto('mine.jpg'), $selfie);
        $request = [['selfie.php', ['images[0]' => new \CURLFile($selfie, 'image/jpeg', 'image.jpg')]]];

        self::assertSame(403, $this->send($request)[0]['status']);

        $this->configure(['ui' => ['selfie_mode' => true]]);
        $this->csrf = 'wrong';
        self::assertSame(403, $this->send($request)[0]['status']);
        self::assertSame([], glob($this->root . '/data/images/*.jpg'));
    }

    /**
     * @param array<string, mixed> $query
     * @return array{string, array<string, mixed>}
     */
    private function print(array $query = []): array
    {
        return ['print.php?' . http_build_query($query + ['filename' => 'strip.jpg', 'copies' => 1, 'csrf' => $this->csrf]), []];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function printOnce(array $query = []): array
    {
        return $this->send([$this->print($query)], 0)[0]['data'];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configurePrint(array $config): void
    {
        $this->configure([
            'print' => $config + ['method' => 'browser', 'max_multi' => 2],
            'login' => ['staff_panel' => true, 'staff_pin' => password_hash('2468', PASSWORD_DEFAULT)],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function usage(): array
    {
        return $this->send([['printDB.php', ['action' => 'getPrintCount']]], 0)[0]['data'];
    }

    private function saveStrip(): void
    {
        $image = imagecreatetruecolor(600, 1800);
        imagefill($image, 0, 0, 0x884422);
        imagefilledrectangle($image, 0, 0, 200, 300, 0x2244CC);
        imagejpeg($image, $this->root . '/data/images/strip.jpg', 95);
    }

    public function testSessionLimitCountsCopiesUntilTheSessionEnds(): void
    {
        $this->saveStrip();
        $this->configurePrint(['session_limit' => 3]);

        $first = $this->printOnce(['copies' => 2]);
        self::assertSame(['ok', 2, 1, 'session_limit'], [$first['status'], $first['count'], $first['remaining'], $first['reason']]);
        $sheet = $this->root . '/data/print/' . basename($first['sheet']['url']);
        self::assertSame([1200, 1800], array_slice((array) getimagesize($sheet), 0, 2));

        $refused = $this->printOnce(['copies' => 2]);
        self::assertSame(['error', 1, 'session_limit'], [$refused['status'], $refused['remaining'], $refused['reason']]);
        self::assertArrayNotHasKey('sheet', $refused);
        self::assertSame('ok', $this->printOnce()['status']);
        self::assertSame('error', $this->printOnce()['status']);

        // Loading the page again changes nothing.
        $this->send([['csrf.php', []]]);
        self::assertSame(0, $this->usage()['remaining']);

        $token = $this->csrf;
        $this->csrf = 'wrong';
        self::assertSame(403, $this->send([['printDB.php', ['action' => 'endSession']]])[0]['status']);
        $this->csrf = $token;
        self::assertSame(405, $this->sendGet('printDB.php?action=endSession&csrf=' . $token));
        self::assertSame(0, $this->usage()['remaining']);

        self::assertTrue($this->send([['printDB.php', ['action' => 'endSession']]])[0]['data']['success']);
        self::assertSame(3, $this->usage()['remaining']);
        $next = $this->printOnce();
        self::assertSame(['ok', 4, 2], [$next['status'], $next['count'], $next['remaining']]);
    }

    private function sendGet(string $url): int
    {
        $handle = curl_init($this->baseUrl . $url);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie]]);
        curl_exec($handle);

        return (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    }

    /**
     * @return array{int, array<string, mixed>, string} Status, JSON, and the body as it is
     */
    private function read(string $url): array
    {
        $handle = curl_init($this->baseUrl . $url);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie]]);
        $body = (string) curl_exec($handle);

        return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (array) json_decode($body, true), $body];
    }

    public function testStripsAndRetakesAreCountedOnce(): void
    {
        $this->useStripDesigns('test-3', 'test-4');
        $config = $this->root . '/config/my.config.inc.php';
        file_put_contents($config, file_get_contents($config) . "\n\$config['picture']['keep_original'] = true; \$config['login']['enabled'] = false;");
        $shoot = fn (int $number, string $file, string $id): array => $this->send(array_fill(0, 2, ['capture.php', [
            'style' => 'collage', 'file' => $file, 'collageNumber' => $number, 'collageLimit' => 3, 'stripDesign' => 'test-3', 'captureId' => str_pad($id, 16, '0'),
        ]]), 0)[0]['data'];
        $totals = fn (): array => array_intersect_key($this->read('summary.php')[1]['totals'], ['strips' => 1, 'retakes' => 1]);

        // Every request is sent twice with the same ID.
        $file = $shoot(0, '', 'a0')['file'];
        $shoot(1, $file, 'a1');
        $shoot(2, $file, 'a2');
        self::assertSame([], $this->read('summary.php')[1]['days']);
        $shoot(1, $file, 'b1');
        self::assertSame(['strips' => 0, 'retakes' => 1], $totals());
        // Without the review page the old photo is deleted first.
        self::assertTrue($this->send([['deletePhoto.php', ['file' => substr($file, 0, -4) . '-2.jpg']]])[0]['data']['success']);
        $shoot(2, $file, 'b2');
        self::assertSame(['strips' => 0, 'retakes' => 2], $totals());
        // Start over
        $this->send([['unfinishedStrip.php', ['action' => 'end']]]);
        self::assertNotSame($file, $shoot(0, '', 'c0')['file']);
        self::assertSame(['strips' => 0, 'retakes' => 2], $totals());

        $request = ['applyEffects.php', ['file' => $file, 'style' => 'collage', 'filter' => 'plain', 'stripDesign' => 'test-3']];
        $this->send([$request, $request]);
        $this->send([$request]);
        $request[1]['filter'] = 'grayscale';
        self::assertSame($file, $this->send([$request])[0]['data']['file']);
        self::assertSame(['strips' => 1, 'retakes' => 2], $totals());

        // Counts stay when the photo and the design are gone.
        $this->send([['deletePhoto.php', ['file' => $file]]]);
        (new Filesystem())->remove($this->root . '/private/strips');
        $designs = $this->read('summary.php')[1]['totals']['designs'];
        self::assertSame([['test-3', 1]], array_map(static fn (array $design): array => [$design['id'], $design['strips']], $designs));
        self::assertStringNotContainsString(substr($file, 0, -4), implode('', array_map(file_get_contents(...), glob($this->root . '/data/counts/*.php') ?: [])));
    }

    /**
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    private function askForStrip(string $action = 'status', string $file = ''): ?array
    {
        return $this->send([['unfinishedStrip.php', ['action' => $action, 'file' => $file]]], 0)[0]['data']['strip'];
    }

    public function testAStripIsOfferedUntilItIsMadeOrLeft(): void
    {
        $this->useStripDesigns('test-3', 'test-4');
        self::assertNull($this->askForStrip());
        self::assertSame(405, $this->sendGet('unfinishedStrip.php'));
        self::assertSame(400, $this->send([['unfinishedStrip.php', ['action' => 'unknown']]], 0)[0]['status']);

        $file = $this->takeStripPhoto(0, '', 'test-3')['file'];
        $this->takeStripPhoto(1, $file, 'test-3');
        self::assertSame([$file, 2, 3], array_slice(array_values($this->askForStrip() ?? []), 0, 3));
        self::assertSame([0, 1], $this->askForStrip('continue', $file)['photos'] ?? null);
        $this->takeStripPhoto(2, $file, 'test-3');
        self::assertSame(3, $this->askForStrip()['taken'] ?? null);

        // A crash while the strip is made: the question waits for it, and then there is none.
        [, $status] = $this->send([
            ['applyEffects.php', ['file' => $file, 'style' => 'collage', 'filter' => 'plain', 'stripDesign' => 'test-3']],
            ['unfinishedStrip.php', ['action' => 'status']],
        ], 50000);
        self::assertSame(['strip' => null], $status['data']);
        self::assertFileExists($this->root . '/data/images/' . $file);

        $file = $this->takeStripPhoto(0, '', 'test-3')['file'];
        $this->askForStrip('end');
        self::assertNull($this->askForStrip());
        self::assertFileExists($this->root . '/data/tmp/' . substr($file, 0, -4) . '-0.jpg');

        // The next guests were faster than the question.
        $file = $this->takeStripPhoto(0, '', 'test-3')['file'];
        $next = $this->takeStripPhoto(0, '', 'test-4')['file'];
        self::assertFileDoesNotExist($this->root . '/data/tmp/' . substr($file, 0, -4) . '-0.jpg');
        self::assertSame([$next, 1, 4], array_slice(array_values($this->askForStrip() ?? []), 0, 3));
        $this->askForStrip('discard', $next);
        self::assertFileDoesNotExist($this->root . '/data/tmp/' . substr($next, 0, -4) . '-0.jpg');
    }

    public function testStripsAreMadeWhenNothingCanBeCounted(): void
    {
        $this->useStripDesigns('test-3');
        file_put_contents($this->root . '/data/counts', 'not a folder');
        $file = $this->takeStripPhoto(0, '', 'test-3')['file'];
        foreach ([1, 2, 2] as $number) {
            self::assertArrayHasKey('success', $this->takeStripPhoto($number, $file, 'test-3'));
        }
        self::assertSame($file, $this->send([['applyEffects.php', ['file' => $file, 'style' => 'collage', 'filter' => 'plain']]])[0]['data']['file']);
        self::assertSame(2, substr_count((string) file_get_contents($this->root . '/var/log/main.log.php'), 'A count was lost'), 'A retake and a strip');
    }

    public function testOnlyStaffSeeThePaperAndOnlyTheAdminTheSummary(): void
    {
        $this->saveStrip();
        $this->configurePrint([]);
        $config = $this->root . '/config/my.config.inc.php';
        file_put_contents($config, file_get_contents($config) . "\n\$config['login']['enabled'] = true;");
        $change = fn (array $data): array => $this->send([['paper.php', $data]])[0];

        self::assertSame([403, 'locked'], [$this->read('paper.php')[0], $this->read('paper.php')[1]['reason']]);
        self::assertSame(403, $change(['action' => 'sheets', 'sheets' => 5])['status']);
        self::assertSame([401, 'login'], [$this->read('summary.php')[0], $this->read('summary.php')[1]['reason']]);
        self::assertSame(401, $this->send([['summary.php', ['action' => 'delete', 'from' => '2000-01-01', 'to' => '2099-12-31']]])[0]['status']);

        self::assertSame(200, $this->send([['staff.php', ['action' => 'unlock', 'pin' => '2468']]])[0]['status']);
        self::assertSame(401, $this->read('summary.php')[0]);
        self::assertSame(['state' => 'off', 'sheets' => null, 'warning' => 20, 'damaged' => false], $this->read('paper.php')[1]);
        self::assertSame('off', $change(['action' => 'warning', 'warning' => 3])['data']['state']);
        self::assertSame(['state' => 'ok', 'sheets' => 5, 'warning' => 3, 'damaged' => false], $change(['action' => 'sheets', 'sheets' => 5])['data']);
        foreach (['-1', '1.5', '', 'x', '100001', ['1']] as $number) {
            $answer = $change(['action' => 'sheets', 'sheets' => $number]);
            self::assertSame([400, 'number'], [$answer['status'], $answer['data']['reason']]);
        }
        self::assertSame('action', $change(['action' => 'add'])['data']['reason']);
        $token = $this->csrf;
        $this->csrf = 'wrong';
        self::assertSame([403, 'csrf'], [$change(['action' => 'off'])['status'], $change(['action' => 'off'])['data']['reason']]);
        $this->csrf = $token;

        $this->printOnce(['copies' => 2]);
        $this->printOnce(['staff' => 1]);
        self::assertSame(['low', 2], array_slice(array_values($this->read('paper.php')[1]), 0, 2));
        $failed = $this->printOnce(['copies' => 2]);
        self::assertSame('empty', $this->read('paper.php')[1]['state']);
        self::assertTrue($this->send([['printDB.php', ['action' => 'printFailed', 'id' => $failed['sheet']['id']]]])[0]['data']['success']);
        self::assertSame(2, $this->read('paper.php')[1]['sheets']);
        self::assertSame('off', $change(['action' => 'off'])['data']['state']);

        $this->configure(['login' => ['enabled' => false]]);
        [$status, $data] = $this->read('summary.php');
        self::assertSame([200, 3], [$status, $data['totals']['sheets']]);
        self::assertSame('range', $this->read('summary.php?from=2026-12-31')[1]['reason']);
        self::assertStringStartsWith("\u{FEFF}Day,", $this->read('summary.php?format=csv')[2]);
        $delete = ['action' => 'delete', 'from' => '2000-01-01', 'to' => '2099-12-31'];
        $this->csrf = 'wrong';
        self::assertSame(403, $this->send([['summary.php', $delete]])[0]['status']);
        $this->csrf = $token;
        self::assertSame('range', $this->send([['summary.php', ['action' => 'delete']]])[0]['data']['reason']);
        self::assertSame(3, $this->read('summary.php')[1]['totals']['sheets']);
        self::assertSame(['deletedDays' => 1], $this->send([['summary.php', $delete]])[0]['data']);
        self::assertSame([], $this->read('summary.php')[1]['days']);
        self::assertStringContainsString('"summary_deleted","by":"staff","count":1', (string) file_get_contents($this->root . '/data/activity/' . date('Y-m') . '.php'));
    }

    public function testParallelPrintsNeverPassALimit(): void
    {
        $this->saveStrip();
        $this->configurePrint(['session_limit' => 3]);
        $results = $this->send(array_fill(0, 6, $this->print()), 0);
        $statuses = array_count_values(array_map(static fn (array $result): string => $result['data']['status'], $results));
        self::assertSame(3, $statuses['ok']);
        self::assertSame(3, $statuses['error']);
        self::assertSame(3, $this->usage()['count']);

        $this->configurePrint(['limit' => 5]);
        $results = $this->send(array_fill(0, 4, $this->print()), 0);
        $statuses = array_count_values(array_map(static fn (array $result): string => $result['data']['status'], $results));
        self::assertSame(1, $statuses['ok']);
        self::assertSame(1, $statuses['locking']);
        self::assertSame(2, $statuses['error']);
        self::assertSame(['count' => 5, 'locked' => true, 'remaining' => 0, 'reason' => 'locked', 'action' => 'getPrintCount'], $this->usage());
        self::assertSame(5, count(file($this->root . '/data/printed.csv') ?: []));
    }

    public function testStaffReprintsCountOnlyForTheEvent(): void
    {
        $this->saveStrip();
        $this->configurePrint(['session_limit' => 1, 'limit' => 10]);
        self::assertSame('ok', $this->printOnce()['status']);

        // A guest who only claims to be staff
        self::assertSame('session_limit', $this->printOnce(['staff' => 1])['reason']);

        self::assertSame(200, $this->send([['staff.php', ['action' => 'unlock', 'pin' => '2468']]])[0]['status']);
        $staff = $this->printOnce(['staff' => 1, 'copies' => 2]);
        self::assertSame(['ok', 3, 7, 'event_limit'], [$staff['status'], $staff['count'], $staff['remaining'], $staff['reason']]);
        // The open staff panel does not help guests.
        self::assertSame('session_limit', $this->printOnce()['reason']);

        $this->send([['printDB.php', ['action' => 'endSession']]]);
        $this->printOnce(['staff' => 1]);
        self::assertSame(1, $this->usage()['remaining']);
    }

    public function testServerRefusesTooManyCopies(): void
    {
        $this->saveStrip();
        $this->configurePrint([]);

        $refused = $this->printOnce(['copies' => 3]);
        self::assertSame(['error', 'copies'], [$refused['status'], $refused['reason']]);
        $allowed = $this->printOnce(['copies' => 2]);
        self::assertSame(['ok', 2, null], [$allowed['status'], $allowed['count'], $allowed['remaining']]);
    }

    public function testFailedPrintsDoNotCount(): void
    {
        $this->saveStrip();
        // The sheet cannot be made.
        file_put_contents($this->root . '/data/images/broken.jpg', 'broken');
        $this->configurePrint(['session_limit' => 2, 'limit' => 2]);
        self::assertSame('error', $this->printOnce(['filename' => 'broken.jpg'])['status']);
        self::assertSame(['error'], array_values(array_intersect_key($this->printOnce(['filename' => 'missing.jpg']), ['status' => 1])));
        self::assertSame([0, 2], array_values(array_intersect_key($this->usage(), ['count' => 1, 'remaining' => 1])));

        // The print command fails.
        $this->configurePrint(['session_limit' => 2, 'limit' => 2, 'method' => 'command', 'max_multi' => 1]);
        $config = (string) file_get_contents($this->root . '/config/my.config.inc.php');
        file_put_contents($this->root . '/config/my.config.inc.php', $config . "\n\$config['commands'] = ['print' => 'false %s'];");
        self::assertSame('error', $this->printOnce()['status']);
        self::assertSame(0, $this->usage()['count']);

        // The browser could not load the sheet.
        $this->configurePrint(['session_limit' => 2, 'limit' => 2]);
        $locking = $this->printOnce(['copies' => 2]);
        self::assertSame('locking', $locking['status']);
        $undo = ['printDB.php', ['action' => 'printFailed', 'id' => $locking['sheet']['id']]];
        self::assertFalse($this->send([['printDB.php', ['action' => 'printFailed', 'id' => 'strip']]])[0]['data']['success']);
        self::assertTrue($this->send([$undo])[0]['data']['success']);
        self::assertFalse($this->send([$undo])[0]['data']['success'], 'Only once');
        self::assertSame(['count' => 0, 'locked' => false, 'remaining' => 2, 'reason' => 'event_limit', 'action' => 'getPrintCount'], $this->usage());
    }

    public function testOnlyTheAdminCanResetTheCounter(): void
    {
        $this->saveStrip();
        $this->configurePrint(['limit' => 2]);
        self::assertSame('locking', $this->printOnce(['copies' => 2])['status']);
        self::assertSame(['locked', true], array_values(array_intersect_key($this->printOnce(), ['reason' => 1, 'locked' => 1])));
        $reset = ['admin.php', ['type' => 'resetPrintCount']];

        $print = ['method' => 'browser', 'max_multi' => 2, 'limit' => 2];
        $this->configure(['login' => ['enabled' => true], 'print' => $print]);
        self::assertSame(302, $this->send([$reset])[0]['status']);
        $this->configure(['login' => ['enabled' => false], 'print' => $print]);
        $token = $this->csrf;
        $this->csrf = 'wrong';
        self::assertSame(403, $this->send([$reset])[0]['status']);
        $this->csrf = $token;
        self::assertSame(2, $this->usage()['count']);
        self::assertTrue($this->usage()['locked']);

        self::assertTrue($this->send([$reset])[0]['data']['success']);
        self::assertSame(['count' => 0, 'locked' => false, 'remaining' => 2, 'reason' => 'event_limit', 'action' => 'getPrintCount'], $this->usage());
        $lists = glob($this->root . '/data/printed-*.csv') ?: [];
        self::assertCount(1, $lists);
        self::assertCount(2, file($lists[0]) ?: []);
        self::assertSame('ok', $this->printOnce()['status']);
    }

    /**
     * Save settings like the admin panel, and return the answer with the settings that are stored afterwards.
     *
     * @param array<string, mixed> $data
     * @return array{array{status: int, time: float, data: array<string, mixed>}, array<string, mixed>}
     */
    private function saveSettings(array $data): array
    {
        $file = $this->root . '/config/my.config.inc.php';
        $data += ['type' => 'config', 'configuration_revision' => hash_file('sha256', $file)];
        $answer = $this->send([['admin.php', $data]], 0)[0];

        return [$answer, (static function () use ($file): array {
            $config = [];
            $stored = include $file;

            return is_array($stored) ? $stored : $config;
        })()];
    }

    /**
     * Name of a setting as shown in the admin panel
     */
    private function label(string $section, string $key): string
    {
        $texts = (array) json_decode((string) file_get_contents($this->root . '/resources/lang/en.json'), true);

        return $texts[$section] . ' > ' . $texts[$section . ':' . $key];
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function refusedLogins(): array
    {
        return [
            'login without a password or PIN' => [['enabled' => 'true'], 'login_enabled'],
            'login with a short PIN' => [['enabled' => 'true', 'keypad' => 'true', 'pin' => '123'], 'login_pin'],
            'login with letters as PIN' => [['enabled' => 'true', 'keypad' => 'true', 'pin' => 'true'], 'login_pin'],
            'login by PIN without a PIN' => [['enabled' => 'true', 'password' => 'secret', 'keypad' => 'true'], 'login_keypad'],
            'short PIN for later' => [['pin' => '123'], 'login_pin'],
            'rental PIN without a PIN' => [['rental_keypad' => 'true'], 'login_rental_keypad'],
            'rental PIN like the admin PIN' => [['pin' => '1234', 'rental_keypad' => 'true', 'rental_pin' => '1234'], 'login_rental_pin'],
            'staff panel without a PIN' => [['staff_panel' => 'true'], 'login_staff_panel'],
            'staff panel with a wrong PIN' => [['staff_panel' => 'true', 'staff_pin' => '12a4'], 'login_staff_pin'],
        ];
    }

    /**
     * @param array<string, string> $login
     */
    #[DataProvider('refusedLogins')]
    public function testLoginThatCannotWorkIsRefused(array $login, string $setting): void
    {
        $before = file_get_contents($this->root . '/config/my.config.inc.php');

        [$answer] = $this->saveSettings(['login' => $login, 'event' => ['textLeft' => 'Party']]);

        self::assertSame([422, 'error'], [$answer['status'], $answer['data']['status'] ?? null]);
        self::assertSame($this->label('authentication', $setting), strtok($answer['data']['message'], "\n"));
        self::assertSame($before, file_get_contents($this->root . '/config/my.config.inc.php'));
    }

    public function testStoredLoginStaysWhenOtherSettingsAreSaved(): void
    {
        $login = ['keypad' => 'true', 'pin' => '1234', 'rental_keypad' => 'true', 'rental_pin' => '5678', 'staff_panel' => 'true', 'staff_pin' => '2468'];
        [$answer, $stored] = $this->saveSettings(['login' => $login]);
        self::assertSame('success', $answer['data']['status'] ?? null, (string) json_encode($answer));
        self::assertTrue(password_verify('1234', $stored['login']['pin']));

        // The page shows empty fields for PINs.
        $empty = ['pin' => '', 'rental_pin' => '', 'staff_pin' => ''];
        [$answer, $after] = $this->saveSettings(['login' => $empty + $login, 'event' => ['textLeft' => 'Party']]);
        self::assertSame('success', $answer['data']['status'] ?? null, (string) json_encode($answer));
        self::assertSame($stored['login'], $after['login']);
        self::assertSame('Party', $after['event']['textLeft']);

        // The new admin PIN is the stored rental PIN.
        [$answer] = $this->saveSettings(['login' => ['pin' => '5678'] + $empty + $login]);
        self::assertSame(422, $answer['status']);
    }

    public function testSettingsCanBeSavedWhileTheStoredLoginCannotWork(): void
    {
        $this->configure(['login' => ['rental_keypad' => true, 'staff_panel' => true]]);

        $login = ['rental_keypad' => 'true', 'staff_panel' => 'true', 'staff_pin' => ''];
        [$answer, $stored] = $this->saveSettings(['login' => $login, 'event' => ['textLeft' => 'Party']]);
        self::assertSame('success', $answer['data']['status'] ?? null, (string) json_encode($answer));
        self::assertSame(['rental_keypad' => true, 'staff_panel' => true], $stored['login']);
        self::assertSame('Party', $stored['event']['textLeft']);

        [$answer] = $this->saveSettings(['login' => ['enabled' => 'true'] + $login]);
        self::assertSame(422, $answer['status']);
    }

    public function testPhotosFromThePreviewComeBackWithTheDeviceCam(): void
    {
        foreach (['none', 'url', 'device_cam'] as $mode) {
            [, $stored] = $this->saveSettings(['preview' => ['mode' => $mode, 'camTakesPic' => 'true']]);
            self::assertTrue($stored['preview']['camTakesPic'], $mode);
        }
        [, $stored] = $this->saveSettings(['preview' => ['mode' => 'device_cam', 'camTakesPic' => 'false']]);
        self::assertArrayNotHasKey('camTakesPic', $stored['preview'] ?? [], 'Another command takes the photos');
    }

    public function testRefusedValuesNameTheSetting(): void
    {
        $refused = [
            'screensaver:screensaver_timeout_minutes' => ['screensaver' => ['timeout_minutes' => '']],
            'preview:preview_videoWidth' => ['preview' => ['videoWidth' => 'wide']],
            'screensaver:screensaver_text_backdrop_opacity' => ['screensaver' => ['text_backdrop_opacity' => 'half']],
            'pictures:picture_rotation' => ['picture' => ['rotation' => '360']],
        ];
        $before = file_get_contents($this->root . '/config/my.config.inc.php');
        foreach ($refused as $setting => $data) {
            [$answer] = $this->saveSettings($data);
            self::assertSame(422, $answer['status'], $setting);
            self::assertSame(array_key_first($data) . '[' . array_key_first(current($data)) . ']', $answer['data']['setting']);
            self::assertSame($this->label(...explode(':', $setting)), strtok($answer['data']['message'], "\n"));
            self::assertStringNotContainsString('photobooth.', $answer['data']['message']);
        }
        self::assertSame($before, file_get_contents($this->root . '/config/my.config.inc.php'));

        [$answer, $stored] = $this->saveSettings([
            'picture' => ['rotation' => '-90'],
            'collage' => ['take_frame' => 'always', 'frame' => ''],
            'screensaver' => ['timeout_minutes' => '7', 'text_backdrop_opacity' => '0.5', 'folder_source' => 'private\\screensavers\\party\\'],
        ]);
        self::assertSame('success', $answer['data']['status'] ?? null, (string) json_encode($answer));
        self::assertSame(-90, $stored['picture']['rotation']);
        self::assertArrayNotHasKey('take_frame', $stored['collage'] ?? [], 'Off is the default');
        self::assertSame([7, 0.5, 'private/screensavers/party'], [$stored['screensaver']['timeout_minutes'], $stored['screensaver']['text_backdrop_opacity'], $stored['screensaver']['folder_source']]);
    }

    public function testSettingsThatWereTurnedOffAreNamed(): void
    {
        [$answer, $stored] = $this->saveSettings([
            'logo' => ['enabled' => 'true', 'path' => 'private/missing.png'],
            'filters' => ['enabled' => 'true'],
            'picture' => ['keep_original' => 'false'],
            'get_request' => ['countdown' => 'true', 'processed' => 'false', 'server' => ''],
            'print' => ['print_frame' => 'false', 'frame' => ''],
        ]);
        self::assertSame('success', $answer['data']['status'] ?? null, (string) json_encode($answer));
        self::assertFalse($stored['logo']['enabled']);
        self::assertSame(
            [$this->label('frontpage', 'logo_enabled'), $this->label('pictures', 'filters_enabled'), $this->label('get_request', 'get_request_countdown')],
            array_map(static fn (string $text): string => (string) strtok($text, "\n"), $answer['data']['turnedOff'])
        );
        self::assertStringContainsString($this->label('get_request', 'get_request_server'), $answer['data']['turnedOff'][2]);

        [$answer] = $this->saveSettings(['filters' => ['enabled' => 'true'], 'picture' => ['keep_original' => 'true']]);
        self::assertSame([], $answer['data']['turnedOff']);
    }

    public function testGuestsCannotUnlockPrintingWithoutTheStaffPin(): void
    {
        $this->configure(['login' => ['staff_panel' => true, 'staff_pin' => password_hash('2468', PASSWORD_DEFAULT)]]);
        touch($this->root . '/data/print.lock');
        $unlock = fn (array $data): array => $this->send([['printDB.php', ['action' => 'unlockPrint'] + $data]])[0];

        self::assertSame(403, $unlock([])['status']);
        self::assertSame(403, $unlock(['pin' => '1357'])['status']);
        self::assertFileExists($this->root . '/data/print.lock');
        self::assertTrue($unlock(['pin' => '2468'])['data']['success']);
        self::assertFileDoesNotExist($this->root . '/data/print.lock');
    }

    public function testUnlockingIsASuccessWhenNothingWasLocked(): void
    {
        self::assertTrue($this->send([['admin.php', ['type' => 'unlockPrint']]])[0]['data']['success']);
    }

    public function testRandomPicturesComeFromTheChosenFolderOnly(): void
    {
        mkdir($this->root . '/private/screensavers/party', 0775, true);
        mkdir($this->root . '/private/empty');
        mkdir($this->root . '/resources/img/frames', 0775, true);
        foreach (['config', 'resources/img/frames', 'private/screensavers/party'] as $folder) {
            imagepng(imagecreatetruecolor(2, 2), $this->root . '/' . $folder . '/1.png');
        }
        $statuses = [
            '' => 200,
            'demoframes' => 200,
            'private/screensavers/party' => 200,
            'private\\screensavers\\party\\' => 200,
            $this->root . '/private/screensavers/party' => 200,
            'private/missing' => 404,
            'private/empty' => 404,
            'private/../config' => 404,
            '..\\config' => 404,
            'config' => 404,
            '/etc' => 404,
        ];
        foreach ($statuses as $folder => $status) {
            self::assertSame($status, $this->send([['randomImg.php?dir=' . rawurlencode($folder), []]], 0)[0]['status'], $folder);
        }
    }
}
