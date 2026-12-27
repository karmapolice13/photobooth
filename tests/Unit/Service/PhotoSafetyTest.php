<?php

namespace Photobooth\Tests\Unit\Service;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use Photobooth\Enum\FolderEnum;
use Photobooth\Image;
use Photobooth\Service\CaptureResultService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\MailService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem as LocalFilesystem;

final class PhotoSafetyTest extends TestCase
{
    private string $root;
    private ?string $previousRoot;
    private array $previousGlobals = [];

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/photobooth-safety-' . bin2hex(random_bytes(6));
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach ([FolderEnum::IMAGES, FolderEnum::TEMP, FolderEnum::KEYING] as $folder) {
            mkdir($folder->absolute(), 0700, true);
        }
        mkdir($this->root . '/var/run', 0700, true);

        foreach ([ConfigurationService::class, LoggerService::class] as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
        }
        $this->configure('mail-adresses');
        $GLOBALS[LoggerService::class] = new LoggerService();
    }

    protected function tearDown(): void
    {
        foreach ($this->previousGlobals as $class => $instance) {
            if ($instance === null) {
                unset($GLOBALS[$class]);
            } else {
                $GLOBALS[$class] = $instance;
            }
        }
        PathUtility::$rootPathCache = $this->previousRoot;
        (new LocalFilesystem())->remove($this->root);
    }

    private function configure(string $mailFile): void
    {
        $configuration = $this->createStub(ConfigurationService::class);
        $configuration->method('getConfiguration')->willReturn([
            'dev' => ['loglevel' => 0],
            'mail' => ['file' => $mailFile],
        ]);
        $GLOBALS[ConfigurationService::class] = $configuration;
    }

    public function testRepeatedCaptureIdTakesOnePhoto(): void
    {
        $service = new CaptureResultService();
        $shots = 0;
        $capture = static function () use (&$shots): array {
            return ['success' => 'image', 'file' => 'photo' . ++$shots . '.jpg'];
        };

        $first = $service->run('0123456789abcdef', $capture);
        self::assertSame($first, $service->run('0123456789abcdef', $capture));
        self::assertSame('photo2.jpg', $service->run('fedcba9876543210', $capture)['file']);
        self::assertSame(2, $shots);
    }

    public function testFailedCaptureCanBeRetriedWithTheSameId(): void
    {
        $service = new CaptureResultService();
        try {
            $service->run('0123456789abcdef', static fn (): array => throw new \Exception('camera busy'));
            self::fail('The camera error should reach the caller.');
        } catch (\Exception $e) {
            self::assertSame('camera busy', $e->getMessage());
        }
        self::assertSame(['file' => 'a.jpg'], $service->run('0123456789abcdef', static fn (): array => ['file' => 'a.jpg']));
    }

    public function testInvalidCaptureIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new CaptureResultService())->run('../../etc/passwd-long', static fn (): array => []);
    }

    public function testOnlyRepeatedProcessingReturnsTheEarlierResult(): void
    {
        $service = new CaptureResultService();
        $request = ['style' => 'photo', 'filter' => 'plain'];
        $before = microtime(true);
        self::assertNull($service->findProcessed('a.jpg', $request, $before, false));

        $service->rememberProcessed('a.jpg', $request, ['file' => 'a.jpg']);
        $after = microtime(true) + 1;

        self::assertSame(['file' => 'a.jpg'], $service->findProcessed('a.jpg', $request, $before, true), 'Sent before the first one was done');
        self::assertSame(['file' => 'a.jpg'], $service->findProcessed('a.jpg', $request, $after, false), 'The original is gone');
        self::assertNull($service->findProcessed('a.jpg', $request, $after, true), 'A new request');
        self::assertNull($service->findProcessed('a.jpg', ['filter' => 'grayscale'] + $request, $before, false));
        self::assertNull($service->findProcessed('b.jpg', $request, $before, false));
    }

    public function testLockKeepsAllFilesOfACollageTogether(): void
    {
        $lock = FileLock::acquireForPhoto('20260101_120000.jpg');
        $files = glob($this->root . '/var/run/photo-*.lock') ?: [];
        self::assertCount(1, $files);
        $other = fopen($files[0], 'c');
        self::assertIsResource($other);
        self::assertFalse(flock($other, LOCK_EX | LOCK_NB));

        $lock->release();
        self::assertTrue(flock($other, LOCK_EX | LOCK_NB));
        fclose($other);

        // Released at the end of the variable's life, and the same file is used again.
        FileLock::acquireForPhoto('20260101_120000.jpg');
        FileLock::acquireForPhoto('20260101_120000.mp4');
        self::assertSame($files, glob($this->root . '/var/run/photo-*.lock'));
    }

    public function testDateNamesNeverRepeat(): void
    {
        $names = [];
        for ($i = 0; $i < 20; $i++) {
            $names[] = Image::createUniqueFilename('dateformatted', '.jpg', $i % 2 === 0 ? '' : 'event_');
        }
        self::assertCount(20, array_unique($names));
        self::assertMatchesRegularExpression('/^\d{8}_\d{6}\.jpg$/', $names[0]);
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/^(event_)?\d{8}_\d{6}(_\d+)?\.jpg$/', $name);
        }
    }

    public function testDateNameSkipsAnUnfinishedCollage(): void
    {
        // Occupy the next seconds, because the clock may advance during the test.
        for ($i = 0; $i < 5; $i++) {
            touch(FolderEnum::TEMP->absolute() . '/' . date('Ymd_His', time() + $i) . '-0.jpg');
        }
        self::assertStringEndsWith('_2.jpg', Image::createUniqueFilename('dateformatted'));
    }

    public function testOldMailListIsMovedOutOfPublicReach(): void
    {
        $old = FolderEnum::DATA->absolute() . '/mail-adresses.txt';
        file_put_contents($old, '["first@example.com","second@example.com"]');

        $service = new MailService();
        $service->addRecipientToDatabase('second@example.com');
        $service->addRecipientToDatabase('third@example.com');

        self::assertFileDoesNotExist($old);
        self::assertSame(3, $service->countRecipients());
        self::assertStringStartsWith('<?php exit; ?>', (string) file_get_contents($service->databaseFile));

        $service->resetDatabase();
        self::assertSame(0, $service->countRecipients());
    }

    public function testMailMigrationLeavesTheImageDatabaseAlone(): void
    {
        $this->configure('db');
        $database = FolderEnum::DATA->absolute() . '/db.txt';
        file_put_contents($database, '["20260101_120000.jpg"]');

        self::assertSame(0, (new MailService())->countRecipients());
        self::assertSame('["20260101_120000.jpg"]', file_get_contents($database));
    }

    public function testFailedUploadIsReportedWithoutThrowing(): void
    {
        $photo = $this->root . '/photo.jpg';
        file_put_contents($photo, 'photo');
        $adapter = $this->createStub(FilesystemAdapter::class);
        $adapter->method('write')->willThrowException(UnableToWriteFile::atLocation('images/photo.jpg', 'offline'));

        $service = new class (new Filesystem($adapter)) extends RemoteStorageService {
            public function __construct(Filesystem $filesystem)
            {
                $this->config = ['folder' => 'photobooth', 'title' => 'party', 'create_webpage' => false];
                $this->logger = LoggerService::getInstance()->getLogger('remotestorage');
                $this->filesystem = $filesystem;
            }
        };

        self::assertFalse($service->uploadPhoto('photo.jpg', $photo, $photo));
        self::assertStringContainsString('offline', (string) file_get_contents($this->root . '/var/log/remotestorage.log.php'));
    }
}
