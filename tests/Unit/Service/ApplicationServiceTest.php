<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\ApplicationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApplicationServiceTest extends TestCase
{
    private string $releaseFile;

    protected function setUp(): void
    {
        $this->releaseFile = (string)tempnam(sys_get_temp_dir(), 'release');
    }

    protected function tearDown(): void
    {
        @unlink($this->releaseFile);
    }

    private function service(string $version, ?string $url = null): ApplicationService
    {
        return new class ($version, $url ?? 'file://' . $this->releaseFile) extends ApplicationService {
            public function __construct(string $version, private string $url)
            {
                $this->version = $version;
            }

            protected function getReleaseUrl(): string
            {
                return $this->url;
            }
        };
    }

    public static function versions(): array
    {
        return [
            'older' => ['1.1.9', true],
            'older with two digits' => ['1.1.10', true],
            'same' => ['1.2.0', false],
            'newer' => ['1.10.0', false],
            'test build before the release' => ['1.2.0-dev-SNAPSHOT.20261227151725337', true],
            'test build after the release' => ['1.2.1-dev-SNAPSHOT.20261227151725337', false],
            'Git checkout' => ['3a4b7a9-dev 2026-12-27', false],
            'no version' => ['unknown', false],
        ];
    }

    #[DataProvider('versions')]
    public function testUpdateIsOfferedOnlyForAnOlderVersion(string $installed, bool $expected): void
    {
        file_put_contents($this->releaseFile, '{"tag_name":"v1.2.0"}');
        $service = $this->service($installed);

        self::assertSame($expected, $service->checkUpdate());
        self::assertSame('1.2.0', $service->getLatestRelease());
    }

    public static function invalidAnswers(): array
    {
        return [
            'empty' => [''],
            'web page' => ['<html>Please log in to the Wi-Fi</html>'],
            'no tag' => ['{"message":"Not Found"}'],
            'markup in the tag' => ['{"tag_name":"v1.2.0<script>"}'],
            'test release' => ['{"tag_name":"v1.2.0-rc1"}'],
            'list instead of text' => ['{"tag_name":["v1.2.0"]}'],
        ];
    }

    #[DataProvider('invalidAnswers')]
    public function testInvalidAnswerIsNotAnUpdate(string $answer): void
    {
        file_put_contents($this->releaseFile, $answer);
        $service = $this->service('1.0.0');

        self::assertFalse($service->checkUpdate());
        $this->expectException(\RuntimeException::class);
        $service->getLatestRelease();
    }

    public function testNoConnectionIsQuiet(): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            if ((error_reporting() & $level) !== 0) {
                $warnings[] = $message;
            }

            return true;
        });
        try {
            // Nothing listens on this port.
            self::assertFalse($this->service('1.0.0', 'http://127.0.0.1:9/')->checkUpdate());
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
    }

    public function testSilentServerDoesNotBlock(): void
    {
        // Accepts the connection but never answers
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $start = microtime(true);

        self::assertFalse($this->service('1.0.0', 'http://' . stream_socket_get_name($server, false) . '/')->checkUpdate());
        self::assertLessThan(8, microtime(true) - $start);
        fclose($server);
    }

    public function testOnlyTheAdminPanelAsksGitHub(): void
    {
        $root = dirname(__DIR__, 3);
        $callers = [];
        foreach (['', 'api/', 'lib/', 'login/', 'gallery/', 'slideshow/', 'template/', 'template/components/'] as $folder) {
            foreach (glob($root . '/' . $folder . '*.php') ?: [] as $file) {
                if (preg_match('/getLatestRelease|checkUpdate\(/', (string)file_get_contents($file)) === 1) {
                    $callers[] = $folder . basename($file);
                }
            }
        }

        self::assertSame(['api/checkVersion.php'], $callers);
        self::assertStringContainsString('admin_boot.php', (string)file_get_contents($root . '/api/checkVersion.php'));
    }
}
