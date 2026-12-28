<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests to api/cleanup.php and api/outbox.php, like the Photo Cleanup page and the start page.
 */
final class PhotoCleanupEndpointTest extends TestCase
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
        $this->root = sys_get_temp_dir() . '/pb-cleanup-' . bin2hex(random_bytes(5));
        foreach (['config', 'data/images', 'resources/lang', 'var'] as $directory) {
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

    private function photo(string $letter, int $days): string
    {
        $file = $this->root . '/data/images/' . str_repeat($letter, 32) . '.jpg';
        touch($file, time() - $days * 86400);

        return $file;
    }

    /**
     * @param array{int, array<string, mixed>, string} $answer
     */
    private static function assertRefused(int $status, string $reason, array $answer): void
    {
        self::assertSame([$status, $reason], [$answer[0], $answer[1]['reason'] ?? null], $answer[2]);
        self::assertArrayHasKey('error', $answer[1]);
        self::assertStringNotContainsString(sys_get_temp_dir(), $answer[2]);
    }

    public function testNobodyElseCanDelete(): void
    {
        $photo = $this->photo('a', 100);
        $on = ['action' => 'on', 'days' => '30', 'asked' => '1', 'csrf' => $this->csrf];
        self::assertRefused(401, 'login', $this->send('cleanup.php'));
        self::assertRefused(401, 'login', $this->send('cleanup.php', $on));
        $this->send('test-login');
        self::assertRefused(403, 'csrf', $this->send('cleanup.php', ['csrf' => 'wrong'] + $on));
        self::assertRefused(400, 'action', $this->send('cleanup.php?action=on&days=30&asked=1&csrf=' . $this->csrf));
        self::assertRefused(405, 'method', $this->send('cleanup.php', null, 'DELETE'));
        self::assertRefused(409, 'question', $this->send('cleanup.php', ['action' => 'run', 'csrf' => $this->csrf]));
        $this->configure(false);
        self::assertRefused(403, 'login_off', $this->send('cleanup.php', $on));
        self::assertRefused(403, 'login_off', $this->send('cleanup.php'));
        self::assertFileExists($photo);
        self::assertDirectoryDoesNotExist($this->root . '/var/cleanup');
    }

    public function testFromTheQuestionToTheEmptyGallery(): void
    {
        $old = $this->photo('a', 100);
        $older = $this->photo('b', 200);
        $new = $this->photo('c', 5);
        $this->send('test-login');
        $post = fn (array $fields): array => $this->send('cleanup.php', $fields + ['csrf' => $this->csrf]);
        $outbox = fn (string $waiting): array => $this->send('outbox.php', ['csrf' => $this->csrf, 'waiting' => $waiting])[1];

        self::assertFalse($this->send('cleanup.php')[1]['status']['enabled']);
        self::assertArrayNotHasKey('cleanup', $outbox('1'));
        self::assertSame(2, $this->send('cleanup.php?action=preview&days=30')[1]['preview']['count']);
        foreach (['', '0', '366', '-1', '30.5', '1e2'] as $days) {
            self::assertRefused(400, 'days', $this->send('cleanup.php?action=preview&days=' . $days));
            self::assertRefused(400, 'days', $post(['action' => 'on', 'days' => $days, 'asked' => '9']));
        }
        self::assertRefused(409, 'question', $post(['action' => 'on', 'days' => '30']));
        self::assertRefused(409, 'more', $post(['action' => 'on', 'days' => '30', 'asked' => '1']));
        self::assertTrue($post(['action' => 'on', 'days' => '30', 'asked' => '2'])[1]['status']['confirmed']);

        self::assertArrayNotHasKey('cleanup', $outbox('0'));
        self::assertFileExists($old);
        self::assertSame([basename($older), basename($old)], $outbox('1')['cleanup']['deleted']);
        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);

        self::assertSame(1, $this->send('cleanup.php?action=preview&days=5')[1]['preview']['count']);
        self::assertSame(5, $post(['action' => 'on', 'days' => '5', 'asked' => '1'])[1]['status']['days']);
        self::assertSame(['state' => 'done', 'deleted' => 1, 'left' => 0], $post(['action' => 'run', 'first' => '1'])[1]['run']);
        self::assertFalse($post(['action' => 'off'])[1]['status']['enabled']);
    }

    public function testTheSettingsOfTheAdminPanelDoNotTurnItOn(): void
    {
        $this->send('test-login');
        $save = function (array $cleanup): void {
            $answer = $this->send('admin.php', $cleanup + [
                'type' => 'config',
                'csrf' => $this->csrf,
                'configuration_revision' => (string) hash_file('sha256', $this->root . '/config/my.config.inc.php'),
                'ui[style]' => 'modern',
                'login[enabled]' => 'true',
                'login[username]' => 'a',
            ]);
            self::assertSame([200, 'success'], [$answer[0], $answer[1]['status'] ?? null], $answer[2]);
        };
        $save(['cleanup[enabled]' => 'true', 'cleanup[days]' => '1']);
        $status = $this->send('cleanup.php')[1]['status'];
        self::assertSame([false, 30], [$status['enabled'], $status['days']]);

        $this->send('cleanup.php', ['action' => 'on', 'days' => '20', 'asked' => '0', 'csrf' => $this->csrf]);
        $save([]);
        $status = $this->send('cleanup.php')[1]['status'];
        self::assertSame([true, 20, true], [$status['enabled'], $status['days'], $status['confirmed']]);
    }
}
