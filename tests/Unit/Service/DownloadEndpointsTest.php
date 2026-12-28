<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Tests\Unit\Utility\AnimatedGifTest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests to the booth: setup by the owner, a strip by a guest, and the upload in the background.
 */
final class DownloadEndpointsTest extends TestCase
{
    private const SETTINGS = [
        'action' => 'save',
        'account' => 'abcdefabcdefabcdefabcdefabcdefab',
        'bucket' => 'strips',
        'key_id' => '0123456789abcdef0123456789abcdef',
        'secret' => 'invented0invented0invented0invented0invented0invented0invented00',
        'days' => '7',
    ];

    private string $root;
    private string $booth;
    private string $origin;
    private string $cookie = '';
    private string $csrf = '';
    /** @var list<resource> */
    private array $servers = [];

    protected function setUp(): void
    {
        $repository = dirname(__DIR__, 3);
        $this->root = sys_get_temp_dir() . '/pb-download-api-' . bin2hex(random_bytes(5));
        foreach (['web/config', 'web/data/tmp', 'web/resources/lang', 'cloud/objects'] as $directory) {
            mkdir($this->root . '/' . $directory, 0775, true);
        }
        copy($repository . '/package.json', $this->root . '/web/package.json');
        copy($repository . '/resources/lang/en.json', $this->root . '/web/resources/lang/en.json');
        (new Filesystem())->copy($repository . '/template/collage/community/1x4-02.json', $this->root . '/web/private/collage/1x4-02.json');
        $this->configure(true);

        $this->origin = 'http://' . $this->startServer($repository . '/tests/fixtures/storage/server.php');
        $router = $this->root . '/router.php';
        // Only this router can lead the booth to another address than R2.
        file_put_contents($router, sprintf(
            <<<'PHP'
                <?php
                require_once %1$s . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = %2$s . '/web/';
                chdir(%1$s . '/api');
                if ($_SERVER['REQUEST_URI'] === '/api/test-login') {
                    require %1$s . '/lib/boot.php';
                    $_SESSION['auth'] = true;
                    exit();
                }
                $GLOBALS[\Photobooth\Service\LoggerService::class] = new \Photobooth\Service\LoggerService();
                $GLOBALS[\Photobooth\Service\DownloadService::class] = new \Photobooth\Service\DownloadService(null, %3$s);
                require %1$s . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
                PHP,
            var_export($repository, true),
            var_export($this->root, true),
            var_export($this->origin, true)
        ));
        $this->booth = 'http://' . $this->startServer($router) . '/api/';
        $answer = $this->request('csrf.php', null, true);
        self::assertSame(1, preg_match('/PHPSESSID=[^;]+/', $answer['text'], $cookie));
        self::assertSame(1, preg_match('/"token":"(\w+)"/', $answer['text'], $token));
        $this->cookie = $cookie[0] ?? '';
        $this->csrf = $token[1] ?? '';
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        (new Filesystem())->remove($this->root);
    }

    private function configure(bool $login): void
    {
        file_put_contents($this->root . '/web/config/my.config.inc.php', '<?php $config = ' . var_export([
            'preview' => ['mode' => 'none', 'camTakesPic' => false],
            'login' => ['enabled' => $login, 'username' => 'owner', 'password' => password_hash('invented', PASSWORD_BCRYPT, ['cost' => 4])],
            'dev' => ['loglevel' => 0],
            'protect' => ['index' => false],
            'picture' => ['keep_original' => false, 'take_frame' => false],
            'collage' => ['layout' => '1x4-02', 'keep_single_images' => true],
            'ftp' => ['enabled' => false],
            'qr' => ['address' => '192.168.8.10'],
        ], true) . ';');
    }

    private function startServer(string $router): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $server = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable=0', '-S', $address, $router],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes,
            null,
            ['S3_FOLDER' => $this->root . '/cloud'] + getenv()
        );
        self::assertIsResource($server);
        $this->servers[] = $server;
        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client('tcp://' . $address, $code, $message, 1);
            if ($connection !== false) {
                fclose($connection);

                return $address;
            }
            usleep(50000);
        }
        self::fail('The server did not start.');
    }

    /**
     * @param array<string, mixed>|null $data POST with the token, or null for GET
     * @return array{status: int, text: string, data: array<string, mixed>}
     */
    private function request(string $endpoint, ?array $data = null, bool $withHeaders = false): array
    {
        $handle = curl_init($this->booth . $endpoint);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => $withHeaders,
            CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie],
            CURLOPT_TIMEOUT => 30,
        ] + ($data === null ? [] : [CURLOPT_POSTFIELDS => http_build_query($data + ['csrf' => $this->csrf])]));
        $text = (string) curl_exec($handle);

        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'text' => $text, 'data' => (array) json_decode($text, true)];
    }

    private function makeStrip(string $filter = 'plain'): void
    {
        for ($i = 0; $i < 4; $i++) {
            $image = imagecreatetruecolor(600, 400);
            imagefill($image, 0, 0, 0x3366CC + $i * 40);
            imagejpeg($image, $this->root . '/web/data/tmp/strip-' . $i . '.jpg');
        }
        $answer = $this->request('applyEffects.php', ['file' => 'strip.jpg', 'style' => 'collage', 'filter' => $filter, 'collageLayout' => '1x4-02']);
        self::assertSame('strip.jpg', $answer['data']['file'] ?? null, $answer['text']);
    }

    /**
     * @return list<string>
     */
    private function getStoredFiles(): array
    {
        return array_values(array_filter(glob($this->root . '/cloud/objects/*') ?: [], static fn (string $name): bool => !str_ends_with($name, '.json')));
    }

    public function testFromTheSetupToTheDeletedStrip(): void
    {
        $this->request('test-login');
        $saved = $this->request('downloadStorage.php', self::SETTINGS);
        self::assertSame(200, $saved['status'], $saved['text']);
        self::assertFalse($saved['data']['storage']['ready']);
        $this->makeStrip();
        self::assertSame(['state' => 'off', 'ends' => null], $this->request('downloadStatus.php?file=strip.jpg')['data']);

        $tested = $this->request('downloadStorage.php', ['action' => 'test']);
        self::assertTrue($tested['data']['test']['success'], $tested['text']);
        self::assertTrue($tested['data']['storage']['ready']);
        foreach ([$saved, $tested, $this->request('downloadStorage.php')] as $answer) {
            self::assertStringNotContainsString(self::SETTINGS['secret'], $answer['text']);
            self::assertStringNotContainsString(self::SETTINGS['key_id'], $answer['text']);
            self::assertTrue($answer['data']['storage']['key_stored']);
        }
        self::assertStringNotContainsString(self::SETTINGS['account'], $this->request('settings.php')['text']);

        $this->makeStrip();
        self::assertSame([], $this->getStoredFiles(), 'Making the strip does not wait for the internet');
        self::assertSame('queued', $this->request('downloadStatus.php?file=strip.jpg')['data']['state']);
        $code = $this->request('qrcode.php?filename=strip.jpg', null, true);
        self::assertStringContainsString('Cache-Control: no-store', $code['text']);
        self::assertStringContainsString('image/png', $code['text']);

        self::assertSame(['pending' => 0], $this->request('outbox.php', [])['data']);
        self::assertSame('synced', $this->request('downloadStatus.php?file=strip.jpg')['data']['state']);
        self::assertSame(
            ['count' => 1, 'next' => $this->request('downloadStatus.php?file=strip.jpg')['data']['ends']],
            $this->request('downloadStorage.php')['data']['storage']['online']
        );
        $files = $this->getStoredFiles();
        self::assertCount(3, $files, 'No single photos');
        self::assertFileEquals($this->root . '/web/data/images/strip.jpg', $files[2]);
        self::assertLessThan(150000, filesize($files[0]));
        $gif = (string) file_get_contents($files[1]);
        self::assertCount(4, AnimatedGifTest::read($gif)['pictures']);
        self::assertStringContainsString('strip.gif', (string) file_get_contents($files[0]));

        $this->makeStrip('grayscale');
        self::assertSame('queued', $this->request('downloadStatus.php?file=strip.jpg')['data']['state']);
        $this->request('outbox.php', []);
        self::assertSame($files, $this->getStoredFiles());
        self::assertFileEquals($this->root . '/web/data/images/strip.jpg', $files[2]);
        self::assertNotSame($gif, file_get_contents($files[1]), 'With the filter');

        self::assertTrue($this->request('deletePhoto.php', ['file' => 'strip.jpg'])['data']['success']);
        self::assertSame('canceled', $this->request('downloadStatus.php?file=strip.jpg')['data']['state']);
        self::assertSame(404, $this->request('qrcode.php?filename=strip.jpg')['status']);
        $this->request('outbox.php', []);
        self::assertSame([], $this->getStoredFiles());

        self::assertFalse($this->request('downloadStorage.php', ['action' => 'enable', 'enabled' => '0'])['data']['storage']['ready']);
        self::assertTrue($this->request('downloadStorage.php', ['action' => 'enable', 'enabled' => '1'])['data']['storage']['ready']);
        self::assertFalse($this->request('downloadStorage.php', ['action' => 'forget'])['data']['storage']['key_stored']);
        self::assertStringContainsString('image/png', $this->request('qrcode.php?filename=other.jpg', null, true)['text'], 'The code for the local Wi-Fi still works');
    }

    public function testResetDeletesThePhotosHereAndOnline(): void
    {
        $this->request('test-login');
        $this->request('downloadStorage.php', self::SETTINGS);
        $this->request('downloadStorage.php', ['action' => 'test']);
        $this->makeStrip();
        $this->request('outbox.php', []);
        self::assertCount(3, $this->getStoredFiles());

        // The keys are gone, for example after moving to another computer.
        $keys = $this->root . '/photobooth-private/download-storage.php';
        rename($keys, $keys . '.away');
        $reset = $this->request('admin.php', ['type' => 'reset', 'reset' => ['remove_media' => 'true']]);
        self::assertSame([200, 'success'], [$reset['status'], $reset['data']['status'] ?? null], $reset['text']);
        self::assertSame([], glob($this->root . '/web/data/images/*.jpg'));
        self::assertSame(['pending' => 1], $this->request('outbox.php', [])['data']);

        rename($keys . '.away', $keys);
        $this->request('downloadStorage.php');
        self::assertSame('canceled', $this->request('downloadStatus.php?file=strip.jpg')['data']['state']);
        foreach (glob($this->root . '/web/var/outbox/job-*.php') ?: [] as $job) {
            // Now instead of in half a minute
            file_put_contents($job, preg_replace('/"next":\s*\d+/', '"next":0', (string) file_get_contents($job)));
        }
        self::assertSame(['pending' => 0], $this->request('outbox.php', [])['data']);
        self::assertSame([], $this->getStoredFiles());
    }

    public function testResetThatLeavesAStripOnlineSaysSo(): void
    {
        $this->request('test-login');
        $this->request('downloadStorage.php', self::SETTINGS);
        $this->request('downloadStorage.php', ['action' => 'test']);
        $this->makeStrip();
        $this->request('outbox.php', []);
        $outbox = $this->root . '/web/var/outbox';
        (new Filesystem())->remove($outbox);
        file_put_contents($outbox, 'Nothing can be saved here.');
        $reset = ['type' => 'reset', 'reset' => ['remove_media' => 'true']];
        $answer = $this->request('admin.php', $reset);
        self::assertSame([500, 'error'], [$answer['status'], $answer['data']['status'] ?? null], $answer['text']);
        self::assertSame([], glob($this->root . '/web/data/images/*.jpg'));

        unlink($outbox);
        self::assertSame('success', $this->request('admin.php', $reset)['data']['status'] ?? null);
        self::assertSame(['pending' => 0], $this->request('outbox.php', [])['data']);
        self::assertSame([], $this->getStoredFiles());
    }

    public function testSwitchForTheGifIsKeptByTheOtherSettings(): void
    {
        $this->request('test-login');
        self::assertTrue($this->request('downloadStorage.php')['data']['storage']['gif'], 'On by default');
        self::assertFalse($this->request('downloadStorage.php', ['action' => 'gif', 'enabled' => '0'])['data']['storage']['gif']);
        self::assertSame(400, $this->request('downloadStorage.php', ['action' => 'gif', 'enabled' => 'no'])['status']);
        self::assertFalse($this->request('downloadStorage.php')['data']['storage']['gif']);

        // The form of the admin panel does not have this switch.
        $file = $this->root . '/web/config/my.config.inc.php';
        $saved = $this->request('admin.php', ['type' => 'config', 'configuration_revision' => hash_file('sha256', $file), 'download' => ['enabled' => 'true'], 'login' => ['enabled' => 'true']]);
        self::assertSame(200, $saved['status'], $saved['text']);
        self::assertFalse($this->request('downloadStorage.php')['data']['storage']['gif']);

        $this->request('downloadStorage.php', self::SETTINGS);
        $this->request('downloadStorage.php', ['action' => 'test']);
        $this->makeStrip();
        $this->request('outbox.php', []);
        self::assertCount(2, $this->getStoredFiles());
        self::assertTrue($this->request('downloadStorage.php', ['action' => 'gif', 'enabled' => '1'])['data']['storage']['gif']);
    }

    public function testOnlyTheOwnerChangesTheStorage(): void
    {
        $refused = fn (?array $data): array => array_values(array_intersect_key($this->request('downloadStorage.php', $data), ['status' => 1])) + [1 => $this->request('downloadStorage.php', $data)['data']['reason'] ?? null];

        self::assertSame([401, 'login'], $refused(null));
        self::assertSame([401, 'login'], $refused(self::SETTINGS));
        $this->request('test-login');
        self::assertSame([403, 'csrf'], $refused(['csrf' => 'x'] + self::SETTINGS));
        self::assertSame([422, 'account'], $refused(['account' => 'https://evil.example.com'] + self::SETTINGS));
        self::assertSame([400, 'request'], $refused(['action' => 'other']));
        self::assertSame([400, 'request'], $refused(['action' => 'enable', 'enabled' => 'yes']));
        self::assertSame('not_set_up', $this->request('downloadStorage.php', ['action' => 'test'])['data']['test']['reason']);
        self::assertSame(400, $this->request('downloadStatus.php?file=..%2Fa')['status']);
        $this->configure(false);
        self::assertSame([403, 'login_off'], $refused(self::SETTINGS), 'Without a login, everyone in the Wi-Fi could change it');
        self::assertDirectoryDoesNotExist($this->root . '/photobooth-private');
    }
}
