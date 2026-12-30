<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests, like the pages do, and reads what api/activity.php says about them.
 */
final class ActivityLogEndpointTest extends TestCase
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
        $this->root = sys_get_temp_dir() . '/pb-activity-' . bin2hex(random_bytes(5));
        foreach (['config', 'data/images', 'data/print', 'data/qrcodes', 'data/test', 'data/thumbs', 'data/tmp', 'resources/lang', 'var/run'] as $directory) {
            mkdir($this->root . '/' . $directory, 0775, true);
        }
        copy($repository . '/package.json', $this->root . '/package.json');
        copy($repository . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
        $hash = static fn (string $secret): string => password_hash($secret, PASSWORD_BCRYPT, ['cost' => 4]);
        $config = [
            'login' => [
                'enabled' => true, 'username' => 'admin', 'password' => $hash('secret-1'),
                'keypad' => true, 'pin' => $hash('1111'), 'rental_keypad' => true, 'rental_pin' => $hash('2222'), 'staff_panel' => true, 'staff_pin' => $hash('3333'),
            ],
            'dev' => ['loglevel' => 0],
        ];
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php $config = ' . var_export($config, true) . ';');

        $router = $this->root . '/router.php';
        file_put_contents($router, sprintf(
            <<<'PHP'
                <?php
                require_once %1$s . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = %2$s . '/';
                $file = %1$s . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
                chdir(dirname($file));
                require $file;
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
            [PHP_BINARY, '-d', 'opcache.enable=0', '-S', $address, $router],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes,
            $repository
        );
        self::assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 100 && $this->csrf === ''; $i++) {
            usleep(50000);
            $this->csrf = $this->send('api/csrf.php')[1]['token'] ?? '';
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

    /**
     * @param array<string, mixed>|null $fields Null for a GET request
     * @return array{int, array<string, mixed>, string} Status, JSON, and the body as it is
     */
    private function send(string $url, ?array $fields = null): array
    {
        $handle = curl_init($this->baseUrl . $url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Cookie: ' . $this->cookie, 'Expect:'],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => function (\CurlHandle $handle, string $header): int {
                if (preg_match('/PHPSESSID=[^;]+/', $header, $cookie) === 1) {
                    $this->cookie = $cookie[0];
                }

                return strlen($header);
            },
        ]);
        if ($fields !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($fields + ['csrf' => $this->csrf]));
        }
        $body = (string) curl_exec($handle);

        return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (array) json_decode($body, true), $body];
    }

    public function testRequestsLeaveTheirEntries(): void
    {
        self::assertSame([401, 'login'], [$this->send('api/activity.php')[0], $this->send('api/activity.php?format=csv')[1]['reason'] ?? null]);

        $keypad = fn (string $pin): array => $this->send('api/controller.php', ['controller' => 'keypadLogin', 'pin' => $pin])[1];
        self::assertFalse($keypad('9999')['state']);
        $this->send('login/index.php', ['submit' => '1', 'username' => 'admin', 'password' => 'wrong-1']);
        self::assertSame(403, $this->send('api/staff.php', ['action' => 'unlock', 'pin' => '9999'])[0]);
        touch($this->root . '/data/print.lock');
        self::assertSame(403, $this->send('api/printDB.php', ['action' => 'unlockPrint', 'pin' => '9999'])[0]);
        self::assertTrue($this->send('api/printDB.php', ['action' => 'unlockPrint', 'pin' => '3333'])[1]['success']);
        self::assertTrue($keypad('2222')['state']);

        $photo = $this->root . '/data/images/20261228_153000.jpg';
        imagejpeg(imagecreatetruecolor(20, 20), $photo);
        $this->send('api/deletePhoto.php', ['file' => basename($photo)]);
        self::assertFileDoesNotExist($photo);
        // Nothing to delete, for example a retake of a photo in data/tmp
        $this->send('api/deletePhoto.php', ['file' => 'gone.jpg']);

        self::assertSame(200, $this->send('api/staff.php', ['action' => 'unlock', 'pin' => '3333'])[0]);
        $this->send('login/index.php', ['submit' => '1', 'username' => 'admin', 'password' => 'secret-1']);
        self::assertSame(200, $this->send('api/downloadStorage.php', ['action' => 'enable', 'enabled' => '0'])[0]);
        self::assertSame(200, $this->send('api/downloadStorage.php', ['action' => 'gif', 'enabled' => '0'])[0]);
        self::assertSame(200, $this->send('api/cleanup.php', ['action' => 'on', 'days' => '30', 'asked' => '0'])[0]);
        self::assertSame(200, $this->send('api/cleanup.php', ['action' => 'on', 'days' => '40'])[0]);
        self::assertSame(200, $this->send('api/cleanup.php', ['action' => 'off'])[0]);
        imagejpeg(imagecreatetruecolor(20, 20), $photo);
        self::assertSame(200, $this->send('api/admin.php', ['type' => 'reset', 'reset' => ['remove_media' => 'true']])[0]);

        [$status, $log, $body] = $this->send('api/activity.php');
        self::assertSame([200, date('Y-m'), 0], [$status, $log['month'], $log['broken']], $body);
        $entries = array_map(static fn (array $entry): string => $entry['by'] . ': ' . $entry['text'], array_reverse($log['entries']));
        self::assertSame([
            'unknown: Wrong password or PIN at the login: 2 tries',
            'unknown: Wrong PIN for the staff panel or the print limit: 2 tries',
            'staff: Printing unlocked after the print limit',
            'staff: Signed in with the rental PIN',
            'unknown: Deleted by hand: 1 photo',
            'staff: Staff panel opened',
            'admin: Signed in to the admin panel',
            'admin: QR download turned off',
            'admin: Settings saved: QR Download',
            'admin: Photo cleanup turned on',
            'admin: Number of days for the photo cleanup changed',
            'admin: Photo cleanup turned off',
            'admin: Booth reset: photos and gallery, 1 photo',
        ], $entries);
        $file = (string) file_get_contents($this->root . '/data/activity/' . date('Y-m') . '.php');
        self::assertDoesNotMatchRegularExpression('/9999|3333|secret|wrong-1|\.jpg|127\.0/', $file);

        $csv = $this->send('api/activity.php?format=csv&month=' . date('Y-m'))[2];
        self::assertStringContainsString('"Photo cleanup turned off"', $csv);
        self::assertSame([400, 'month'], [$this->send('api/activity.php?month=../config')[0], $this->send('api/activity.php?month[]=1')[1]['reason']]);
        $refused = $this->send('api/activity.php', []);
        self::assertSame([405, 'method'], [$refused[0], $refused[1]['reason']]);
    }
}
