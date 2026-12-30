<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\DailySummaryService;
use Photobooth\Service\PaperCounterService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests to api/strips.php, like the Strip Designs page.
 */
final class StripDesignsEndpointTest extends TestCase
{
    private const SHEET = __DIR__ . '/../../fixtures/strips/sheet-4';

    private string $root;
    private string $baseUrl;
    private string $cookie = '';
    private string $csrf = '';
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $repository = dirname(__DIR__, 3);
        $this->root = sys_get_temp_dir() . '/pb-strips-' . bin2hex(random_bytes(5));
        foreach (['config', 'private/images/demo', 'resources/lang', 'resources/img'] as $directory) {
            mkdir($this->root . '/' . $directory, 0775, true);
        }
        (new Filesystem())->mirror($repository . '/resources/fonts/dosis', $this->root . '/resources/fonts/dosis');
        copy($repository . '/package.json', $this->root . '/package.json');
        copy($repository . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
        $photo = imagecreatetruecolor(300, 200);
        imagefill($photo, 0, 0, 0x00FF00);
        imagepng($photo, $this->root . '/private/images/demo/1.png');
        $this->configure(true);

        $router = $this->root . '/router.php';
        file_put_contents($router, sprintf(
            <<<'PHP'
                <?php
                require_once %1$s . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = %2$s . '/';
                chdir(%1$s . '/api');
                if ($_SERVER['REQUEST_URI'] === '/api/test-login') {
                    require %1$s . '/lib/boot.php';
                    $_SESSION['auth'] = true;
                    exit();
                }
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
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $server = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'post_max_size=2M', '-d', 'upload_max_filesize=1M', '-S', $address, $router],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes,
            $repository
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
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (isset($this->root)) {
            (new Filesystem())->remove($this->root);
        }
    }

    private function configure(bool $hasLogin): void
    {
        $config = ['login' => ['enabled' => $hasLogin, 'username' => 'a', 'password' => 'x'], 'dev' => ['loglevel' => 0]];
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php $config = ' . var_export($config, true) . ';');
    }

    /**
     * @param array<string, mixed>|null $fields Null for a GET request
     * @return array{int, array<string, mixed>, string} Status, JSON, and the body as it is
     */
    private function send(string $url, ?array $fields = null, string $method = ''): array
    {
        $handle = curl_init($this->baseUrl . $url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie, 'Expect:'],
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($fields !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, array_map(static fn (mixed $value): mixed => is_array($value) ? json_encode($value) : $value, $fields));
        }
        if ($method !== '') {
            curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        }
        $body = (string) curl_exec($handle);

        return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (array) json_decode($body, true), $body];
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{int, array<string, mixed>, string}
     */
    private function post(string $action, array $fields = []): array
    {
        return $this->send('strips.php', $fields + ['action' => $action, 'csrf' => $this->csrf]);
    }

    /**
     * @param array{int, array<string, mixed>, string} $answer
     */
    private static function assertRefused(int $status, string $reason, array $answer, string $message = ''): void
    {
        self::assertSame([$status, $reason], [$answer[0], $answer[1]['reason'] ?? null], $message . ' ' . $answer[2]);
        self::assertArrayHasKey('error', $answer[1]);
        self::assertStringNotContainsString(sys_get_temp_dir(), $answer[2]);
    }

    /**
     * From version 8.6 on, PHP answers by itself when a request is larger than post_max_size.
     *
     * @param array{int, array<string, mixed>, string} $answer
     */
    private static function assertTooLargeForPhp(array $answer): void
    {
        self::assertSame(413, $answer[0], $answer[2]);
        if (PHP_VERSION_ID < 80600 || $answer[1] !== []) {
            self::assertRefused(413, 'upload_limit', $answer);
        }
    }

    /**
     * @return array<string, mixed> Picture
     */
    private function import(string $file = self::SHEET . '/template.png'): array
    {
        [$status, $answer, $body] = $this->post('import', ['template' => new \CURLFile($file, 'image/png', '../../evil.php')]);
        self::assertSame(200, $status, $body);

        return $answer['picture'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(string $picture): array
    {
        $data = (array) json_decode((string) file_get_contents(self::SHEET . '/strip.json'), true);
        unset($data['id']);

        return ['templateImage' => $picture, 'name' => 'Red and blue'] + $data;
    }

    public function testNobodyGetsInWithoutLoginOrToken(): void
    {
        self::assertRefused(401, 'login', $this->send('strips.php?action=list'));
        self::assertRefused(401, 'login', $this->send('strips.php?action=download&id=a'));
        $actions = ['import', 'package', 'propose', 'suggest', 'cut', 'preview', 'printed', 'save', 'duplicate', 'enable', 'delete'];
        foreach ($actions as $action) {
            self::assertRefused(401, 'login', $this->post($action), $action);
        }

        $this->send('test-login');
        self::assertSame(200, $this->send('strips.php?action=list')[0]);
        foreach ($actions as $action) {
            foreach (['wrong', ''] as $token) {
                self::assertRefused(403, 'csrf', $this->post($action, ['csrf' => $token, 'template' => new \CURLFile(self::SHEET . '/template.png')]), $action);
            }
        }
        self::assertRefused(403, 'csrf', $this->send('strips.php', ['action' => 'save']));
        self::assertDirectoryDoesNotExist($this->root . '/private/strips');

        // A GET request never changes anything.
        self::assertRefused(400, 'request', $this->send('strips.php?action=delete&id=a&csrf=' . $this->csrf));
        self::assertRefused(405, 'method', $this->send('strips.php?action=list', null, 'DELETE'));
        self::assertRefused(400, 'request', $this->post('unknown'));
        self::assertRefused(400, 'request', $this->post('save', ['data' => '{']));

        $this->cookie = '';
        $this->configure(false);
        self::assertSame([200, ['designs' => [], 'folders' => [], 'foldersToken' => 'none']], array_slice($this->send('strips.php?action=list'), 0, 2), 'The admin panel is open without a login, too');
    }

    public function testOnlyRealPicturesAreImported(): void
    {
        $this->send('test-login');
        $make = function (string $name, int $width, int $height): \CURLFile {
            $image = imagecreatetruecolor(max(1, $width), max(1, $height));
            imagepng($image, $this->root . '/' . $name);

            return new \CURLFile($this->root . '/' . $name);
        };
        file_put_contents($this->root . '/text.png', '<?php echo 1;');
        file_put_contents($this->root . '/large.png', str_repeat('x', 1100000));
        file_put_contents($this->root . '/huge.png', str_repeat('x', 2200000));
        foreach ([
            [422, 'picture_shape', $make('poster.png', 1414, 2000)],
            [422, 'picture_shape', $make('lying.png', 1800, 1200)],
            [422, 'picture_too_small', $make('small.png', 300, 900)],
            [422, 'picture_type', new \CURLFile($this->root . '/text.png', 'image/png')],
            [413, 'upload_limit', new \CURLFile($this->root . '/large.png')],
        ] as [$status, $reason, $file]) {
            self::assertRefused($status, $reason, $this->post('import', ['template' => $file]), $file->getFilename());
        }
        $answer = $this->post('import', ['template' => new \CURLFile($this->root . '/huge.png')]);
        self::assertTooLargeForPhp($answer);
        self::assertRefused(400, 'upload_failed', $this->post('import'));
        // A path in a field is not an upload.
        self::assertRefused(400, 'upload_failed', $this->post('import', ['template' => $this->root . '/small.png']));
        self::assertRefused(400, 'upload_failed', $this->post('import', ['template[tmp_name]' => $this->root . '/small.png', 'template[error]' => '0']));
        self::assertSame([], glob($this->root . '/private/strips/.pictures/*') ?: []);

        $picture = $this->import();
        self::assertSame(['two-up-sheet', 'underlay'], [$picture['sheetMode'], $picture['renderLayer']]);
        self::assertStringNotContainsString('evil', $picture['name']);
        self::assertFileEquals(self::SHEET . '/template.png', $this->root . '/private/strips/.pictures/' . $picture['name']);
    }

    public function testADesignFromImportToDeletion(): void
    {
        $this->send('test-login');
        $data = self::data($this->import()['name']);

        [$status, , $preview] = $this->post('preview', ['data' => $data]);
        self::assertSame(200, $status, $preview);
        $image = imagecreatefromstring($preview);
        self::assertNotFalse($image);
        self::assertSame([1200, 1800], [imagesx($image), imagesy($image)]);
        self::assertEqualsWithDelta(0xFF, imagecolorat($image, 300, 200) >> 8 & 0xFF, 4, 'A sample photo');
        self::assertRefused(422, 'invalid', $this->post('preview', ['data' => ['slots' => []] + $data]));
        self::assertRefused(422, 'picture_missing', $this->post('preview', ['data' => ['templateImage' => '../../config/a.png'] + $data]));

        [$status, $answer, $body] = $this->post('save', ['data' => $data]);
        self::assertSame(200, $status, $body);
        $design = $answer['design'];
        self::assertSame(['red-and-blue', true, true, null], [$design['id'], $design['enabled'], $design['used'], $design['reason']]);
        self::assertRefused(422, 'invalid', $this->post('save', ['data' => ['shotCount' => 9] + $data]));
        self::assertRefused(409, 'exists', $this->post('save', ['data' => ['id' => 'red-and-blue'] + $data]));

        // Two windows: the second one does not know the change of the first.
        $first = $this->post('save', ['data' => ['name' => 'First'] + $design['data'], 'token' => $design['token']])[1]['design'];
        self::assertSame('First', $first['name']);
        foreach ([
            ['save', ['data' => $design['data']]],
            ['enable', ['id' => $design['id'], 'enabled' => '0']],
            ['delete', ['id' => $design['id']]],
        ] as [$action, $fields]) {
            self::assertRefused(409, 'stale', $this->post($action, $fields + ['token' => $design['token']]), $action);
        }
        self::assertRefused(409, 'stale', $this->post('delete', ['id' => $design['id']]), 'No token');

        $copy = $this->post('duplicate', ['id' => $design['id']])[1]['design'];
        self::assertSame(['First 2', false], [$copy['name'], $copy['enabled']]);
        $on = $this->post('enable', ['id' => $copy['id'], 'enabled' => '1', 'token' => $copy['token']])[1]['design'];
        self::assertTrue($on['used']);
        $off = $this->post('enable', ['id' => $copy['id'], 'enabled' => '0', 'token' => $on['token']])[1]['design'];
        self::assertFalse($off['enabled']);
        self::assertSame($off, $this->send('strips.php?action=get&id=' . $copy['id'])[1]['design']);
        self::assertCount(2, $this->send('strips.php?action=list')[1]['designs']);

        self::assertSame([200, ['deleted' => true]], array_slice($this->post('delete', ['id' => $copy['id'], 'token' => $off['token']]), 0, 2));
        self::assertRefused(404, 'not_found', $this->send('strips.php?action=get&id=' . $copy['id']));
        self::assertRefused(404, 'not_found', $this->post('delete', ['id' => '../strips/' . $design['id'], 'token' => $first['token']]));
        self::assertCount(1, $this->send('strips.php?action=list')[1]['designs']);
        $log = (string) file_get_contents($this->root . '/data/activity/' . date('Y-m') . '.php');
        self::assertSame(1, substr_count($log, '"action":"design_deleted","by":"admin","design":"' . $copy['id'] . '"'), $log);
        self::assertGreaterThanOrEqual(4, substr_count($log, 'design_saved'));
    }

    public function testAPrintedTestSheetCountsAsPaperOnly(): void
    {
        $this->send('test-login');
        $previous = PathUtility::$rootPathCache;
        PathUtility::$rootPathCache = $this->root . '/';
        try {
            // Off until staff enter a number, but the summary counts
            self::assertSame([200, ['counted' => true]], array_slice($this->post('printed'), 0, 2));
            $paper = new PaperCounterService();
            self::assertSame('off', $paper->getStatus()['state']);
            $paper->setSheets(5);
            self::assertSame(200, $this->post('printed')[0]);
            self::assertSame(4, $paper->getStatus()['sheets']);
            // More than one is not possible.
            self::assertSame(200, $this->post('printed', ['copies' => '50'])[0]);
            self::assertSame(3, $paper->getStatus()['sheets']);
            $totals = (new DailySummaryService())->getSummary('2000-01-01', '2999-12-31')['totals'];
            self::assertSame([3, 0], [$totals['sheets'], $totals['strips']]);
            self::assertSame([], glob($this->root . '/data/{printed*,print/*}', GLOB_BRACE) ?: [], 'No print of a guest');
        } finally {
            PathUtility::$rootPathCache = $previous;
        }
    }

    public function testSeasonalDesignsAndDates(): void
    {
        foreach (['christmas-a', 'christmas-a-3'] as $id) {
            (new Filesystem())->mirror(dirname(__DIR__, 3) . '/resources/strips/' . $id, $this->root . '/resources/strips/' . $id);
        }
        $ids = ['christmas-a', 'christmas-a-3'];
        self::assertRefused(401, 'login', $this->post('seasonal', ['ids' => $ids, 'enabled' => '1']));
        // The page of the guests needs no login.
        [$status, $answer] = $this->send('stripMenu.php');
        self::assertSame([200, []], [$status, $answer['designs']]);
        self::assertGreaterThan(0, $answer['seconds']);
        self::assertLessThanOrEqual(25 * 3600, $answer['seconds']);

        $this->send('test-login');
        self::assertRefused(403, 'csrf', $this->send('strips.php', ['action' => 'seasonal', 'ids' => $ids, 'enabled' => '1']));
        self::assertSame(200, $this->post('seasonal', ['ids' => $ids, 'season' => ''])[0]);
        self::assertSame([], $this->send('stripMenu.php')[1]['designs']);
        self::assertSame(200, $this->post('seasonal', ['ids' => $ids, 'enabled' => '1'])[0]);
        self::assertSame($ids, array_column($this->send('stripMenu.php')[1]['designs'], 'id'));
        self::assertSame(405, $this->send('stripMenu.php', ['a' => 'b'])[0]);
        self::assertRefused(422, 'invalid', $this->post('seasonal', ['ids' => $ids, 'season' => ['from' => '02-30', 'to' => '03-01']]));
        self::assertRefused(404, 'not_found', $this->post('seasonal', ['ids' => ['x'], 'enabled' => '1']));

        $copy = $this->post('duplicate', ['id' => 'christmas-a'])[1]['design'];
        $dated = $this->post('season', ['id' => $copy['id'], 'season' => ['from' => '02-29', 'to' => '03-01'], 'token' => $copy['token']])[1]['design'];
        self::assertSame(['from' => '02-29', 'to' => '03-01'], $dated['season']);
        self::assertRefused(409, 'stale', $this->post('season', ['id' => $copy['id'], 'season' => '', 'token' => $copy['token']]));
        self::assertNull($this->post('season', ['id' => $copy['id'], 'season' => '', 'token' => $dated['token']])[1]['design']['season']);
    }

    public function testFoldersForGuests(): void
    {
        $repository = dirname(__DIR__, 3);
        foreach (['christmas-a', 'christmas-a-3', 'summer-a'] as $id) {
            (new Filesystem())->mirror($repository . '/resources/strips/' . $id, $this->root . '/resources/strips/' . $id);
        }
        self::assertRefused(401, 'login', $this->post('folders', ['folders' => [], 'token' => 'none']));
        self::assertSame([], $this->send('stripMenu.php')[1]['folders']);
        $this->send('test-login');
        self::assertRefused(403, 'csrf', $this->send('strips.php', ['action' => 'folders', 'folders' => [], 'token' => 'none']));
        self::assertRefused(400, 'request', $this->post('folders', ['folders' => 'x', 'token' => 'none']));
        $this->post('seasonal', ['ids' => ['christmas-a', 'christmas-a-3'], 'season' => '']);
        $this->post('seasonal', ['ids' => ['christmas-a', 'christmas-a-3'], 'enabled' => '1']);

        $list = $this->send('strips.php?action=list')[1];
        self::assertSame([], $list['folders']);
        $folders = [
            ['name' => 'Pasko </script>', 'designs' => ['christmas-a', 'christmas-a-3']],
            ['name' => 'Summer', 'designs' => ['summer-a']],
        ];
        [$status, $saved] = $this->post('folders', ['folders' => $folders, 'token' => $list['foldersToken']]);
        self::assertSame(200, $status);
        self::assertSame(['folders', 'foldersToken'], array_keys($saved));
        self::assertRefused(409, 'stale', $this->post('folders', ['folders' => [], 'token' => $list['foldersToken']]));
        self::assertRefused(422, 'invalid', $this->post('folders', ['folders' => [['name' => '', 'designs' => []]], 'token' => $saved['foldersToken']]));
        self::assertSame($saved, array_intersect_key($this->send('strips.php?action=list')[1], $saved));
        self::assertSame($saved, $this->post('folders', ['folders' => $saved['folders'], 'token' => $saved['foldersToken']])[1]);

        $forGuests = [['id' => $saved['folders'][0]['id'], 'name' => 'Pasko </script>']];
        $menu = $this->send('stripMenu.php')[1];
        self::assertSame($forGuests, $menu['folders'], 'Summer is off');
        self::assertSame([$forGuests[0]['id'], $forGuests[0]['id']], array_column($menu['designs'], 'folder'));
        self::assertStringContainsString('"strip_folders":' . json_encode($forGuests), $this->send('settings.php')[2]);

        $log = implode('', array_map(file_get_contents(...), glob($this->root . '/data/activity/*.php') ?: []));
        self::assertSame(1, substr_count($log, '"action":"folders_saved","by":"admin","count":2'), 'Saving the same again is no change. ' . $log);
        self::assertStringNotContainsString('Pasko', $log);
    }

    public function testTemplateEditor(): void
    {
        self::assertRefused(401, 'login', $this->post('qr', ['link' => 'https://example.com']));
        $this->send('test-login');
        $rows = $this->post('qr', ['link' => 'https://example.com'])[1]['rows'];
        self::assertMatchesRegularExpression('/^[01]{21,}$/', $rows[0]);
        self::assertRefused(422, 'invalid', $this->post('qr', ['link' => '']));

        // Any shape, but only pictures and fonts
        $picture = $this->send('strips.php', ['action' => 'art', 'csrf' => $this->csrf, 'template' => new \CURLFile($this->root . '/private/images/demo/1.png')])[1]['picture'];
        self::assertSame([300, 200], [$picture['width'], $picture['height']]);
        self::assertRefused(422, 'picture_type', $this->send('strips.php', ['action' => 'art', 'csrf' => $this->csrf, 'template' => new \CURLFile($this->root . '/package.json')]));
        $font = new \CURLFile($this->root . '/resources/fonts/dosis/Dosis-SemiBold.ttf');
        $answer = $this->send('strips.php', ['action' => 'font', 'csrf' => $this->csrf, 'template' => $font])[1];
        self::assertSame(['Dosis-SemiBold.ttf', ['Dosis-SemiBold.ttf']], [$answer['name'], array_keys($answer['fonts'])]);
        self::assertNull($this->send('strips.php', ['action' => 'font', 'csrf' => $this->csrf, 'template' => $font])[1]['name'], 'The same file again');
        self::assertRefused(422, 'font', $this->send('strips.php', ['action' => 'font', 'csrf' => $this->csrf, 'template' => new \CURLFile($this->root . '/package.json')]));
    }

    public function testHolesAreCutAndFound(): void
    {
        $this->send('test-login');
        $picture = $this->import();
        self::assertSame([200, ['shotCount' => 0, 'slots' => [], 'source' => null, 'problem' => 'none', 'front' => 'none']], array_slice($this->post('suggest', ['picture' => $picture['name']]), 0, 2));
        $boxes = [['x' => 100, 'y' => 100, 'w' => 400, 'h' => 300], ['x' => 700, 'y' => 100, 'w' => 400, 'h' => 300]];

        [$status, $answer, $body] = $this->post('cut', ['picture' => $picture['name'], 'boxes' => $boxes, 'mode' => 'box', 'radius' => '40']);
        self::assertSame(200, $status, $body);
        self::assertSame(['overlay', 1, $picture['name']], [$answer['picture']['renderLayer'], $answer['picture']['shotCount'], $answer['picture']['original']]);
        self::assertCount(2, $this->post('suggest', ['picture' => $answer['picture']['name']])[1]['slots']);
        self::assertSame(200, $this->post('cut', ['picture' => $picture['name'], 'boxes' => $boxes, 'mode' => 'color', 'tolerance' => '5'])[0]);
        self::assertRefused(422, 'invalid', $this->post('cut', ['picture' => $picture['name'], 'boxes' => []]));
        self::assertRefused(422, 'no_area', $this->post('cut', ['picture' => $picture['name'], 'mode' => 'frames']));
        self::assertRefused(422, 'invalid', $this->post('cut', ['picture' => $picture['name'], 'boxes' => $boxes, 'radius' => '-1']));
        self::assertRefused(422, 'picture_missing', $this->post('cut', ['picture' => '../sheet.png', 'boxes' => $boxes]));

        // The print sheet of a single strip has it twice.
        $strip = imagecreatetruecolor(600, 1800);
        imagefill($strip, 0, 0, 0xB02020);
        imagepng($strip, $this->root . '/strip.png');
        $single = $this->import($this->root . '/strip.png');
        $data = [
            'schemaVersion' => 2, 'shotCount' => 1, 'sheetMode' => 'single-strip', 'renderLayer' => 'underlay', 'canvas' => ['width' => 600, 'height' => 1800],
            'templateImage' => $single['name'], 'slots' => [['index' => 1, 'x' => 100, 'y' => 100, 'w' => 400, 'h' => 300, 'fit' => 'cover']],
        ];
        $sheet = imagecreatefromstring($this->post('preview', ['data' => $data, 'sheet' => '1'])[2]);
        self::assertNotFalse($sheet);
        self::assertSame([1200, 1800], [imagesx($sheet), imagesy($sheet)]);
        foreach ([300, 900] as $x) {
            self::assertEqualsWithDelta(0xFF, imagecolorat($sheet, $x, 250) >> 8 & 0xFF, 4);
        }

        // The correction of the design is only in the sheet for the printer.
        $data = ['schemaVersion' => 3, 'printCalibration' => ['offsetX' => 40, 'offsetY' => 0, 'bleedScale' => 100]] + $data;
        $strip = imagecreatefromstring($this->post('preview', ['data' => $data])[2]);
        $moved = imagecreatefromstring($this->post('preview', ['data' => $data, 'sheet' => '1'])[2]);
        self::assertNotFalse($strip);
        self::assertNotFalse($moved);
        self::assertEqualsWithDelta(0xFF, imagecolorat($strip, 110, 250) >> 8 & 0xFF, 4);
        self::assertEqualsWithDelta(0x20, imagecolorat($moved, 110, 250) >> 8 & 0xFF, 4);
        self::assertEqualsWithDelta(0xFF, imagecolorat($moved, 530, 250) >> 8 & 0xFF, 4);
        self::assertSame([], glob($this->root . '/data/{print,images,tmp}/*', GLOB_BRACE) ?: [], 'A test print leaves nothing behind');
    }

    public function testADesignIsDownloadedChangedAndUploaded(): void
    {
        $this->send('test-login');
        $picture = $this->import();
        $design = $this->post('save', ['data' => self::data($picture['name'])])[1]['design'];
        self::assertRefused(404, 'not_found', $this->send('strips.php?action=download&id=' . urlencode('../' . $design['id'])));
        [$status, , $zip] = $this->send('strips.php?action=download&id=' . $design['id']);
        self::assertSame([200, 'PK'], [$status, substr($zip, 0, 2)]);
        self::assertSame(IMAGETYPE_PNG, getimagesizefromstring($this->send('strips.php?action=download&only=picture&id=' . $design['id'])[2])[2] ?? null);

        $file = $this->root . '/design.zip';
        file_put_contents($file, $zip);
        [$status, $answer, $body] = $this->post('package', ['template' => new \CURLFile($file, 'application/zip', '../a.php')]);
        self::assertSame(200, $status, $body);
        self::assertStringNotContainsString($this->root, $body);
        ['data' => $data, 'existing' => $existing] = $answer['package'];
        self::assertSame([200, true], [$this->post('preview', ['data' => $data])[0], $existing['enabled']]);
        [$status, $answer] = $this->post('save', ['data' => $data, 'token' => $existing['token']]);
        self::assertSame([200, false], [$status, $answer['design']['enabled']]);
        self::assertSame(200, $this->post('propose', ['id' => $design['id'], 'picture' => $picture['name']])[0]);

        file_put_contents($file, substr($zip, 0, 500));
        self::assertRefused(422, 'package_damaged', $this->post('package', ['template' => new \CURLFile($file)]));
        $other = new \ZipArchive();
        $other->open($file, \ZipArchive::OVERWRITE);
        $other->addFromString('evil.php', '<?php');
        $other->close();
        $refused = $this->post('package', ['template' => new \CURLFile($file)]);
        self::assertRefused(422, 'package_extra_file', $refused);
        self::assertSame('evil.php', $refused[1]['detail']);
        file_put_contents($file, str_repeat('x', 1100000));
        self::assertRefused(413, 'upload_limit', $this->post('package', ['template' => new \CURLFile($file)]));
        file_put_contents($file, str_repeat('x', 2200000));
        self::assertTooLargeForPhp($this->post('package', ['template' => new \CURLFile($file)]));
        self::assertRefused(400, 'upload_failed', $this->post('package'));
    }

    public function testPrintAlignment(): void
    {
        $url = 'printAlignment.php';
        self::assertRefused(401, 'login', $this->send($url));
        $this->send('test-login');
        self::assertRefused(403, 'csrf', $this->send($url, ['action' => 'save', 'offsetX' => '5']));
        self::assertRefused(405, 'method', $this->send($url, null, 'PUT'));
        $post = fn (array $fields): array => $this->send($url, $fields + ['csrf' => $this->csrf]);

        [$status, $answer] = $this->send($url);
        self::assertSame(200, $status);
        self::assertEquals(['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 100, 'edgeFill' => true, 'pageSize' => 'paper'], $answer['values']);
        self::assertSame($answer['defaults'], $answer['values']);
        $size = getimagesizefromstring($this->send($url . '?action=sheet')[2]);
        self::assertSame([1200, 1800, IMAGETYPE_PNG], array_slice((array) $size, 0, 3));

        [$status, $answer] = $post(['action' => 'measure', 'left' => '1.5', 'right' => '2.5', 'top' => '1', 'bottom' => '2']);
        self::assertSame(200, $status);
        self::assertEquals(['offsetX' => -6, 'offsetY' => -6, 'bleedScale' => 96], $answer['values']);
        self::assertRefused(422, 'invalid', $post(['action' => 'measure', 'left' => 'a', 'right' => '0', 'top' => '0', 'bottom' => '0']));
        self::assertRefused(422, 'invalid', $post(['action' => 'measure', 'left' => '1']));
        self::assertRefused(422, 'too_far', $post(['action' => 'measure', 'left' => '8', 'right' => '8', 'top' => '0', 'bottom' => '0']));
        self::assertRefused(422, 'white_border', $post(['action' => 'measure', 'whiteBorder' => '1']));

        self::assertRefused(422, 'too_far', $post(['action' => 'save', 'offsetX' => '61']));
        self::assertRefused(422, 'too_far', $post(['action' => 'save', 'bleedScale' => '93']));
        self::assertRefused(422, 'invalid', $post(['action' => 'save', 'pageSize' => 'a4']));
        self::assertSame(200, $post(['action' => 'save', 'offsetX' => '-6', 'bleedScale' => '96.6'])[0]);
        self::assertSame(200, $post(['action' => 'save', 'edgeFill' => '0'])[0]);
        self::assertEquals(['offsetX' => -6, 'offsetY' => 0, 'bleedScale' => 96.6, 'edgeFill' => false, 'pageSize' => 'paper'], $this->send($url)[1]['values']);
        self::assertSame(200, $post(['action' => 'reset'])[0]);
        [, $answer] = $this->send($url);
        self::assertSame($answer['defaults'], $answer['values']);
        self::assertRefused(400, 'request', $post(['action' => 'x']));
    }
}
