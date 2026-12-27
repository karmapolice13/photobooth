<?php

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Logger\ProtectedStreamHandler;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class LoggerServiceTest extends TestCase
{
    private string $root;
    private ?string $previousRoot;
    private mixed $previousConfiguration;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/photobooth-logger-' . bin2hex(random_bytes(6));
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        mkdir($this->root . '/var/log', 0700, true);
        $this->previousConfiguration = $GLOBALS[ConfigurationService::class] ?? null;
        $configuration = $this->createStub(ConfigurationService::class);
        $configuration->method('getConfiguration')->willReturn(['dev' => ['loglevel' => 2]]);
        $GLOBALS[ConfigurationService::class] = $configuration;
    }

    protected function tearDown(): void
    {
        if ($this->previousConfiguration === null) {
            unset($GLOBALS[ConfigurationService::class]);
        } else {
            $GLOBALS[ConfigurationService::class] = $this->previousConfiguration;
        }
        PathUtility::$rootPathCache = $this->previousRoot;
        (new Filesystem())->remove($this->root);
    }

    public function testRequestingALogShowsNothing(): void
    {
        $logger = (new LoggerService())->getLogger('main');
        $logger->debug('first secret <?php echo "leak";');
        $logger->debug('second secret');

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($logger->getFile()), $output, $status);
        self::assertSame(0, $status);
        self::assertSame([], $output);

        $content = ProtectedStreamHandler::read($logger->getFile());
        self::assertStringStartsWith('[', $content);
        self::assertStringContainsString('first secret', $content);
        self::assertStringContainsString('second secret', $content);
    }

    public function testClearedLogIsProtectedAgain(): void
    {
        $service = new LoggerService();
        $logger = $service->getLogger('main');
        $logger->debug('before');
        $service->reset();
        $logger->debug('after');

        self::assertStringStartsWith(ProtectedStreamHandler::GUARD, (string) file_get_contents($logger->getFile()));
        self::assertStringNotContainsString('before', (string) file_get_contents($logger->getFile()));
    }

    public function testOldLogsAreMovedOutOfPublicReach(): void
    {
        file_put_contents($this->root . '/var/log/remotebuzzer.log', "old line\n");

        $logger = (new LoggerService())->getLogger('remotebuzzer');

        self::assertSame([], glob($this->root . '/var/log/*.log'));
        self::assertSame("old line\n", ProtectedStreamHandler::read($logger->getFile()));
        self::assertStringStartsWith(ProtectedStreamHandler::GUARD, (string) file_get_contents($logger->getFile()));
    }
}
