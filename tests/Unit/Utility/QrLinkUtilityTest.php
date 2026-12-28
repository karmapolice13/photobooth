<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\PathUtility;
use Photobooth\Utility\QrLinkUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QrLinkUtilityTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $_SERVER['DOCUMENT_ROOT'] = rtrim(PathUtility::getRootPath(), DIRECTORY_SEPARATOR);
        $_SERVER['HTTP_HOST'] = 'localhost';
        unset($_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    /** @return array<string, mixed> */
    private static function config(string $address, string $url = 'view.php?image=', bool $append = true): array
    {
        return [
            'qr' => ['url' => $url, 'address' => $address, 'append_filename' => $append],
            // Earlier versions could link to an online gallery
            'ftp' => ['enabled' => true, 'useForQr' => true, 'website' => 'https://gallery.example'],
        ];
    }

    public function testBoothOnLocalhostCanLinkToItsNetworkAddress(): void
    {
        self::assertSame('http://localhost/view.php?image=a.jpg', QrLinkUtility::forPhoto(self::config(''), 'a.jpg'));
        self::assertSame('http://192.168.8.10/view.php?image=a.jpg', QrLinkUtility::forPhoto(self::config('192.168.8.10'), 'a.jpg'));
        self::assertSame('http://192.168.8.10/view.php', QrLinkUtility::forPhoto(self::config('192.168.8.10', 'view.php', false), 'a.jpg'));
    }

    public function testSubfolderOfTheBoothIsKept(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = dirname(PathUtility::getRootPath());
        $folder = basename(PathUtility::getRootPath());

        self::assertSame(
            'http://192.168.8.10/' . $folder . '/view.php?image=a.jpg',
            QrLinkUtility::forPhoto(self::config('http://192.168.8.10/' . $folder . '/'), 'a.jpg')
        );
    }

    public function testFullQrUrlIsNotChanged(): void
    {
        self::assertSame('https://example.com/a.jpg', QrLinkUtility::forPhoto(self::config('192.168.8.10', 'https://example.com/'), 'a.jpg'));
    }

    #[DataProvider('addresses')]
    public function testAddressIsNormalized(string $address, string $boothHost, ?string $expected): void
    {
        $_SERVER['HTTP_HOST'] = $boothHost;
        self::assertSame($expected, QrLinkUtility::normalizeAddress($address));
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function addresses(): array
    {
        return [
            'ip' => [' 192.168.8.10 ', 'localhost', 'http://192.168.8.10'],
            'port of the booth' => ['192.168.8.10', 'localhost:8080', 'http://192.168.8.10:8080'],
            'own port' => ['192.168.8.10:81', 'localhost:8080', 'http://192.168.8.10:81'],
            'copied link' => ['HTTPS://Booth.local/view.php', 'localhost:8080', 'https://booth.local'],
            'empty' => ['', 'localhost', null],
            'spaces' => ['my booth', 'localhost', null],
            'other scheme' => ['ftp://192.168.8.10', 'localhost', null],
            'login' => ['user@192.168.8.10', 'localhost', null],
        ];
    }

    public function testLocalAddressesAreRecognized(): void
    {
        foreach (['http://localhost/a', 'http://LOCALHOST:8080/a', 'http://127.0.0.1/a', 'http://[::1]/a', '/a'] as $url) {
            self::assertTrue(QrLinkUtility::isLocalOnly($url), $url);
        }
        foreach (['http://192.168.8.10/a', 'http://booth.local/a', 'https://example.com/localhost'] as $url) {
            self::assertFalse(QrLinkUtility::isLocalOnly($url), $url);
        }
    }

    public function testWifiTextEscapesSpecialCharacters(): void
    {
        self::assertSame('WIFI:T:WPA;S:Sulyap Talâ;P:a\;b\:c\\\\d\"e\,f;;', QrLinkUtility::wifi('Sulyap Talâ', 'a;b:c\\d"e,f'));
        self::assertSame('WIFI:T:nopass;S:Guests;;', QrLinkUtility::wifi('Guests', ''));
    }

    public function testStatusTellsTheOperatorWhatIsWrong(): void
    {
        $status = static fn (string $address, string ...$own): string => QrLinkUtility::getStatus(self::config($address), array_values($own));

        self::assertSame('qr:status_local', $status(''));
        self::assertSame('qr:status_local', $status('localhost'));
        self::assertSame('qr:status_invalid', $status('my booth'));
        self::assertSame('qr:status_changed', $status('192.168.8.20', '192.168.8.10'));
        self::assertSame('qr:status_ok', $status('192.168.8.20'));
        self::assertSame('qr:status_ok', $status('192.168.8.10', '10.0.0.5', '192.168.8.10'));
        self::assertSame('qr:status_ok', $status('booth.local', '192.168.8.10'));
    }
}
