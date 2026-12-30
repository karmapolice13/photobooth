<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Utility\DesignPackage;
use Photobooth\Utility\MotionUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests to api/screens.php, like the Booth Screens page.
 */
final class BoothScreensEndpointTest extends TestCase
{
    private string $root;
    private string $baseUrl;
    private string $cookie = '';
    private string $csrf = '';
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $repository = dirname(__DIR__, 3);
        $this->root = sys_get_temp_dir() . '/pb-screens-' . bin2hex(random_bytes(5));
        $files = new Filesystem();
        $files->mkdir([$this->root . '/config', $this->root . '/private', $this->root . '/resources/lang', $this->root . '/resources/css']);
        $files->copy($repository . '/package.json', $this->root . '/package.json');
        $files->copy($repository . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
        $files->mirror($repository . '/resources/strips/christmas-a', $this->root . '/resources/strips/christmas-a');
        foreach (['christmas-b', 'summer-c'] as $look) {
            $files->dumpFile($this->root . '/resources/css/season-' . $look . '.css', '');
        }
        $files->dumpFile($this->root . '/resources/css/season-own.css', '/* own */');
        $config = ['login' => ['enabled' => true, 'username' => 'a', 'password' => 'x'], 'ui' => ['skip_welcome' => true], 'dev' => ['loglevel' => 0]];
        $files->dumpFile($this->root . '/config/my.config.inc.php', '<?php return ' . var_export($config, true) . ';');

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
            [PHP_BINARY, '-d', 'opcache.enable=0', '-S', $address, $router],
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
                [$this->cookie, $this->csrf] = [$cookie[0], $token[1]];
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
        (new Filesystem())->remove($this->root);
    }

    /**
     * @param array<string, string|\CURLFile>|null $fields Null for a GET request
     * @return array{int, array<string, mixed>} Status and JSON
     */
    private function send(string $url, ?array $fields = null): array
    {
        $handle = curl_init($this->baseUrl . $url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie, 'Expect:'],
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($fields !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, array_any($fields, static fn (mixed $field): bool => $field instanceof \CURLFile) ? $fields : http_build_query($fields));
        }
        $body = (string) curl_exec($handle);

        return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (array) json_decode($body, true)];
    }

    /** @return array{int, array<string, mixed>} */
    private function choose(string $name, string $value, ?string $csrf = null): array
    {
        return $this->send('screens.php', ['name' => $name, 'value' => $value, 'csrf' => $csrf ?? $this->csrf]);
    }

    /** @return array<string, mixed> */
    private function readConfig(): array
    {
        return require $this->root . '/config/my.config.inc.php';
    }

    public function testOnlyTheAdminChoosesAndTheChoiceStays(): void
    {
        $before = $this->readConfig();
        self::assertSame([401, 'login'], [$this->send('screens.php')[0], $this->send('screens.php')[1]['reason']]);
        self::assertSame(401, $this->choose('season', 'summer-c')[0]);
        $this->send('test-login');
        self::assertSame([403, 'csrf'], [$this->choose('season', 'summer-c', 'wrong')[0], $this->choose('season', 'summer-c', 'wrong')[1]['reason']]);
        foreach ([['season', 'easter-a'], ['season_christmas', 'summer-a'], ['season_christmas', 'off'], ['season_easter', 'christmas-a'], ['animations', 'true'], ['style', 'classic']] as [$name, $value]) {
            self::assertSame(400, $this->choose($name, $value)[0], $name . ' ' . $value);
        }
        self::assertSame($before, $this->readConfig());

        [$status, $state] = $this->send('screens.php');
        self::assertSame([200, 'off', 'off', false], [$status, $state['season'], $state['today'], $state['isCameraBehind']]);
        self::assertSame(['christmas' => [['from' => '11-16', 'to' => '01-06']]], $state['dates']);

        [$status, $state] = $this->choose('season', 'summer-c');
        self::assertSame([200, 'summer-c', 'summer-c'], [$status, $state['season'], $state['today']]);
        [$status, $state] = $this->choose('season_christmas', 'christmas-b');
        self::assertSame([200, 'summer-c', 'christmas-b'], [$status, $state['season'], $state['looks']['christmas']]);
        $after = $this->readConfig();
        self::assertSame([$before['login'], $before['dev'], true], [$after['login'], $after['dev'], $after['ui']['skip_welcome']]);
        self::assertSame(['summer-c', 'christmas-b'], [$after['ui']['season'], $after['ui']['season_christmas']]);

        self::assertTrue($state['animations']);
        [$status, $state] = $this->choose('animations', 'off');
        self::assertSame([200, false, 'summer-c'], [$status, $state['animations'], $state['season']]);
        self::assertFalse($this->readConfig()['ui']['animations']);

        // The animation menu: one moment, or a set for all
        self::assertSame(MotionUtility::SETS['calm'], $state['motion']);
        foreach ([['motion_start', 'spin'], ['motion_start', 'snow'], ['motion_other', 'fade'], ['motion_', 'fade'], ['motion_set', 'loud'], ['motion_set', '']] as [$name, $value]) {
            self::assertSame(400, $this->choose($name, $value)[0], $name . ' ' . $value);
        }
        [$status, $state] = $this->choose('motion_scene', 'petals');
        self::assertSame([200, ['scene' => 'petals'] + MotionUtility::SETS['calm'], false, 'summer-c'], [$status, array_replace(['scene' => ''], $state['motion']), $state['animations'], $state['season']]);
        [$status, $state] = $this->choose('motion_set', 'playful');
        self::assertSame([200, MotionUtility::SETS['playful']], [$status, $state['motion']]);
        self::assertSame('confetti', $this->readConfig()['ui']['motion_scene']);

        // The booth asks for it, without a login.
        $this->cookie = '';
        [$status, $menu] = $this->send('stripMenu.php');
        self::assertSame([200, 'summer-c', false], [$status, $menu['season']['look'], $menu['animations']]);
        self::assertSame(MotionUtility::SETS['playful'], $menu['motion']);
        self::assertStringContainsString('season-summer-c.css', $menu['season']['stylesheet']);
    }

    /**
     * @param array<string, mixed> $changes
     * @return array{int, array<string, mixed>}
     */
    private function upload(array $changes = []): array
    {
        $image = imagecreatetruecolor(1920, 1080);
        ob_start();
        imagepng($image);
        $file = $this->root . '/upload.zip';
        file_put_contents($file, DesignPackage::create('screen.json', $changes + [
            'schemaVersion' => 1,
            'id' => 'party',
            'name' => 'Party <b>',
            'season' => 'christmas',
            'colors' => ['background' => '#111111', 'text' => '#ffffff', 'button' => '#ffffff', 'buttonText' => '#111111'],
            'logo' => 'cream',
            'pictures' => ['start' => 'start.png'],
        ], ['start.png' => (string) ob_get_clean()]));

        return $this->send('screens.php', ['csrf' => $this->csrf, 'action' => 'package', 'file' => new \CURLFile($file)]);
    }

    public function testAnOwnScreenIsUploadedChosenChangedAndDeleted(): void
    {
        self::assertSame(401, $this->upload()[0]);
        self::assertSame(401, $this->send('screens.php?action=download&id=party')[0]);
        $this->send('test-login');
        self::assertSame(['invalid', 'logo'], array_values(array_intersect_key($this->upload(['logo' => 'x'])[1], ['reason' => 0, 'detail' => 0])));
        [$status, $answer] = $this->upload();
        self::assertSame(200, $status, (string) json_encode($answer));
        $save = fn (array $data, string $token = ''): array => $this->send('screens.php', ['csrf' => $this->csrf, 'action' => 'save', 'data' => json_encode($data, JSON_THROW_ON_ERROR), 'token' => $token]);
        $data = $answer['package']['data'];
        [$status, $state] = $save($data);
        self::assertSame([200, 'party', 'off', 'Party <b>'], [$status, $state['saved'], $state['season'], $state['own'][0]['name']]);

        self::assertSame(400, $this->choose('season', 'own:other')[0]);
        self::assertSame(400, $this->choose('season_summer', 'own:party')[0]);
        self::assertSame(400, $this->choose('animations', 'own:party')[0]);
        self::assertSame([200, 'own:party'], [$this->choose('season_christmas', 'own:party')[0], $this->readConfig()['ui']['season_christmas']]);
        [$status, $state] = $this->choose('season', 'own:party');
        self::assertSame([200, 'own:party', 'own:party'], [$status, $state['season'], $state['today']]);

        // The booth asks for it, without a login.
        $look = $this->send('stripMenu.php')[1]['season'];
        $token = $state['own'][0]['token'];
        self::assertSame('own:party:' . $token, $look['look']);
        self::assertStringEndsWith('api/screenStyle.php?look=own%3Aparty%3A' . $token, $look['stylesheet']);
        self::assertSame(200, $this->send('screenStyle.php?look=' . $look['look'])[0]);
        self::assertSame(404, $this->send('screenStyle.php?look=own:party:' . strrev($token))[0]);
        self::assertSame(404, $this->send('screenStyle.php?look[]=x')[0]);

        // With another season, it leaves its place there.
        self::assertSame(409, $save(['season' => 'summer'] + $data, 'old')[0]);
        [$status, $state] = $save(['season' => 'summer'] + $data, $token);
        self::assertSame([200, 'christmas-a', 'own:party'], [$status, $state['looks']['christmas'], $state['season']]);
        $token = $state['own'][0]['token'];

        // Broken files: guests see the normal screens.
        $file = $this->root . '/private/screens/party/screen.json';
        $content = (string) file_get_contents($file);
        file_put_contents($file, '{');
        self::assertNull($this->send('stripMenu.php')[1]['season']);
        file_put_contents($file, $content);

        [$status, $state] = $this->send('screens.php', ['csrf' => $this->csrf, 'action' => 'delete', 'id' => 'party', 'token' => $token]);
        self::assertSame([200, 'off', 'off', []], [$status, $state['season'], $state['today'], $state['own']]);
        self::assertSame(404, $this->send('screens.php?action=download&id=party')[0]);
        $log = (string) file_get_contents($this->root . '/data/activity/' . date('Y-m') . '.php');
        self::assertStringContainsString('"action":"screen_saved","by":"admin","design":"party"', $log);
        self::assertStringContainsString('"action":"screen_deleted","by":"admin","design":"party"', $log);
    }

    public function testTheSettingsFormKeepsTheChoice(): void
    {
        $this->send('test-login');
        $this->choose('season', 'summer-c');
        $this->choose('season_random', 'on');
        $this->choose('season_halloween', 'halloween-c');
        $this->choose('animations', 'off');
        $this->choose('motion_strip', 'develop');
        $revision = (string) hash_file('sha256', $this->root . '/config/my.config.inc.php');
        [$status, $answer] = $this->send('admin.php', [
            'type' => 'config',
            'csrf' => $this->csrf,
            'configuration_revision' => $revision,
            'ui[style]' => 'modern',
            'login[enabled]' => 'true',
            'login[username]' => 'a',
        ]);
        self::assertSame([200, 'success'], [$status, $answer['status'] ?? null], (string) json_encode($answer));
        $ui = $this->readConfig()['ui'];
        self::assertSame(['modern', 'summer-c', true, 'halloween-c', false, 'develop'], [$ui['style'], $ui['season'], $ui['season_random'], $ui['season_halloween'], $ui['animations'], $ui['motion_strip']]);
    }

    public function testARandomThemeChangesAfterAPhotoOfTheBooth(): void
    {
        foreach (['summer-a', 'summer-b'] as $look) {
            file_put_contents($this->root . '/resources/css/season-' . $look . '.css', '');
        }
        $this->send('test-login');
        self::assertSame(400, $this->choose('season_random', 'true')[0]);
        $this->choose('season', 'summer-c');
        [$status, $state] = $this->choose('season_random', 'on');
        self::assertSame([200, 'summer-c', 'summer-c'], [$status, $state['season'], $state['today']]);
        self::assertSame(['on' => true, 'theme' => 'summer', 'screens' => ['christmas' => ['christmas-b'], 'halloween' => [], 'summer' => ['summer-a', 'summer-b', 'summer-c']]], $state['random']);
        self::assertTrue($this->readConfig()['ui']['season_random']);

        $ask = function (string $query = '?waiting=1', bool $isPhone = false): string {
            $handle = curl_init($this->baseUrl . 'stripMenu.php' . $query);
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $isPhone ? ['X-Forwarded-For: 192.168.4.20'] : []]);

            return json_decode((string) curl_exec($handle), true, flags: JSON_THROW_ON_ERROR)['season']['look'];
        };
        $takePhoto = function (bool $isPhone = false): void {
            $image = imagecreatetruecolor(64, 48);
            ob_start();
            imagejpeg($image);
            $handle = curl_init($this->baseUrl . 'capture.php');
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie, ...($isPhone ? ['X-Forwarded-For: 192.168.4.20'] : [])],
                CURLOPT_POSTFIELDS => http_build_query(['csrf' => $this->csrf, 'style' => 'photo', 'canvasimg' => 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean())]),
            ]);
            self::assertSame('image', json_decode((string) curl_exec($handle), true)['success'] ?? null);
        };
        $config = $this->readConfig();
        $config['preview'] = ['mode' => 'device_cam', 'camTakesPic' => true] + ($config['preview'] ?? []);
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php return ' . var_export($config, true) . ';');

        self::assertSame(['summer-c', 'summer-c'], [$ask(), $ask()]);
        $takePhoto(true);
        self::assertSame('summer-c', $ask());
        $takePhoto();
        self::assertSame(['summer-c', 'summer-c'], [$ask(''), $ask('?waiting=1', true)], 'Only the start page of the booth moves it, while it waits.');
        $second = $ask();
        self::assertNotSame('summer-c', $second);
        self::assertSame([$second, $second], [$ask(), $this->send('screens.php')[1]['today']]);
        $takePhoto();
        $third = $ask();
        self::assertSame(['summer-a', 'summer-b'], array_values(array_intersect(['summer-a', 'summer-b'], [$second, $third])));

        // The chosen screen is still there.
        [, $state] = $this->choose('season_random', 'off');
        self::assertSame(['summer-c', 'summer-c', false], [$state['season'], $state['today'], $state['random']['on']]);
        self::assertSame('summer-c', $ask());
    }

    public function testTheStartPageSwitchesAreTheSettings(): void
    {
        self::assertSame(401, $this->choose('start_lock', 'off')[0]);
        $this->send('test-login');
        foreach ([['start_video', 'on'], ['start_', 'on'], ['start_lock', 'true'], ['start_lock', '']] as [$name, $value]) {
            self::assertSame(400, $this->choose($name, $value)[0], $name . ' ' . $value);
        }
        [, $state] = $this->send('screens.php');
        self::assertTrue($state['start']['switches']['lock']);
        self::assertFalse($state['start']['switches']['camera']);

        foreach (['photo' => 'on', 'gallery' => 'off', 'lock' => 'off', 'camera' => 'on', 'strip' => 'off'] as $switch => $value) {
            [$status, $state] = $this->choose('start_' . $switch, $value);
            self::assertSame([200, $value === 'on'], [$status, $state['start']['switches'][$switch]], $switch);
        }
        $saved = $this->readConfig();
        self::assertSame(
            [true, false, false, true, false],
            [$saved['picture']['enabled'] ?? true, $saved['gallery']['enabled'], $saved['ui']['start_lock'], $saved['preview']['asBackground'], $saved['collage']['enabled']]
        );
        self::assertCount(1, $state['start']['buttons']);

        // One of the two stays on, here and in the settings form.
        [$status, $state] = $this->choose('start_photo', 'off');
        self::assertSame([422, 'start_empty'], [$status, $state['reason']]);
        self::assertSame($saved, $this->readConfig());
        [$status, $answer] = $this->send('admin.php', [
            'type' => 'config',
            'csrf' => $this->csrf,
            'configuration_revision' => (string) hash_file('sha256', $this->root . '/config/my.config.inc.php'),
            'login[enabled]' => 'true',
            'login[username]' => 'a',
            'picture[enabled]' => 'false',
            'collage[enabled]' => 'false',
        ]);
        self::assertSame(422, $status, (string) json_encode($answer));
        self::assertSame($saved, $this->readConfig());

        self::assertSame([200, true], [$this->choose('start_strip', 'on')[0], $this->readConfig()['collage']['enabled'] ?? true]);
        $this->cookie = '';
        // Followed by the version of the get ready page
        self::assertStringStartsWith('strip photo ', $this->send('stripMenu.php')[1]['start']);
    }
}
