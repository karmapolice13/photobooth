<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests while an event runs: from the Events page, from guests, and from every page that saves settings.
 */
final class EventRequestsTest extends TestCase
{
    private const NAME = 'Annabell & Ben';

    private string $folder;
    private string $root;
    private string $baseUrl;
    private string $cookie = '';
    private string $csrf = '';
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $repository = dirname(__DIR__, 3);
        $this->folder = sys_get_temp_dir() . '/pb-events-' . bin2hex(random_bytes(5));
        $this->root = $this->folder . '/web';
        $files = new Filesystem();
        $files->mkdir(array_map(fn (string $folder): string => $this->root . '/' . $folder, ['config', 'data/images', 'data/tmp', 'private/images', 'var/run', 'admin']));
        $files->copy($repository . '/package.json', $this->root . '/package.json');
        $files->copy($repository . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
        $files->mirror($repository . '/resources/fonts', $this->root . '/resources/fonts');
        // Pages of the admin panel are loaded from the root of the booth.
        $files->mirror($repository . '/admin', $this->root . '/admin');
        foreach (['test-3', 'test-4'] as $design) {
            $files->mirror(dirname(__DIR__, 2) . '/fixtures/strips/' . $design, $this->root . '/private/strips/' . $design);
        }
        $files->copy($repository . '/template/collage/community/1x4-02.json', $this->root . '/private/collage/1x4-02.json');
        imagejpeg(imagecreatetruecolor(600, 400), $this->root . '/source.jpg');
        $files->copy($this->root . '/source.jpg', $this->root . '/private/images/demo/a.jpg');
        $this->configure([]);

        $router = $this->root . '/router.php';
        file_put_contents($router, sprintf(
            <<<'PHP'
                <?php
                require_once %1$s . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = %2$s . '/';
                if ($_SERVER['REQUEST_URI'] === '/api/test-login') {
                    require %1$s . '/lib/boot.php';
                    $_SESSION['auth'] = true;
                    echo json_encode(['token' => $_SESSION['csrf']]);
                    exit();
                }
                $path = %1$s . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
                chdir(dirname($path));
                require $path;
                PHP,
            var_export($repository, true),
            var_export($this->root, true)
        ));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->baseUrl = 'http://' . $address . '/';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $server = proc_open(
            // Tests change the settings, and OPcache would keep the old ones for two seconds.
            [PHP_BINARY, '-d', 'opcache.enable=0', '-S', $address, $router],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes,
            $repository
        );
        self::assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 100 && $this->csrf === ''; $i++) {
            usleep(50000);
            $this->logIn();
        }
        self::assertNotSame('', $this->csrf, 'The server did not start.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        (new Filesystem())->remove($this->folder);
    }

    private function logIn(): void
    {
        $handle = curl_init($this->baseUrl . 'api/test-login');
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
        $response = (string) curl_exec($handle);
        if (preg_match('/PHPSESSID=[^;]+/', $response, $cookie) === 1 && preg_match('/"token":"(\w+)"/', $response, $token) === 1) {
            $this->cookie = $cookie[0];
            $this->csrf = $token[1];
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configure(array $config): void
    {
        $config = array_replace_recursive([
            'login' => ['enabled' => true, 'username' => 'a', 'password' => password_hash('x', PASSWORD_DEFAULT), 'staff_panel' => true, 'staff_pin' => password_hash('2468', PASSWORD_DEFAULT)],
            'ui' => ['skip_welcome' => true, 'season' => 'halloween-b'],
            'dev' => ['loglevel' => 2],
            'preview' => ['mode' => 'none', 'camTakesPic' => false],
            'picture' => ['keep_original' => false, 'take_frame' => false],
            'collage' => ['layout' => '1x4-02'],
            'print' => ['method' => 'browser', 'max_multi' => 5, 'limit' => 7, 'session_limit' => 5],
            'commands' => ['take_picture' => (PHP_OS_FAMILY === 'Windows' ? 'copy ' : 'cp ') . $this->root . '/source.jpg %s'],
        ], $config);
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php return ' . var_export($config, true) . ';');
    }

    /**
     * @param array<string, mixed>|null $data Null for GET
     * @return array{int, array<string, mixed>, string}
     */
    private function send(string $path, ?array $data = null): array
    {
        $handle = curl_init($this->baseUrl . $path);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie], CURLOPT_TIMEOUT => 60]);
        if ($data !== null) {
            $data += ['csrf' => $this->csrf];
            $hasFile = array_filter($data, static fn (mixed $value): bool => $value instanceof \CURLFile) !== [];
            curl_setopt($handle, CURLOPT_POSTFIELDS, $hasFile ? $data : http_build_query($data));
        }
        $content = (string) curl_exec($handle);

        return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (array) json_decode($content, true), $content];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{int, array<string, mixed>, string}
     */
    private function act(string $action, array $data = []): array
    {
        return $this->send('api/events.php', ['action' => $action] + $data);
    }

    private function create(array $changes = []): string
    {
        $data = $changes + [
            'name' => self::NAME, 'kind' => 'wedding', 'date' => date('Y-m-d'), 'designs' => ['test-3', 'test-4'], 'screen' => 'christmas-b',
            'animations' => ['start' => 'none'], 'print_limit' => 40, 'guest_limit' => 3, 'download' => false, 'host_line' => 'Welcome!',
            'start_page' => ['strip' => true, 'photo' => false, 'gallery' => true, 'lock' => false],
        ];
        [$status, $answer, $content] = $this->act('save', ['data' => json_encode($data)]);
        self::assertSame(200, $status, $content);

        return $answer['saved'];
    }

    private function start(array $changes = []): string
    {
        $id = $this->create($changes);
        [$status, $answer, $content] = $this->act('start', ['id' => $id, 'confirmed' => '1']);
        self::assertSame(200, $status, $content);
        self::assertSame($id, $answer['running']['id']);

        return $id;
    }

    private function endVisit(): void
    {
        foreach (['var/captures', 'data/printed.csv', ...array_map(fn (string $path): string => substr($path, strlen($this->root) + 1), glob($this->root . '/data/counts/*/printed.csv') ?: [])] as $path) {
            if (file_exists($this->root . '/' . $path)) {
                touch($this->root . '/' . $path, time() - 600);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readConfig(): array
    {
        return include $this->root . '/config/my.config.inc.php';
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>|null}>
     */
    public static function savingRequests(): iterable
    {
        yield 'look' => ['api/screens.php', ['name' => 'season', 'value' => 'summer-a']];
        yield 'all animations' => ['api/screens.php', ['name' => 'motion_set', 'value' => 'playful']];
        yield 'one animation' => ['api/screens.php', ['name' => 'motion_start', 'value' => 'zoom']];
        yield 'strip on start page' => ['api/screens.php', ['name' => 'start_strip', 'value' => 'off']];
        yield 'photo on start page' => ['api/screens.php', ['name' => 'start_photo', 'value' => 'off']];
        yield 'gallery on start page' => ['api/screens.php', ['name' => 'start_gallery', 'value' => 'off']];
        yield 'lock on start page' => ['api/screens.php', ['name' => 'start_lock', 'value' => 'off']];
        yield 'moving picture' => ['api/downloadStorage.php', ['action' => 'gif', 'enabled' => '0']];
        yield 'print alignment' => ['api/printAlignment.php', ['action' => 'save', 'offsetX' => '9']];
        yield 'photo cleanup' => ['api/cleanup.php', ['action' => 'on', 'days' => '40', 'asked' => '0']];
        yield 'settings' => ['api/admin.php', [
            'type' => 'config', 'ui' => ['branding' => 'Shop'], 'print' => ['limit' => '8', 'session_limit' => '5'],
            'collage' => ['enabled' => 'true'], 'picture' => ['enabled' => 'true'], 'database' => ['enabled' => 'true', 'file' => 'db'],
        ]];
        yield 'camera with go2rtc' => ['admin/captureconfig.php', []];
        yield 'camera with wget' => ['admin/wgetcaptureconfig.php', []];
        yield 'collage generator' => ['admin/generator/index.php', ['new-configuration' => '{"width": 1800, "height": 1200, "layout": [["0", "0", "10", "10", "0"], ["20", "0", "10", "10", "0"]]}']];
        yield 'text on photos' => ['test/photo.php', [
            'position_action' => 'save', 'target' => 'photo', 'locationx' => '11', 'locationy' => '12', 'font_size' => '13', 'linespace' => '14',
            'rotation' => '0', 'line1' => 'Shop', 'line2' => '', 'line3' => '',
        ]];
    }

    /**
     * Saves the same once without and once with an event. The file must be the same, and it must have changed.
     *
     * @param array<string, mixed> $data
     */
    #[DataProvider('savingRequests')]
    public function testSavingWhileAnEventRunsWritesOnlyTheShop(string $path, array $data): void
    {
        if ($path === 'admin/generator/index.php') {
            $this->configure(['collage' => ['layout' => 'collage']]);
            file_put_contents($this->root . '/private/collage.json', '[]');
        }
        $file = $this->root . '/config/my.config.inc.php';
        $before = (string) file_get_contents($file);
        $revision = ['configuration_revision' => hash('sha256', $before)];
        [, , $content] = $this->send($path, $data + $revision);
        $expected = $this->readConfig();
        self::assertNotSame($before, file_get_contents($file), 'It saves: ' . substr($content, 0, 600));

        file_put_contents($file, $before);
        (new Filesystem())->remove($this->root . '/var/cleanup.php');
        $id = $this->start();
        self::assertSame($before, file_get_contents($file), 'The start changes nothing');
        [, , $content] = $this->send($path, $data + $revision);

        self::assertNotSame($before, file_get_contents($file), 'It also saves now: ' . substr($content, 0, 600));
        self::assertSame($expected, $this->readConfig());
        self::assertStringNotContainsString($id, (string) file_get_contents($file));
        $this->act('end');
        self::assertSame($expected, $this->readConfig());
    }

    /**
     * Another website can open a page or send a form, but it does not know the token.
     *
     * @param array<string, mixed> $data
     */
    #[DataProvider('savingRequests')]
    public function testARequestFromAnotherWebsiteSavesNothing(string $path, array $data): void
    {
        $file = $this->root . '/config/my.config.inc.php';
        $list = $this->root . '/private/collage.json';
        if (!is_dir(dirname($list))) {
            mkdir(dirname($list), 0777, true);
        }
        file_put_contents($list, '[]');
        $before = (string) file_get_contents($file);
        $data += ['configuration_revision' => hash('sha256', $before)];

        self::assertSame(403, $this->send($path, ['csrf' => 'wrong'] + $data)[0]);
        self::assertSame(403, $this->send($path, ['csrf' => ''] + $data)[0]);
        $this->send($path . '?' . http_build_query($data));

        self::assertSame($before, file_get_contents($file));
        self::assertSame('[]', file_get_contents($list));
    }

    public function testThePhotoListIsOnlyRebuiltWithTheToken(): void
    {
        self::assertSame(403, $this->send('api/rebuildImageDB.php')[0]);
        self::assertSame('"success"', $this->send('api/rebuildImageDB.php?csrf=' . $this->csrf)[2]);
    }

    public function testRaisingThePrintLimitChangesTheEvent(): void
    {
        $before = file_get_contents($this->root . '/config/my.config.inc.php');
        $id = $this->start();

        self::assertSame('success', $this->send('api/printLimit.php?increaseCount=5')[1]['status']);

        self::assertSame($before, file_get_contents($this->root . '/config/my.config.inc.php'));
        self::assertSame(45, $this->send('api/events.php')[1]['events'][0]['print_limit']);
        $this->act('end');
        self::assertSame('success', $this->send('api/printLimit.php?increaseCount=5')[1]['status']);
        self::assertSame(12, $this->readConfig()['print']['limit']);
        self::assertSame([$id, 45], [$this->send('api/events.php')[1]['events'][0]['id'], $this->send('api/events.php')[1]['events'][0]['print_limit']]);
    }

    public function testOnlyTheBoothRaisesThePrintLimit(): void
    {
        $file = $this->root . '/config/my.config.inc.php';
        $before = file_get_contents($file);
        $handle = curl_init($this->baseUrl . 'api/printLimit.php?increaseCount=5');
        // As a proxy on the booth sends it for a phone
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['X-Forwarded-For: 192.168.1.20'], CURLOPT_TIMEOUT => 60]);
        curl_exec($handle);

        self::assertSame(403, curl_getinfo($handle, CURLINFO_RESPONSE_CODE));
        self::assertSame($before, file_get_contents($file));
    }

    public function testTheListOfTheShopCannotHaveTheNameOfAnEvent(): void
    {
        $file = $this->root . '/config/my.config.inc.php';
        $before = file_get_contents($file);
        [$status, $answer] = $this->send('api/admin.php', [
            'type' => 'config', 'configuration_revision' => hash('sha256', (string) $before), 'collage' => ['enabled' => 'true'], 'picture' => ['enabled' => 'true'],
            'database' => ['file' => 'Event-0123abcd'],
        ]);

        self::assertSame([422, 'database[file]'], [$status, $answer['setting']]);
        self::assertSame($before, file_get_contents($file));
    }

    public function testGuestsSeeTheFoldersOfTheEventDesigns(): void
    {
        $strips = $this->root . '/private/strips/';
        $data = json_decode((string) file_get_contents($strips . 'test-3/strip.json'), true);
        file_put_contents($strips . 'test-3/strip.json', json_encode(['enabled' => false] + $data));
        file_put_contents($strips . 'folders.json', json_encode(['folders' => [
            ['id' => '0a1b2c3d', 'name' => 'Weddings', 'designs' => ['test-3']],
            ['id' => '0a1b2c3e', 'name' => 'Shop', 'designs' => []],
        ]]));
        self::assertSame([], $this->send('api/stripMenu.php')[1]['folders'], 'The shop does not offer the design.');
        $this->start();
        $menu = $this->send('api/stripMenu.php')[1];
        self::assertSame([['id' => '0a1b2c3d', 'name' => 'Weddings']], $menu['folders']);
        self::assertSame('0a1b2c3d', array_column($menu['designs'], 'folder', 'id')['test-3']);
    }

    public function testAStripOfAnEventGoesThroughTheWholeBooth(): void
    {
        $single = $this->send('api/capture.php', ['style' => 'photo'])[1]['file'];
        [, $answer, $content] = $this->send('api/applyEffects.php', ['file' => $single, 'style' => 'photo', 'filter' => 'plain']);
        self::assertSame($single, $answer['file'] ?? null, $content);
        self::assertSame('ok', $this->send('api/print.php?' . http_build_query(['filename' => $single, 'copies' => 2, 'csrf' => $this->csrf]))[1]['status']);
        $this->endVisit();
        $shopVersion = $this->send('api/stripMenu.php')[1]['start'];
        $id = $this->start();
        $menu = $this->send('api/stripMenu.php')[1];
        self::assertNotSame($shopVersion, $menu['start']);
        self::assertStringContainsString('test-3', (string) json_encode($menu['designs']));

        $file = '';
        foreach ([0, 1, 1, 2] as $number) {
            [, $answer, $content] = $this->send('api/capture.php', ['style' => 'collage', 'file' => $file, 'collageNumber' => $number, 'collageLimit' => 3, 'stripDesign' => 'test-3']);
            self::assertTrue($file === '' || $file === ($answer['file'] ?? ''), $content);
            $file = $answer['file'] ?? '';
        }
        self::assertStringStartsWith('event-' . $id . '_', $file);
        self::assertSame($file, $this->send('api/unfinishedStrip.php', ['action' => 'status'])[1]['strip']['file'] ?? null);
        [$status, $answer] = $this->act('end');
        self::assertSame([409, 'visit'], [$status, $answer['reason']]);
        self::assertGreaterThan(60, $answer['data']['seconds']);

        self::assertSame($file, $this->send('api/applyEffects.php', ['file' => $file, 'style' => 'collage', 'filter' => 'plain', 'stripDesign' => 'test-3'])[1]['file'] ?? null);
        $print = $this->send('api/print.php?' . http_build_query(['filename' => $file, 'copies' => 2, 'csrf' => $this->csrf]))[1];
        self::assertSame(['ok', 2, 1], [$print['status'], $print['count'], $print['remaining']]);

        self::assertSame([$file], json_decode((string) file_get_contents($this->root . '/data/event-' . $id . '.txt'), true));
        self::assertSame([$single], json_decode((string) file_get_contents($this->root . '/data/db.txt'), true));
        $summary = $this->act('summary', ['id' => $id])[1]['summary'];
        self::assertSame([1, 2, 1, ['strips' => 1, 'photos' => 3]], [$summary['strips'], $summary['sheets'], $summary['retakes'], $summary['photos']]);
        self::assertSame([$file], $this->act('photos', ['id' => $id])[1]['photos']['strips']);
        $staff = $this->send('api/staff.php', ['action' => 'unlock', 'pin' => '2468'])[1];
        self::assertSame(['state', 'free'], array_keys($staff['disk'] ?? []));
        self::assertSame([[$file], self::NAME, null], [array_column($staff['photos'], 'name'), $staff['event']['name'], $staff['event_problem']]);
        self::assertSame(1, $this->send('api/summary.php')[1]['totals']['strips'], 'The daily summary goes on');

        // A guest deletes the strip after the event ended.
        $this->endVisit();
        self::assertSame(200, $this->act('end')[0]);
        self::assertSame($shopVersion, $this->send('api/stripMenu.php')[1]['start']);
        self::assertSame([$single], array_column($this->send('api/staff.php', ['action' => 'status'])[1]['photos'], 'name'));
        self::assertTrue($this->send('api/deletePhoto.php', ['file' => $file])[1]['success']);
        self::assertStringNotContainsString($file, (string) @file_get_contents($this->root . '/data/event-' . $id . '.txt'));
        self::assertSame([$single], json_decode((string) file_get_contents($this->root . '/data/db.txt'), true));
        self::assertSame(1, $this->act('summary', ['id' => $id])[1]['summary']['strips'], 'The counts stay');

        foreach ([...(glob($this->root . '/var/log/*') ?: []), ...(glob($this->root . '/data/counts/*.php') ?: []), ...(glob($this->root . '/data/activity/*.php') ?: [])] as $log) {
            self::assertStringNotContainsString('Annabell', (string) file_get_contents($log), $log);
        }
    }

    public function testSelfiesBelongToTheRunningEvent(): void
    {
        $this->configure(['ui' => ['selfie_mode' => true]]);
        $id = $this->start();

        [, $answer, $content] = $this->send('api/selfie.php', ['images[0]' => new \CURLFile($this->root . '/source.jpg', 'image/jpeg', 'image.jpg')]);

        self::assertTrue($answer['success'] ?? false, $content);
        $photos = $this->act('photos', ['id' => $id])[1]['photos']['photos'];
        self::assertCount(1, $photos);
        self::assertSame($photos, json_decode((string) file_get_contents($this->root . '/data/event-' . $id . '.txt'), true));
        self::assertFileDoesNotExist($this->root . '/data/db.txt');
    }

    public function testGuestsNeverGetTheNamesOfTheHosts(): void
    {
        $this->start();

        foreach (['api/settings.php', 'api/stripMenu.php', 'api/unfinishedStrip.php', 'api/printDB.php?action=getPrintCount&csrf=' . $this->csrf] as $path) {
            self::assertStringNotContainsString('Annabell', $this->send($path)[2], $path);
        }
        $locked = $this->send('api/staff.php', ['action' => 'status']);
        self::assertSame(403, $locked[0]);
        self::assertStringNotContainsString('Annabell', $locked[2]);
        self::assertArrayNotHasKey('disk', $locked[1]);
    }

    public function testResetOfTheShopLeavesTheEvent(): void
    {
        $id = $this->start();
        $photo = 'event-' . $id . '_' . md5('a') . '.jpg';
        foreach (['images/' . $photo, 'thumbs/' . $photo, 'tmp/' . $photo, 'images/' . md5('b') . '.jpg'] as $file) {
            (new Filesystem())->copy($this->root . '/source.jpg', $this->root . '/data/' . $file);
        }
        self::assertStringContainsString('success', $this->send('api/rebuildImageDB.php?csrf=' . $this->csrf)[2]);
        self::assertSame([$photo], json_decode((string) file_get_contents($this->root . '/data/event-' . $id . '.txt'), true));
        self::assertSame([md5('b') . '.jpg'], json_decode((string) file_get_contents($this->root . '/data/db.txt'), true));

        self::assertSame('success', $this->send('api/admin.php', ['type' => 'reset', 'reset' => ['remove_media' => 'true', 'remove_print_db' => 'true']])[1]['status']);

        self::assertFileDoesNotExist($this->root . '/data/db.txt');
        self::assertFileDoesNotExist($this->root . '/data/images/' . md5('b') . '.jpg');
        foreach (['images', 'thumbs', 'tmp'] as $folder) {
            self::assertFileExists($this->root . '/data/' . $folder . '/' . $photo);
        }
        self::assertFileExists($this->root . '/data/event-' . $id . '.txt');
    }

    public function testErrorsHaveAReasonForThePage(): void
    {
        [$status, $answer] = $this->act('save', ['data' => json_encode(['name' => ''])]);
        self::assertSame([422, 'invalid', 'name'], [$status, $answer['reason'], $answer['field']]);
        self::assertSame([400, 'request'], array_slice($this->pick($this->act('save', ['data' => '{'])), 0, 2));
        self::assertSame([400, 'request'], $this->pick($this->act('rememberCopy')));
        self::assertSame([404, 'not_found'], $this->pick($this->act('start', ['id' => '00000000'])));

        $id = $this->create(['date' => '2020-01-01']);
        [$status, $answer] = $this->act('start', ['id' => $id]);
        self::assertSame([409, 'confirm', [['reason' => 'date', 'field' => 'date', 'detail' => '2020-01-01']]], [$status, $answer['reason'], $answer['data']['problems']]);
        self::assertSame($answer['data']['problems'], $this->act('problems', ['id' => $id])[1]['problems']);
        self::assertSame([409, 'stale'], $this->pick($this->act('save', ['id' => $id, 'token' => 'x', 'data' => json_encode(['name' => 'A', 'kind' => 'other', 'date' => '2027-01-01', 'designs' => ['test-3']])])));
        [, , $content] = $this->send('api/events.php');
        self::assertStringContainsString('"animations":{', $content);
        self::assertStringNotContainsString('"animations":[', $content);

        $copy = $this->act('copy', ['id' => $id])[1]['saved'];
        self::assertCount(2, $this->send('api/events.php')[1]['events']);
        self::assertSame(200, $this->act('delete', ['id' => $copy])[0]);
        self::assertCount(1, $this->send('api/events.php')[1]['events']);
        $this->act('start', ['id' => $id, 'confirmed' => '1']);
        $this->act('end');
        $actions = array_map(static fn (string $line): string => (string) (json_decode($line, true)['action'] ?? ''), array_slice(file($this->root . '/data/activity/' . date('Y-m') . '.php') ?: [], 1));
        self::assertSame(['event_created', 'event_created', 'event_deleted', 'event_started', 'event_ended'], $actions, 'Refused requests are not in the log');
    }

    public function testOnlyTheAdminGetsIn(): void
    {
        $this->create();
        $token = $this->csrf;
        $this->csrf = 'wrong';
        self::assertSame([403, 'csrf'], $this->pick($this->act('end')));
        $this->csrf = $token;
        $this->configure(['login' => ['enabled' => false]]);
        self::assertSame([403, 'login_off'], $this->pick($this->send('api/events.php')));
        $this->configure([]);
        $this->cookie = 'PHPSESSID=' . str_repeat('a', 26);
        [$status, $answer, $content] = $this->send('api/events.php');
        self::assertSame([401, 'login'], [$status, $answer['reason']]);
        self::assertStringNotContainsString('Annabell', $content);
        self::assertSame([401, 'login'], $this->pick($this->act('end')));
    }

    /**
     * @param array{int, array<string, mixed>, string} $answer
     * @return array{int, string}
     */
    private function pick(array $answer): array
    {
        return [$answer[0], (string) ($answer[1]['reason'] ?? '')];
    }
}
