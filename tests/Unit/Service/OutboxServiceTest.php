<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPMailer\PHPMailer\PHPMailer;
use Photobooth\Enum\FolderEnum;
use Photobooth\Enum\MailSecurityTypeEnum;
use Photobooth\Exception\RecipientRejectedException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\MailService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ProtectedJsonFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class OutboxServiceTest extends TestCase
{
    private string $root;
    private ?string $previousRoot;
    private array $previousGlobals = [];
    /** @var string[] */
    private array $sent = [];
    private ?\Throwable $ftpError = null;
    private ?\Throwable $mailError = null;
    private string $folder = 'booth/party';
    private OutboxService $outbox;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/photobooth-outbox-' . bin2hex(random_bytes(6));
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach ([FolderEnum::IMAGES, FolderEnum::THUMBS, FolderEnum::VAR] as $folder) {
            mkdir($folder->absolute(), 0700, true);
        }
        foreach ([ConfigurationService::class, LoggerService::class] as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
        }
        $this->configure();
        $GLOBALS[LoggerService::class] = new LoggerService();

        $remoteStorage = $this->createStub(RemoteStorageService::class);
        $remoteStorage->method('getStorageFolder')->willReturnCallback(fn (): string => $this->folder);
        $remoteStorage->method('upload')->willReturnCallback(function (string $name, string $image, string $thumb, string $folder): void {
            $this->record('upload ' . $folder . '/' . $name, $this->ftpError);
        });
        $remoteStorage->method('deletePhoto')->willReturnCallback(function (string $name, string $folder): void {
            $this->record('delete ' . $folder . '/' . $name, $this->ftpError);
        });
        $mail = $this->createStub(MailService::class);
        $mail->method('sendPhoto')->willReturnCallback(function (string $recipient): void {
            $this->record('mail ' . $recipient, $this->mailError);
        });
        $this->outbox = new OutboxService($remoteStorage, $mail);

        foreach (['a.jpg', 'b.jpg'] as $file) {
            file_put_contents(FolderEnum::IMAGES->absolute() . '/' . $file, 'photo');
        }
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
        (new Filesystem())->remove($this->root);
    }

    private function configure(bool $ftp = true): void
    {
        $configuration = $this->createStub(ConfigurationService::class);
        $configuration->method('getConfiguration')->willReturn([
            'dev' => ['loglevel' => 0],
            'ftp' => ['enabled' => $ftp],
            'mail' => ['enabled' => true, 'file' => '', 'host' => 'localhost', 'username' => '', 'password' => '', 'secure' => MailSecurityTypeEnum::SSL, 'port' => 25, 'fromAddress' => 'booth@example.com', 'fromName' => 'Booth', 'subject' => 'Photo', 'text' => 'Hello', 'is_html' => false, 'alt_text' => ''],
        ]);
        $GLOBALS[ConfigurationService::class] = $configuration;
    }

    private function record(string $action, ?\Throwable $error): void
    {
        $this->sent[] = $action;
        if ($error !== null) {
            throw $error;
        }
    }

    private function makeEverythingDue(): void
    {
        foreach (array_keys($this->outbox->getJobs()) as $id) {
            (new ProtectedJsonFile($this->root . '/var/outbox/' . $id . '.php'))->update(static fn (array $job): array => ['next' => 0] + $job);
        }
    }

    public function testJobsAreSentOnceInOrder(): void
    {
        self::assertTrue($this->outbox->addUpload('a.jpg'));
        self::assertTrue($this->outbox->addMail('guest@example.com', 'a.jpg'));
        self::assertTrue($this->outbox->addUpload('b.jpg'));
        $this->outbox->process();
        $this->outbox->process();

        self::assertSame(['upload booth/party/a.jpg', 'mail guest@example.com', 'upload booth/party/b.jpg'], $this->sent);
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testDeadConnectionIsTriedOnceAndDoesNotStopMails(): void
    {
        $this->ftpError = new \RuntimeException('offline');
        $this->outbox->addUpload('a.jpg');
        $this->outbox->addUpload('b.jpg');
        $this->outbox->addMail('guest@example.com', 'a.jpg');
        $this->outbox->process();

        self::assertSame(['upload booth/party/a.jpg', 'mail guest@example.com'], $this->sent);
        self::assertSame([1, 0], array_column($this->outbox->getJobs(), 'attempts'));

        $this->sent = [];
        $this->ftpError = null;
        $this->outbox->process();
        self::assertSame(['upload booth/party/b.jpg'], $this->sent, 'The failed job waits for its next try.');
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testWaitGrowsUpToFiveMinutesAndUploadsNeverGiveUp(): void
    {
        $this->ftpError = new \RuntimeException('offline');
        $this->outbox->addUpload('a.jpg');
        $waits = [];
        for ($try = 0; $try < 40; $try++) {
            $this->makeEverythingDue();
            $this->outbox->process();
            $waits[] = (int) round((array_values($this->outbox->getJobs())[0]['next'] - time()) / 10) * 10;
        }

        self::assertSame([30, 60, 120, 240, 300, 300], array_slice($waits, 0, 6));
        self::assertSame(300, end($waits));
        self::assertSame(1, $this->outbox->countPending());
    }

    public function testRejectedAddressGivesUpWithoutHoldingUpOthers(): void
    {
        $this->mailError = new RecipientRejectedException('SMTP Error: guest@example.com unknown');
        $this->outbox->addMail('guest@example.com', 'a.jpg');
        $this->outbox->addMail('other@example.com', 'a.jpg');
        $this->outbox->process();
        self::assertSame(['mail guest@example.com', 'mail other@example.com'], $this->sent);
        for ($try = 0; $try < 12; $try++) {
            $this->makeEverythingDue();
            $this->outbox->process();
        }

        self::assertCount(20, $this->sent);
        self::assertSame(0, $this->outbox->countPending());
        self::assertSame([true, true], array_column($this->outbox->getJobs(), 'failed'));
        self::assertStringNotContainsString('guest@example.com', array_values($this->outbox->getJobs())[0]['error']);
        self::assertStringNotContainsString('@example.com', (string) file_get_contents($this->root . '/var/log/outbox.log.php'));
    }

    public function testStaffCanRetryEverythingAtOnce(): void
    {
        $this->ftpError = new \RuntimeException('offline');
        $this->mailError = new RecipientRejectedException('unknown');
        $this->outbox->addUpload('a.jpg');
        $this->outbox->addMail('guest@example.com', 'a.jpg');
        for ($try = 0; $try < 10; $try++) {
            $this->makeEverythingDue();
            $this->outbox->process();
        }
        self::assertSame([false, true], array_column($this->outbox->getJobs(), 'failed'));

        $this->sent = [];
        $this->ftpError = $this->mailError = null;
        $lock = fopen($this->root . '/var/outbox.lock', 'c');
        self::assertIsResource($lock);
        flock($lock, LOCK_EX);
        self::assertFalse($this->outbox->makeDue(), 'A running request must not send anything twice.');
        fclose($lock);

        self::assertTrue($this->outbox->makeDue());
        self::assertSame([], $this->sent);
        $this->outbox->process();
        self::assertSame(['upload booth/party/a.jpg', 'mail guest@example.com'], $this->sent);
        self::assertSame([], $this->outbox->getJobs());
    }

    public function testDeletedPhotoIsNotSentAndIsRemovedRemotely(): void
    {
        $this->outbox->addUpload('a.jpg');
        $this->outbox->addMail('guest@example.com', 'a.jpg');
        unlink(FolderEnum::IMAGES->absolute() . '/a.jpg');
        $this->outbox->addDeletion('a.jpg');
        $this->outbox->process();

        self::assertSame(['delete booth/party/a.jpg'], $this->sent);
        self::assertSame([], $this->outbox->getJobs());
    }

    public function testPhotoOfAnEarlierEventKeepsItsFolder(): void
    {
        $this->outbox->addUpload('a.jpg');
        $this->folder = 'booth/next-party';
        $this->outbox->addUpload('b.jpg');
        $this->outbox->process();

        self::assertSame(['upload booth/party/a.jpg', 'upload booth/next-party/b.jpg'], $this->sent);
    }

    public function testDisabledUploadsWaitAndResetClearsThem(): void
    {
        $this->configure(ftp: false);
        $this->outbox->addUpload('a.jpg');
        $this->outbox->addMail('guest@example.com', 'a.jpg');
        $this->outbox->clear([OutboxService::TYPE_MAIL]);
        $this->outbox->process();

        self::assertSame([], $this->sent);
        self::assertSame(1, $this->outbox->countPending());
        $this->outbox->clear([OutboxService::TYPE_UPLOAD]);
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testSecondRequestDoesNotSendAtTheSameTime(): void
    {
        $this->outbox->addUpload('a.jpg');
        $lock = fopen($this->root . '/var/outbox.lock', 'c');
        self::assertIsResource($lock);
        flock($lock, LOCK_EX);
        $this->outbox->process();
        self::assertSame([], $this->sent);
        fclose($lock);
        $this->outbox->process();
        self::assertCount(1, $this->sent);
    }

    public function testDamagedJobDoesNotStopTheOthers(): void
    {
        $this->outbox->addUpload('a.jpg');
        file_put_contents($this->root . '/var/outbox/job-0-broken.php', 'broken');
        $this->outbox->process();

        self::assertSame(['upload booth/party/a.jpg'], $this->sent);
    }

    public function testMailIsCompleteAndOnlyRecipientErrorsCountAsRejected(): void
    {
        $mailer = new class (true) extends PHPMailer {
            public ?int $errorCode = null;

            public function postSend(): bool
            {
                if ($this->errorCode !== null) {
                    throw new \PHPMailer\PHPMailer\Exception('refused', $this->errorCode);
                }

                return true;
            }
        };
        $service = new class ($mailer) extends MailService {
            public function __construct(private readonly PHPMailer $mailer)
            {
            }

            protected function createMailer(): PHPMailer
            {
                return $this->mailer;
            }
        };
        $photo = FolderEnum::IMAGES->absolute() . '/a.jpg';
        $service->sendPhoto('guest@example.com', $photo, 'job-1');
        self::assertSame(PHPMailer::ENCRYPTION_SMTPS, $mailer->SMTPSecure);
        $message = $mailer->getSentMIMEMessage();
        self::assertStringContainsString('Message-ID: <job-1@example.com>', $message);
        self::assertStringContainsString('To: guest@example.com', $message);
        self::assertStringContainsString('filename=a.jpg', $message);

        $mailer->errorCode = PHPMailer::STOP_CRITICAL;
        try {
            $service->sendPhoto('guest@example.com', $photo, 'job-1');
            self::fail('A failed connection must be reported.');
        } catch (\PHPMailer\PHPMailer\Exception) {
        }
        $mailer->errorCode = PHPMailer::STOP_CONTINUE;
        $this->expectException(RecipientRejectedException::class);
        $service->sendPhoto('guest@example.com', $photo, 'job-1');
    }
}
