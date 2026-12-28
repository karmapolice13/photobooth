<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Exception\DesignPackageException;
use Photobooth\Utility\DesignPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DesignPackageTest extends TestCase
{
    private const JSON = '{"schemaVersion": 2, "templateImage": "template.png"}';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pb-package-' . bin2hex(random_bytes(5));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private static function picture(bool $isPng = true): string
    {
        $image = imagecreatetruecolor(4, 6);
        ob_start();
        $isPng ? imagepng($image) : imagejpeg($image);

        return (string) ob_get_clean();
    }

    /**
     * Without ZipArchive, because it refuses some of the names.
     *
     * @param list<array{0: string, 1: string, attributes?: int, flags?: int, size?: int, packed?: int, crc?: int, method?: int}> $entries
     */
    private function zip(array $entries): string
    {
        $content = $directory = '';
        foreach ($entries as $entry) {
            [$name, $data] = $entry;
            $method = $entry['method'] ?? 0;
            $packed = $method === 8 ? (string) gzdeflate($data, 9) : $data;
            $header = pack('vvvvVVVvv', $entry['flags'] ?? 0, $method, 0, 0x5C21, $entry['crc'] ?? crc32($data), $entry['packed'] ?? strlen($packed), $entry['size'] ?? strlen($data), strlen($name), 0);
            $directory .= "PK\x01\x02" . pack('vv', 0x031E, 20) . $header . pack('vvvVV', 0, 0, 0, $entry['attributes'] ?? 0x81A40000, strlen($content)) . $name;
            $content .= "PK\x03\x04" . pack('v', 20) . $header . $name . $packed;
        }
        $file = $this->directory . '/' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($file, $content . $directory . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($entries), count($entries), strlen($directory), strlen($content), 0));

        return $file;
    }

    /**
     * @param \Closure(): mixed $call
     */
    private static function assertRefused(string $reason, string $detail, \Closure $call): void
    {
        try {
            $call();
        } catch (DesignPackageException $e) {
            self::assertSame([$reason, $detail], [$e->reason, $e->detail], $e->getMessage());

            return;
        }
        self::fail('Not refused: ' . $reason);
    }

    public function testWhatIsWrittenCanBeRead(): void
    {
        $picture = self::picture();
        $file = $this->directory . '/a.zip';
        file_put_contents($file, DesignPackage::create('strip.json', ['schemaVersion' => 2, 'name' => 'Ñandú'], ['template.png' => $picture]));
        $package = DesignPackage::open($file, 'strip.json', 2);
        self::assertSame(['schemaVersion' => 2, 'name' => 'Ñandú'], $package->data);
        self::assertSame(['template.png'], $package->getPictures());
        $package->expectPictures(['template.png']);
        $package->extract('template.png', $this->directory . '/out');
        self::assertStringEqualsFile($this->directory . '/out', $picture);
    }

    public function testFilesMadeByHandOnWindowsAndMacOsWork(): void
    {
        $picture = self::picture();
        foreach ([
            'macOS' => [['strip holidays (1)/', '', 'attributes' => 0x41ED0000], ['strip holidays (1)/.DS_Store', 'x'], ['strip holidays (1)/strip.json', self::JSON], ['__MACOSX/strip holidays (1)/._strip.json', 'x'], ['strip holidays (1)/template.png', $picture], ['__MACOSX/._strip holidays (1)', 'x']],
            'Windows' => [['strip.json', "\xEF\xBB\xBF" . self::JSON, 'method' => 8, 'attributes' => 0x20], ['template.png', $picture, 'attributes' => 0x20], ['Thumbs.db', 'x']],
            'PowerShell' => [['design\\strip.json', self::JSON, 'attributes' => 0], ['design\\template.png', $picture, 'attributes' => 0]],
        ] as $name => $entries) {
            $package = DesignPackage::open($this->zip($entries), 'strip.json', 2);
            self::assertSame('template.png', $package->data['templateImage'], $name);
            $package->expectPictures(['template.png']);
            $package->extract('template.png', $this->directory . '/out');
            self::assertStringEqualsFile($this->directory . '/out', $picture, $name);
        }
    }

    /**
     * @return array<string, array{string, string, list<array{0: string, 1: string, attributes?: int, flags?: int, size?: int, packed?: int, crc?: int, method?: int}>}>
     */
    public static function refusedEntries(): array
    {
        $json = ['strip.json', self::JSON];
        $picture = ['template.png', self::picture()];

        return [
            'empty' => [DesignPackageException::MISSING_FILE, 'strip.json', []],
            'no JSON' => [DesignPackageException::MISSING_FILE, 'strip.json', [$picture]],
            'script' => [DesignPackageException::EXTRA_FILE, 'evil.php', [$json, $picture, ['evil.php', '<?php']]],
            'SVG' => [DesignPackageException::EXTRA_FILE, 'a.svg', [$json, ['a.svg', '<svg/>']]],
            'JSON of the other kind' => [DesignPackageException::EXTRA_FILE, 'screen.json', [['screen.json', '{}'], $picture]],
            'hidden file' => [DesignPackageException::EXTRA_FILE, '.htaccess', [$json, ['.htaccess', 'x']]],
            'hidden picture' => [DesignPackageException::NAME, '._template.png', [$json, ['._template.png', 'x']]],
            'other extra files of macOS' => [DesignPackageException::FOLDER, 'b/.DS_Store', [['a/strip.json', self::JSON], ['a/b/.DS_Store', 'x']]],
            'spaces' => [DesignPackageException::NAME, 'my template.png', [$json, ['my template.png', 'x']]],
            'capital letters' => [DesignPackageException::NAME, 'Template.PNG', [$json, ['Template.PNG', 'x']]],
            'JSON with a capital letter' => [DesignPackageException::NAME, 'Strip.json', [['Strip.json', self::JSON], $picture]],
            'control characters' => [DesignPackageException::NAME, 'ab.png', [$json, ["a\nb.png", 'x']]],
            'long name' => [DesignPackageException::NAME, str_repeat('a', 57) . '...', [$json, [str_repeat('a', 120) . '.png', 'x']]],
            'one folder deeper' => [DesignPackageException::FOLDER, 'b/template.png', [['a/strip.json', self::JSON], ['a/b/template.png', 'x']]],
            'folder beside files' => [DesignPackageException::FOLDER, 'a/template.png', [$json, ['a/template.png', 'x']]],
            'two folders' => [DesignPackageException::FOLDER, 'a/strip.json', [['a/strip.json', self::JSON], ['b/template.png', 'x']]],
            'empty folder' => [DesignPackageException::FOLDER, 'a/', [$json, ['a/', '']]],
            'way up' => [DesignPackageException::FOLDER, '../strip.json', [['../strip.json', self::JSON]]],
            'way up behind a folder' => [DesignPackageException::FOLDER, '../template.png', [['a/strip.json', self::JSON], ['a/../template.png', 'x']]],
            'absolute' => [DesignPackageException::FOLDER, '/strip.json', [['/strip.json', self::JSON]]],
            'link' => [DesignPackageException::LINK, 'template.png', [$json, ['template.png', '/etc/passwd', 'attributes' => 0xA1FF0000]]],
            'ignored link' => [DesignPackageException::LINK, '.DS_Store', [$json, $picture, ['.DS_Store', '/etc', 'attributes' => 0xA1FF0000]]],
            'double name' => [DesignPackageException::DOUBLE_NAME, 'template.png', [$json, $picture, $picture]],
            'double name with the other slash' => [DesignPackageException::DOUBLE_NAME, 'a/template.png', [['a/strip.json', self::JSON], ['a/template.png', 'x'], ['a\\template.png', 'x']]],
            'ZIP in a ZIP' => [DesignPackageException::NESTED, 'strip-a.zip', [['strip-a.zip', 'PK']]],
            'ZIP in a folder' => [DesignPackageException::NESTED, 'Strip A.ZIP', [['a/Strip A.ZIP', 'PK']]],
            'password' => [DesignPackageException::ENCRYPTED, '', [['strip.json', self::JSON, 'flags' => 1]]],
            'long JSON' => [DesignPackageException::TOO_LARGE, 'strip.json', [['strip.json', str_repeat(' ', 65537)]]],
            'packed too well' => [DesignPackageException::COMPRESSION, 'template.png', [$json, ['template.png', str_repeat("\0", 2000000), 'method' => 8]]],
            'one huge picture' => [DesignPackageException::TOO_LARGE, 'template.png', [$json, ['template.png', 'x', 'size' => 50000000]]],
            'many large pictures' => [DesignPackageException::TOO_LARGE, 'd.png', [$json, ...array_map(static fn (string $name): array => [$name . '.png', 'x', 'size' => 39000000, 'packed' => 38000000], ['a', 'b', 'c', 'd'])]],
            'too many files' => [DesignPackageException::TOO_MANY_FILES, '', array_map(static fn (int $number): array => [$number . '.png', 'x'], range(1, 61))],
            'broken JSON' => [DesignPackageException::JSON, 'strip.json', [['strip.json', '{'], $picture]],
            'JSON list' => [DesignPackageException::JSON, 'strip.json', [['strip.json', '[1]'], $picture]],
            'newer version' => [DesignPackageException::NEWER, '', [['strip.json', '{"schemaVersion": 3, "new": 1}'], $picture]],
            'wrong checksum' => [DesignPackageException::DAMAGED, 'strip.json', [['strip.json', self::JSON, 'crc' => 1]]],
            'more bytes than it says' => [DesignPackageException::DAMAGED, 'strip.json', [['strip.json', self::JSON . str_repeat(' ', 100000), 'method' => 8, 'size' => strlen(self::JSON), 'crc' => crc32(self::JSON)]]],
        ];
    }

    /**
     * @param list<array{0: string, 1: string, attributes?: int, flags?: int, size?: int, packed?: int, crc?: int, method?: int}> $entries
     */
    #[DataProvider('refusedEntries')]
    public function testEverythingElseIsRefusedWithItsName(string $reason, string $detail, array $entries): void
    {
        self::assertRefused($reason, $detail, fn (): DesignPackage => DesignPackage::open($this->zip($entries), 'strip.json', 2));
    }

    public function testOtherAndCutFilesAreRefused(): void
    {
        $file = $this->directory . '/a.zip';
        $open = static fn (): DesignPackage => DesignPackage::open($file, 'strip.json', 2);
        self::assertRefused(DesignPackageException::DAMAGED, '', $open);
        file_put_contents($file, '');
        self::assertRefused(DesignPackageException::DAMAGED, '', $open);
        file_put_contents($file, self::picture());
        self::assertRefused(DesignPackageException::TYPE, '', $open);
        $zip = DesignPackage::create('strip.json', ['schemaVersion' => 2], ['template.png' => self::picture()]);
        file_put_contents($file, substr($zip, 0, -30));
        self::assertRefused(DesignPackageException::DAMAGED, '', $open);
        $handle = fopen($file, 'wb');
        self::assertNotFalse($handle);
        fwrite($handle, 'PK');
        ftruncate($handle, DesignPackage::MAX_BYTES + 1);
        fclose($handle);
        self::assertRefused(DesignPackageException::TOO_LARGE, '', $open);
    }

    public function testPicturesHaveToFitTheirNameAndTheDesign(): void
    {
        $target = $this->directory . '/out';
        $package = DesignPackage::open($this->zip([['strip.json', self::JSON], ['template.png', self::picture(false)], ['b.jpg', self::picture()], ['c.png', '<?php'], ['d.jpeg', self::picture(false)]]), 'strip.json', 2);
        self::assertRefused(DesignPackageException::EXTRA_FILE, 'b.jpg', static fn () => $package->expectPictures(['template.png', 'c.png', 'd.jpeg']));
        self::assertRefused(DesignPackageException::MISSING_FILE, '../x.png', static fn () => $package->expectPictures(['../x.png']));
        self::assertRefused(DesignPackageException::MISSING_FILE, 'strip.json', static fn () => $package->extract('strip.json', $target));
        foreach (['template.png', 'b.jpg', 'c.png'] as $name) {
            self::assertRefused(DesignPackageException::PICTURE_TYPE, $name, static fn () => $package->extract($name, $target));
        }
        $package->extract('d.jpeg', $target);
        self::assertSame(IMAGETYPE_JPEG, getimagesize($target)[2] ?? null);
    }
}
