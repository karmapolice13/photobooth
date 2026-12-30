<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests to api/usbCopy.php, like the Events page. A folder stands for the stick.
 */
final class UsbCopyEndpointTest extends TestCase
{
    private string $root;
    private string $url;
    private string $cookie = '';
    private string $csrf = '';
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $repository = dirname(__DIR__, 3);
        $this->root = sys_get_temp_dir() . '/pb-usb-endpoint-' . bin2hex(random_bytes(5));
        foreach (['config', 'data/images', 'resources/lang', 'var', 'stick'] as $directory) {
            mkdir($this->root . '/' . $directory, 0775, true);
        }
        copy($repository . '/package.json', $this->root . '/package.json');
        copy($repository . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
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
                if (is_file(%2$s . '/fake')) {
                    $GLOBALS[\Photobooth\Service\UsbCopyService::class] = new \Photobooth\Service\UsbCopyService(
                        static fn (string $id): ?array => $id === 'abcd1234' ? ['name' => 'Anna', 'date' => '2027-02-14'] : null,
                        static fn (): array => ['strips' => ['a.jpg'], 'photos' => []],
                        static fn () => null,
                        static fn (): array => ['drives' => [['letter' => 'E', 'label' => "S\xFF", 'free' => 5, 'total' => 9, 'fileSystem' => 'FAT32', 'readOnly' => false, 'serial' => 'A1', 'path' => %2$s . '/stick']], 'reason' => null],
                        null,
                        null,
                        static fn (): int => (int) file_get_contents(%2$s . '/fake'),
                    );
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
        $this->url = 'http://' . $address . '/api/';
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
            $handle = curl_init($this->url . 'csrf.php');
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
        (new Filesystem())->remove($this->root);
    }

    private function configure(bool $hasLogin): void
    {
        $config = ['login' => ['enabled' => $hasLogin, 'username' => 'a', 'password' => 'x'], 'dev' => ['loglevel' => 0]];
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php $config = ' . var_export($config, true) . ';');
    }

    /**
     * @param array<string, string>|null $fields Null for a GET request
     * @return array{int, array<string, mixed>}
     */
    private function send(string $file, ?array $fields = null): array
    {
        $handle = curl_init($this->url . $file);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie], CURLOPT_TIMEOUT => 30]);
        if ($fields !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $fields + ['csrf' => $this->csrf]);
        }
        $body = (string) curl_exec($handle);
        self::assertStringNotContainsString(sys_get_temp_dir(), $body);

        return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (array) json_decode($body, true)];
    }

    /**
     * @param array{int, array<string, mixed>} $answer
     */
    private static function assertRefused(int $status, string $reason, array $answer): void
    {
        self::assertSame([$status, $reason], [$answer[0], $answer[1]['reason'] ?? null]);
    }

    public function testOnlyTheAdminLoginCopies(): void
    {
        file_put_contents($this->root . '/fake', '1000000');
        file_put_contents($this->root . '/data/images/a.jpg', 'a');
        $start = ['action' => 'start', 'event' => 'abcd1234', 'drive' => 'E', 'strips' => '1', 'photos' => '0'];
        self::assertRefused(401, 'login', $this->send('usbCopy.php', $start));
        $this->send('test-login');
        self::assertRefused(405, 'method', $this->send('usbCopy.php?action=drives'));
        self::assertRefused(403, 'csrf', $this->send('usbCopy.php', ['csrf' => 'wrong'] + $start));
        self::assertRefused(400, 'action', $this->send('usbCopy.php', ['action' => 'format']));
        $this->configure(false);
        self::assertRefused(403, 'login_off', $this->send('usbCopy.php', $start));
        self::assertDirectoryDoesNotExist($this->root . '/var/usb-copy');
    }

    public function testFromTheDriveToTheCopy(): void
    {
        file_put_contents($this->root . '/fake', '1000000');
        file_put_contents($this->root . '/data/images/a.jpg', 'strip');
        $this->send('test-login');
        $start = ['action' => 'start', 'event' => 'abcd1234', 'drive' => 'E', 'strips' => '1', 'photos' => '0'];

        self::assertSame('E', $this->send('usbCopy.php', ['action' => 'drives'])[1]['drives'][0]['letter']);
        self::assertSame(['copy' => ['state' => 'none']], $this->send('usbCopy.php', ['action' => 'status'])[1]);
        self::assertRefused(400, 'choice', $this->send('usbCopy.php', ['strips' => '0'] + $start));
        self::assertRefused(404, 'event', $this->send('usbCopy.php', ['event' => 'x'] + $start));
        self::assertRefused(409, 'drive', $this->send('usbCopy.php', ['drive' => 'C'] + $start));
        file_put_contents($this->root . '/fake', '7');
        $full = $this->send('usbCopy.php', $start);
        self::assertRefused(409, 'full', $full);
        self::assertSame([131072, 7], [$full[1]['needed'], $full[1]['free']]);
        file_put_contents($this->root . '/fake', '1000000');

        self::assertSame('copying', $this->send('usbCopy.php', $start)[1]['copy']['state']);
        mkdir($this->root . '/var/captures');
        self::assertSame('visit', $this->send('usbCopy.php', ['action' => 'step'])[1]['copy']['waiting']);
        touch($this->root . '/var/captures', time() - 600);
        self::assertSame('done', $this->send('usbCopy.php', ['action' => 'step'])[1]['copy']['state']);
        self::assertMatchesRegularExpression('/"usb_copied","by":"admin","count":\d+,"event"/', (string) file_get_contents($this->root . '/data/activity/' . date('Y-m') . '.php'));
        self::assertSame('strip', file_get_contents($this->root . '/stick/2027-02-14 Anna/Strips/a.jpg'));
        self::assertSame(['copy' => ['state' => 'none']], $this->send('usbCopy.php', ['action' => 'cancel'])[1]);
    }
}
