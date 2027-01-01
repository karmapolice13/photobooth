<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests to api/backup.php and api/outbox.php, like the page Automatic Backup and the start page. A folder stands for the drive.
 */
final class BackupEndpointTest extends TestCase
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
        $this->root = sys_get_temp_dir() . '/pb-backup-endpoint-' . bin2hex(random_bytes(5));
        foreach (['config', 'data/images', 'resources/lang', 'var', 'private', 'stick'] as $directory) {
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
                    $GLOBALS[\Photobooth\Service\BackupService::class] = new \Photobooth\Service\BackupService(
                        static fn (): array => ['drives' => [['letter' => 'E', 'label' => "S\xFF", 'free' => 5, 'total' => 9, 'fileSystem' => 'exFAT', 'readOnly' => false, 'serial' => 'A1', 'path' => %2$s . '/stick']], 'reason' => null],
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

    /**
     * @return list<string>
     */
    private function folders(): array
    {
        return array_values(array_diff(scandir($this->root . '/stick') ?: [], ['.', '..']));
    }

    public function testOnlyTheAdminLoginChangesIt(): void
    {
        file_put_contents($this->root . '/fake', '1000000000');
        $on = ['action' => 'on', 'time' => '19:00', 'drive' => 'E'];
        self::assertRefused(401, 'login', $this->send('backup.php', $on));
        self::assertRefused(401, 'login', $this->send('backup.php'));
        $this->send('test-login');
        self::assertRefused(403, 'csrf', $this->send('backup.php', ['csrf' => 'wrong'] + $on));
        self::assertRefused(400, 'action', $this->send('backup.php', ['action' => 'format']));
        self::assertRefused(400, 'time', $this->send('backup.php', ['time' => 'now'] + $on));
        self::assertRefused(409, 'drive', $this->send('backup.php', ['drive' => 'C'] + $on));
        self::assertRefused(409, 'off', $this->send('backup.php', ['action' => 'run']));
        $this->configure(false);
        self::assertRefused(403, 'login_off', $this->send('backup.php', $on));
        self::assertFileDoesNotExist($this->root . '/var/backup/settings.php');
        self::assertSame([], $this->folders());
    }

    public function testTheStartPageMakesTheBackup(): void
    {
        file_put_contents($this->root . '/fake', '1000000000');
        file_put_contents($this->root . '/data/images/a.jpg', 'strip');
        $this->send('test-login');
        self::assertSame('off', $this->send('backup.php')[1]['status']['state']);
        self::assertSame(200, $this->send('outbox.php', ['waiting' => '1'])[0]);
        self::assertSame([], $this->folders());

        $drives = $this->send('backup.php', ['action' => 'drives'])[1]['drives'];
        self::assertSame(['letter' => 'E', 'label' => 'S?', 'free' => 5, 'total' => 9, 'readOnly' => false, 'chosen' => false], $drives[0]);
        $status = $this->send('backup.php', ['action' => 'on', 'time' => '19:00', 'drive' => 'E'])[1]['status'];
        self::assertSame(['ready', '19:00', true], [$status['state'], $status['time'], $status['due']]);

        self::assertSame(200, $this->send('outbox.php', ['waiting' => '0'])[0]);
        self::assertSame([], $this->folders(), 'Only while the start page waits');
        mkdir($this->root . '/var/captures');
        self::assertArrayNotHasKey('backup', $this->send('outbox.php', ['waiting' => '1'])[1]);
        self::assertSame('visit', $this->send('backup.php', ['action' => 'run'])[1]['run']['waiting']);
        self::assertSame([], $this->folders(), 'Not during a visit');
        touch($this->root . '/var/captures', time() - 600);
        self::assertSame(200, $this->send('outbox.php', ['waiting' => '1'])[0]);
        self::assertCount(1, $this->folders());
        self::assertStringEqualsFile($this->root . '/stick/' . $this->folders()[0] . '/data/images/a.jpg', 'strip');
        $this->send('outbox.php', ['waiting' => '1']);
        self::assertCount(1, $this->folders(), 'Once a day');

        $answer = $this->send('backup.php', ['action' => 'run'])[1];
        self::assertSame([false, null, 2], [$answer['run']['more'], $answer['status']['problem'], $answer['status']['last']['count']]);
        self::assertSame('off', $this->send('backup.php', ['action' => 'off'])[1]['status']['state']);
        self::assertCount(2, $this->folders());
        $log = (string) file_get_contents($this->root . '/data/activity/' . date('Y-m') . '.php');
        foreach (['"backup_on","by":"admin"', '"backup_done","by":"booth"', '"backup_off","by":"admin"'] as $entry) {
            self::assertStringContainsString($entry, $log);
        }
    }
}
