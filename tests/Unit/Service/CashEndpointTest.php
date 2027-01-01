<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sends real requests to api/cash.php, api/cashBox.php, and api/capture.php, like the page Cash Payment and the booth.
 */
final class CashEndpointTest extends TestCase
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
        $this->root = sys_get_temp_dir() . '/pb-cash-endpoint-' . bin2hex(random_bytes(5));
        foreach (['config', 'data/images', 'data/tmp', 'data/counts', 'resources/lang', 'var', 'private'] as $directory) {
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
                if (is_file(%2$s . '/phone')) {
                    $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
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

    private function configure(bool $hasLogin, bool $isPaid = true): void
    {
        $config = [
            'login' => ['enabled' => $hasLogin, 'username' => 'a', 'password' => 'x', 'staff_panel' => true, 'staff_pin' => '2468'],
            'dev' => ['loglevel' => 0],
            'preview' => ['mode' => 'device_cam', 'camTakesPic' => true],
            'cash' => ['enabled' => $isPaid],
        ];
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
     * @return array{int, array<string, mixed>}
     */
    private function askAs(string $page): array
    {
        return $this->send('cash.php', ['action' => 'status', 'page' => $page, 'camera' => '1']);
    }

    public function testOnlyTheOwnerSeesTheMoney(): void
    {
        self::assertSame([401, 'login'], [$this->send('cashBox.php')[0], $this->send('cashBox.php')[1]['reason']]);
        $this->send('test-login');
        self::assertSame(200, $this->send('cashBox.php')[0]);
        [$status, $answer] = $this->send('cashBox.php', ['action' => 'test', 'amount' => '100', 'id' => 'a', 'csrf' => 'wrong']);
        self::assertSame([403, 'csrf'], [$status, $answer['reason']]);
        $this->configure(false);
        self::assertSame('login_off', $this->send('cashBox.php')[1]['reason']);
    }

    public function testPricesAreCheckedAndSaved(): void
    {
        $this->send('test-login');
        $prices = ['action' => 'save', 'enabled' => '1', 'price' => '200', 'extra_price' => '0', 'max_prints' => '4'];
        foreach (['price' => '0', 'extra_price' => '-5', 'max_prints' => '21'] as $name => $value) {
            [$status, $answer] = $this->send('cashBox.php', [$name => $value] + $prices);
            self::assertSame([400, $name], [$status, $answer['reason']]);
        }
        [$status, $answer] = $this->send('cashBox.php', $prices);
        self::assertSame(200, $status);
        self::assertSame(['enabled' => true, 'price' => 200, 'extra_price' => 0, 'max_prints' => 4], $answer['settings']);
        self::assertSame(200, $this->askAs('start')[1]['cash']['missing']);
    }

    public function testGuestPaysBeforeTheFirstPhoto(): void
    {
        self::assertSame(150, $this->askAs('start')[1]['cash']['missing']);
        $photo = ['style' => 'collage', 'collageNumber' => '0', 'captureId' => str_repeat('a', 32), 'canvasimg' => 'x'];
        self::assertSame('payment', $this->send('capture.php', $photo)[1]['reason']);

        $this->send('test-login');
        foreach (['a', 'b'] as $id) {
            self::assertSame(200, $this->send('cashBox.php', ['action' => 'test', 'amount' => '100', 'id' => $id])[0]);
        }
        $status = $this->askAs('start')[1]['cash'];
        self::assertSame([200, 2, 50, false, null], [$status['credit'], $status['prints'], $status['missing'], $status['visit'], $status['refused']]);

        // A phone cannot use the money, and it cannot see it.
        touch($this->root . '/phone');
        self::assertSame('payment', $this->send('capture.php', $photo)[1]['reason']);
        self::assertSame(403, $this->askAs('start')[0]);
        unlink($this->root . '/phone');

        // The photo is broken, but the visit has begun.
        self::assertNotSame('payment', $this->send('capture.php', $photo)[1]['reason'] ?? null);
        self::assertTrue($this->askAs('photos')[1]['cash']['visit']);
        self::assertSame(2, $this->send('printDB.php', ['action' => 'getPrintCount'])[1]['remaining']);
        [$code, $answer] = $this->send('cashBox.php', ['action' => 'test', 'amount' => '100', 'id' => 'c']);
        self::assertSame([409, 'refused', 'busy'], [$code, $answer['reason'], $answer['detail']]);

        // No strip was made, so the guest keeps the money.
        $this->send('printDB.php', ['action' => 'endSession']);
        $status = $this->askAs('start')[1]['cash'];
        self::assertSame([200, false], [$status['credit'], $status['visit']]);
        self::assertSame(0, $this->send('printDB.php', ['action' => 'getPrintCount'])[1]['remaining']);
    }

    public function testStaffGiveAndClearOnlyWithTheirPin(): void
    {
        self::assertSame(403, $this->send('cash.php', ['action' => 'give'])[0]);
        self::assertSame(200, $this->send('staff.php', ['action' => 'unlock', 'pin' => '2468'])[0]);
        self::assertSame(150, $this->send('cash.php', ['action' => 'give'])[1]['amount']);
        self::assertSame(150, $this->send('cash.php', ['action' => 'clear'])[1]['amount']);
        self::assertSame(0, $this->send('cash.php', ['action' => 'clear'])[1]['amount']);
        $this->send('test-login');
        $entries = array_column($this->send('activity.php')[1]['entries'], 'kind');
        self::assertCount(2, array_keys($entries, 'cash', true));
    }

    public function testFreeBoothAsksForNothing(): void
    {
        $this->configure(true, false);
        self::assertSame([200, ['cash' => null]], $this->askAs('start'));
        self::assertSame(400, $this->send('cash.php', ['action' => 'x'])[0]);
        self::assertSame(405, $this->send('cash.php')[0]);
    }
}
