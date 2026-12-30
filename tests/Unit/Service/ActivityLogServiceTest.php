<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\LoggerService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ActivityLogServiceTest extends TestCase
{
    private const SERVICES = [ApplicationService::class, ConfigurationService::class, LanguageService::class, LoggerService::class];

    private string $root;
    private ?string $previousRoot;
    /** @var array<string, mixed> */
    private array $previousGlobals = [];
    /** @var array<string, mixed>|null */
    private ?array $previousSession;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->previousSession = $_SESSION ?? null;
        $_SESSION = [];
        $this->root = sys_get_temp_dir() . '/pb activity ä ' . bin2hex(random_bytes(6));
        foreach (['config', 'data', 'resources/lang', 'var'] as $folder) {
            mkdir($this->root . '/' . $folder, 0700, true);
        }
        copy(dirname(__DIR__, 3) . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
        copy(dirname(__DIR__, 3) . '/package.json', $this->root . '/package.json');
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach (self::SERVICES as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
            unset($GLOBALS[$class]);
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
        if ($this->previousSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->previousSession;
        }
        (new Filesystem())->remove($this->root);
    }

    private function path(?string $month = null): string
    {
        return $this->root . '/data/activity/' . ($month ?? date('Y-m')) . '.php';
    }

    /**
     * @return list<string> "by: text", the newest first
     */
    private static function texts(): array
    {
        return array_map(static fn (array $entry): string => $entry['by'] . ': ' . $entry['text'], ActivityLogService::getMonth(date('Y-m'))['entries']);
    }

    public function testEntriesArePlainSentences(): void
    {
        ActivityLogService::add(ActivityLogService::CLEANUP_DELETED, ['count' => 1], ActivityLogService::BOOTH);
        $_SESSION['staff_until'] = time() + 60;
        ActivityLogService::add(ActivityLogService::STAFF_UNLOCKED);
        $_SESSION['auth'] = true;
        ActivityLogService::add(ActivityLogService::USB_COPIED, ['event' => '0a1b2c3d', 'count' => 42]);
        ActivityLogService::add(ActivityLogService::DESIGN_SAVED, ['design' => 'classic']);
        ActivityLogService::add(ActivityLogService::BOOTH_RESET, ['what' => ['photos', 'settings'], 'count' => 7]);
        ActivityLogService::add(ActivityLogService::SUMMARY_DELETED, ['count' => 3]);

        self::assertSame([
            'admin: Days of the Daily Summary deleted: 3 days',
            'admin: Booth reset: photos and gallery, all settings, 7 photos',
            'admin: Strip design saved: classic',
            'admin: Copied to a USB stick: 42 photos, ID 0a1b2c3d',
            'staff: Staff panel opened',
            'booth: Deleted by the photo cleanup: 1 photo',
        ], self::texts());
        self::assertStringStartsWith("<?php exit; ?>\n", (string) file_get_contents($this->path()));
        self::assertStringEqualsFile($this->root . '/data/activity/.htaccess', "Require all denied\n");
    }

    public function testEveryActionAndKindHasAText(): void
    {
        $constants = (new \ReflectionClass(ActivityLogService::class))->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC);
        $names = array_filter(array_map(static fn (\ReflectionClassConstant $constant): mixed => $constant->getValue(), $constants), is_string(...));
        self::assertGreaterThan(25, count($names));
        foreach ($names as $name) {
            $isUser = in_array($name, ['admin', 'staff', 'booth', 'unknown'], true);
            $key = 'activity:' . ($isUser ? 'by_' : '') . $name;
            self::assertNotSame($key, LanguageService::getInstance()->translate($key));
            if (!$isUser) {
                ActivityLogService::add($name, ['count' => 2]);
                self::assertContains(ActivityLogService::getMonth(date('Y-m'))['entries'][0]['kind'], ActivityLogService::KINDS);
            }
        }
    }

    public function testNoSecretAndNoNameGetsIntoTheLog(): void
    {
        $configuration = new ConfigurationService();
        $data = $configuration->getProcessedConfiguration();
        $data['login']['staff_pin'] = '4711';
        $data['login']['password'] = 'geheim-1';
        $data['ftp']['password'] = 'geheim-2';
        $data['print']['limit'] = 987654;
        $data['ui']['season_random'] = true;
        // The Photo Cleanup page has its own entries.
        $data['cleanup']['days'] = 99;
        self::assertTrue($configuration->update($data));
        ActivityLogService::add(ActivityLogService::EVENT_CHANGED, [
            'event' => 'Ana & Ben', 'design' => '../x', 'file' => '20261228_153000.jpg', 'count' => '4711',
            'settings' => ['print.limit=5', ['x']], 'what' => ['geheim-3'], 'ip' => '192.168.0.9',
        ]);

        $content = (string) file_get_contents($this->path());
        self::assertDoesNotMatchRegularExpression('/4711|geheim|987654|Ana|\.jpg|192\.168|limit=/', $content);
        $texts = self::texts();
        self::assertSame('unknown: Event changed', $texts[0]);
        self::assertStringContainsString('Login (Password, Staff PIN)', $texts[1]);
        self::assertStringContainsString('Booth Screens', $texts[1]);
        self::assertStringNotContainsString('leanup', $texts[1]);

        // Saving the same settings again is no change, also with the defaults that the form sends for empty values.
        $configuration = new ConfigurationService();
        $configuration->update($configuration->getProcessedConfiguration());
        $configuration->update($configuration->getShopConfiguration());
        $data = $configuration->getProcessedConfiguration();
        $data['print']['bleed_scale'] = is_int($data['print']['bleed_scale']) ? (float) $data['print']['bleed_scale'] : (int) $data['print']['bleed_scale'];
        $data['ui']['shutter_cheese_img'] = $data['ui']['shutter_cheese_img'] === null ? '' : null;
        $configuration->update($data);
        self::assertCount(2, self::texts());
    }

    public function testWrongPinsWithinAMinuteAreOneEntry(): void
    {
        for ($i = 0; $i < 12; $i++) {
            ActivityLogService::add(ActivityLogService::WRONG_PIN, ['count' => 1]);
        }
        self::assertSame(['unknown: Wrong PIN for the staff panel or the print limit: 12 tries'], self::texts());

        ActivityLogService::add(ActivityLogService::WRONG_LOGIN, ['count' => 1]);
        ActivityLogService::add(ActivityLogService::WRONG_PIN, ['count' => 1]);
        self::assertCount(3, self::texts());

        // Later, it is a new entry.
        $old = date('c', time() - 61);
        file_put_contents($this->path(), "<?php exit; ?>\n" . json_encode(['at' => $old, 'action' => 'wrong_pin', 'by' => 'unknown', 'count' => 1]) . "\n");
        ActivityLogService::add(ActivityLogService::WRONG_PIN, ['count' => 1]);
        self::assertCount(2, self::texts());
    }

    public function testBrokenLinesCostNothingElse(): void
    {
        ActivityLogService::add(ActivityLogService::CLEANUP_ON);
        ActivityLogService::add(ActivityLogService::CLEANUP_DAYS);
        file_put_contents($this->path(), '{"at":"2026-12-0', FILE_APPEND);
        ActivityLogService::add(ActivityLogService::WRONG_PIN, ['count' => 1]);
        file_put_contents($this->path(), json_encode(['at' => date('c'), 'action' => 'wrong_pin', 'by' => '<b>x</b>']) . "\n", FILE_APPEND);

        self::assertCount(3, self::texts());
        self::assertSame(2, ActivityLogService::getMonth(date('Y-m'))['broken']);

        // A power cut can leave zeros. The protection of the file comes back.
        file_put_contents($this->path(), str_repeat("\0", 60));
        ActivityLogService::add(ActivityLogService::CLEANUP_OFF);
        self::assertSame(['unknown: Photo cleanup turned off'], self::texts());
        self::assertStringStartsWith("<?php exit; ?>\n", (string) file_get_contents($this->path()));
    }

    public function testAFullFileStillHasSpaceForWhatNotEverybodyCanDo(): void
    {
        ActivityLogService::add(ActivityLogService::CLEANUP_ON);
        file_put_contents($this->path(), str_repeat(str_repeat('x', 999) . "\n", 1000), FILE_APPEND);
        ActivityLogService::add(ActivityLogService::WRONG_PIN, ['count' => 1]);
        self::assertCount(1, self::texts());
        ActivityLogService::add(ActivityLogService::CLEANUP_OFF);
        self::assertCount(2, self::texts());

        file_put_contents($this->path(), str_repeat(str_repeat('x', 999) . "\n", 1000), FILE_APPEND);
        ActivityLogService::add(ActivityLogService::CLEANUP_ON);
        self::assertCount(2, self::texts());
        self::assertLessThan(2_001_000, filesize($this->path()));
    }

    public function testItNeverThrows(): void
    {
        ActivityLogService::add('nonsense');
        self::assertFileDoesNotExist($this->path());
        // The folder cannot be made.
        file_put_contents($this->root . '/data/activity', 'a file');
        ActivityLogService::add(ActivityLogService::CLEANUP_ON);
        ActivityLogService::removeOld();
        self::assertSame([], self::texts());
        self::assertStringContainsString('An entry of the activity log was lost.', (string) file_get_contents($this->root . '/var/log/main.log.php'));
    }

    public function testALockedFileIsNotWaitedFor(): void
    {
        ActivityLogService::add(ActivityLogService::CLEANUP_ON);
        $handle = fopen($this->path(), 'rb');
        self::assertIsResource($handle);
        flock($handle, LOCK_EX);
        $start = microtime(true);
        ActivityLogService::add(ActivityLogService::CLEANUP_OFF);
        self::assertLessThan(1.0, microtime(true) - $start);
        fclose($handle);
        self::assertCount(1, self::texts());
    }

    public function testMonthsAreRemovedAfterTwoYears(): void
    {
        $month = static fn (int $ago): string => (new \DateTimeImmutable('first day of this month'))->modify('-' . $ago . ' months')->format('Y-m');
        mkdir($this->root . '/data/activity');
        for ($ago = 0; $ago <= 26; $ago++) {
            touch($this->path($month($ago)));
        }
        touch($this->root . '/data/activity/other.php');
        ActivityLogService::removeOld();
        self::assertSame(array_map($month, range(0, 24)), ActivityLogService::getMonths());
        self::assertFileExists($this->root . '/data/activity/other.php');

        // As if the clock had jumped ten years ahead: the only months that are there stay.
        array_map(unlink(...), glob($this->root . '/data/activity/*.php') ?: []);
        for ($ago = 120; $ago < 144; $ago++) {
            touch($this->path($month($ago)));
        }
        ActivityLogService::add(ActivityLogService::CLEANUP_ON);
        ActivityLogService::removeOld();
        self::assertCount(25, ActivityLogService::getMonths());
    }

    public function testCsvCannotStartAFormula(): void
    {
        mkdir($this->root . '/data/activity');
        file_put_contents($this->path('2026-12'), json_encode(['at' => '2026-12-28T15:30:00+08:00', 'action' => '=1+1', 'by' => 'admin']) . "\n");
        self::assertSame("\u{FEFF}Time,Who,Kind,\"What happened\"\r\n\"2026-12-28 15:30:00\",Admin,,'=1+1\r\n", ActivityLogService::toCsv('2026-12'));
    }
}
