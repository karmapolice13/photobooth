<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DailySummaryService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\PaperCounterService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\CountStore;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The paper counter and the daily summary, also when something goes wrong.
 */
final class BoothCountsTest extends TestCase
{
    private const SESSION = 'guest';

    private string $root;
    private ?string $previousRoot;
    private string $previousZone;
    /** @var array<string, mixed> */
    private array $previousGlobals = [];
    private \DateTimeImmutable $now;
    private PaperCounterService $paper;
    private DailySummaryService $summary;
    private PrintManagerService $prints;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->previousZone = date_default_timezone_get();
        $this->root = sys_get_temp_dir() . '/pb-counts-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/data', 0700, true);
        mkdir($this->root . '/var/run', 0700, true);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach ([ConfigurationService::class, LoggerService::class] as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
        }
        $configuration = $this->createStub(ConfigurationService::class);
        $configuration->method('getConfiguration')->willReturn(['dev' => ['loglevel' => 0]]);
        $GLOBALS[ConfigurationService::class] = $configuration;
        $GLOBALS[LoggerService::class] = new LoggerService();

        $this->now = new \DateTimeImmutable('2026-12-31 23:59:50');
        $this->paper = new PaperCounterService();
        $this->summary = new DailySummaryService(fn (): \DateTimeImmutable => $this->now);
        $this->prints = new PrintManagerService($this->paper, $this->summary);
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
        date_default_timezone_set($this->previousZone);
        (new Filesystem())->remove($this->root);
    }

    private function print(string $id, int $copies): void
    {
        $lock = FileLock::acquire(PrintManagerService::LOCK);
        self::assertTrue($this->prints->recordPrint('strip.jpg', $id, $copies, 0, self::SESSION, true));
        $lock->release();
    }

    private function sheets(string $from = '2026-01-01', string $to = '2027-12-31'): int
    {
        return $this->summary->getSummary($from, $to)['totals']['sheets'];
    }

    private function log(): string
    {
        return (string) @file_get_contents($this->root . '/var/log/main.log.php');
    }

    public function testCounterIsOffUntilStaffEnterANumberAndNeverGoesBelowZero(): void
    {
        self::assertSame(['state' => 'off', 'sheets' => null, 'warning' => 20, 'damaged' => false], $this->paper->getStatus());
        $this->print('a', 2);
        self::assertSame('off', $this->paper->getStatus()['state']);
        self::assertSame(2, $this->sheets(), 'Counted while the counter is off');

        self::assertSame('low', $this->paper->setSheets(5)['state']);
        self::assertSame('ok', $this->paper->setWarning(3)['state']);
        $this->print('b', 2);
        self::assertSame(['state' => 'low', 'sheets' => 3, 'warning' => 3, 'damaged' => false], $this->paper->getStatus());
        $this->print('c', 2);
        $this->print('d', 2);
        self::assertSame(['state' => 'empty', 'sheets' => 0, 'warning' => 3, 'damaged' => false], $this->paper->getStatus());
        self::assertSame(8, $this->sheets());

        self::assertSame(['state' => 'off', 'sheets' => null, 'warning' => 3, 'damaged' => false], $this->paper->turnOff());
        $this->print('e', 1);
        self::assertSame('off', $this->paper->getStatus()['state']);
        self::assertSame('', $this->log());
    }

    public function testTheLockGetsAMarkOnlyWhileStaffHaveToDoSomething(): void
    {
        self::assertFalse($this->paper->needsStaff(), 'Off');
        $this->paper->setSheets(21);
        self::assertFalse($this->paper->needsStaff());
        $this->print('a', 1);
        self::assertTrue($this->paper->needsStaff(), 'Low');
        $this->paper->setSheets(0);
        self::assertTrue($this->paper->needsStaff(), 'Empty');
        $this->paper->turnOff();
        self::assertFalse($this->paper->needsStaff());

        file_put_contents(CountStore::getPath('paper'), 'broken');
        self::assertTrue($this->paper->needsStaff(), 'The number has to be entered again');
        self::assertSame('', $this->log());
    }

    public function testATakenBackPrintGivesBackWhatItTookOnce(): void
    {
        $this->paper->setSheets(1);
        $this->print('a', 2);
        // Midnight passes before the page reports the failure.
        $this->now = $this->now->modify('+20 seconds');
        self::assertFalse($this->prints->undoPrint('b', self::SESSION));
        self::assertTrue($this->prints->undoPrint('a', self::SESSION));
        self::assertFalse($this->prints->undoPrint('a', self::SESSION));
        self::assertSame(1, $this->paper->getStatus()['sheets'], 'Only one sheet was subtracted');
        self::assertSame([], $this->summary->getSummary('2026-12-01', '2027-01-31')['days']);
    }

    public function testATakenBackPrintDoesNotChangeANewLoad(): void
    {
        $this->paper->setSheets(10);
        $this->print('a', 2);
        $this->paper->setSheets(100);
        self::assertTrue($this->prints->undoPrint('a', self::SESSION));
        self::assertSame(100, $this->paper->getStatus()['sheets']);

        $this->print('b', 2);
        $this->paper->turnOff();
        self::assertTrue($this->prints->undoPrint('b', self::SESSION));
        self::assertSame('off', $this->paper->getStatus()['state']);
        self::assertSame(0, $this->sheets());
    }

    public function testPrintsFromBeforeTheUpdateCanStillBeTakenBack(): void
    {
        $this->paper->setSheets(10);
        $this->print('a', 1);
        $file = $this->root . '/var/run/print_sessions.php';
        file_put_contents($file, preg_replace('/,"counted":\{.*?\}\}/', '', (string) file_get_contents($file)));
        self::assertStringNotContainsString('counted', (string) file_get_contents($file));
        self::assertTrue($this->prints->undoPrint('a', self::SESSION));
        self::assertSame(9, $this->paper->getStatus()['sheets']);
    }

    public function testResettingThePrintLimitKeepsTheCounts(): void
    {
        $this->paper->setSheets(10);
        $this->print('a', 2);
        self::assertTrue($this->prints->resetCounter());
        $this->print('b', 1);
        $this->prints->resetPrint();
        self::assertSame(0, $this->prints->getPrintCountFromDB());
        self::assertSame(7, $this->paper->getStatus()['sheets']);
        self::assertSame(3, $this->sheets());
    }

    public function testADamagedCounterDoesNotStopPrints(): void
    {
        $this->paper->setSheets(10);
        foreach (['', "\0\0\0\0", "<?php exit; ?>\n{\"sheets\":1"] as $content) {
            file_put_contents(CountStore::getPath('paper'), $content);
            self::assertSame(['state' => 'off', 'sheets' => null, 'warning' => 20, 'damaged' => true], $this->paper->getStatus());
            $this->print('a', 1);
            try {
                $this->paper->setWarning(5);
                self::fail('The number of sheets is not known.');
            } catch (\DomainException $e) {
                self::assertSame(409, $e->getCode());
            }
        }
        self::assertStringContainsString('A count was lost', $this->log());
        self::assertSame(3, $this->sheets());
        self::assertFalse($this->paper->setSheets(50)['damaged']);
    }

    public function testPrintsAreRecordedWhenNothingCanBeCounted(): void
    {
        file_put_contents($this->root . '/data/counts', 'not a folder');
        $this->print('a', 2);
        self::assertSame(2, $this->prints->getPrintCountFromDB());
        self::assertFalse($this->summary->addStrip(null));
        $this->summary->addRetake();
        self::assertStringContainsString('A count was lost', $this->log());
    }

    public function testDaysFollowTheTimeZoneOfTheBooth(): void
    {
        $summary = new DailySummaryService(static fn (): \DateTimeImmutable => new \DateTimeImmutable('@' . gmmktime(16, 30, 0, 12, 31, 2026))->setTimezone(new \DateTimeZone(date_default_timezone_get())));
        date_default_timezone_set('Asia/Manila');
        self::assertSame('2027-01-01', $summary->getToday());
        $summary->addRetake();
        date_default_timezone_set('Europe/Berlin');
        self::assertSame('2026-12-31', $summary->getToday());
        $summary->addRetake();
        self::assertSame(['2026-12-31', '2027-01-01'], array_column($summary->getSummary('2026-12-01', '2027-01-31')['days'], 'day'));
        self::assertSame((new \DateTimeImmutable())->format('Y-m-d'), (new DailySummaryService())->getToday());
    }

    public function testDesignsKeepTheirNamesAndTheMostChosenIsFirst(): void
    {
        $this->summary->addStrip(['id' => '123', 'name' => 'Old name']);
        $this->summary->addStrip(null);
        $this->now = $this->now->modify('+1 minute');
        $this->summary->addStrip(['id' => '123', 'name' => 'Talâ']);
        $this->summary->addStrip(['id' => 'parol', 'name' => 'Parol']);
        $this->summary->addRetake();

        $result = $this->summary->getSummary('2026-12-31', '2027-01-01');
        self::assertSame([
            ['day' => '2026-12-31', 'strips' => 2, 'sheets' => 0, 'retakes' => 0, 'designs' => [['id' => '123', 'name' => 'Old name', 'strips' => 1]]],
            ['day' => '2027-01-01', 'strips' => 2, 'sheets' => 0, 'retakes' => 1, 'designs' => [['id' => 'parol', 'name' => 'Parol', 'strips' => 1], ['id' => '123', 'name' => 'Talâ', 'strips' => 1]]],
        ], $result['days']);
        self::assertSame(['strips' => 4, 'sheets' => 0, 'retakes' => 1, 'designs' => [['strips' => 2, 'id' => '123', 'name' => 'Talâ'], ['strips' => 1, 'id' => 'parol', 'name' => 'Parol']]], $result['totals']);
        self::assertCount(1, $this->summary->getSummary('2027-01-01', '2027-01-01')['days']);
        self::assertStringStartsWith('<?php exit; ?>', (string) file_get_contents(CountStore::getPath('2026-12')));
        self::assertStringContainsString('denied', (string) file_get_contents($this->root . '/data/counts/.htaccess'));
    }

    public function testADamagedMonthIsSetAsideAndOthersStay(): void
    {
        $this->summary->addRetake();
        $this->now = $this->now->modify('+1 month');
        $this->summary->addRetake();
        file_put_contents(CountStore::getPath('2027-01'), "\0\0\0");
        self::assertSame(['2027-01'], $this->summary->getSummary('2026-12-01', '2027-01-31')['damagedMonths']);

        self::assertTrue($this->summary->addStrip(null));
        self::assertCount(1, glob($this->root . '/data/counts/2027-01.damaged-*.php') ?: []);
        $result = $this->summary->getSummary('2026-12-01', '2027-01-31');
        self::assertSame([1, 1, ['2027-01']], [$result['totals']['strips'], $result['totals']['retakes'], $result['damagedMonths']]);

        // The month goes on until today, so this is all of it.
        self::assertSame(1, $this->summary->delete('2027-01-01', '2027-01-31'));
        $result = $this->summary->getSummary('2026-12-01', '2027-01-31');
        self::assertSame([0, 1, []], [$result['totals']['strips'], $result['totals']['retakes'], $result['damagedMonths']]);
    }

    public function testDeleteKeepsTheOtherDays(): void
    {
        foreach (['2025-02-28', '2026-11-30', '2026-12-01', '2026-12-02', '2026-12-31'] as $day) {
            $this->now = new \DateTimeImmutable($day . ' 12:00');
            $this->summary->addSheets(2);
        }
        self::assertSame(2, $this->summary->delete('2026-11-15', '2026-12-01'));
        self::assertSame(['2025-02-28', '2026-12-02', '2026-12-31'], array_column($this->summary->getSummary('2000-01-01', '2099-12-31')['days'], 'day'));
        self::assertFileDoesNotExist(CountStore::getPath('2026-11'));
        // A late failure of a print from a deleted day
        $this->summary->removeSheets('2026-12-01', 2);
        self::assertSame(6, $this->sheets('2000-01-01'));

        foreach ([['2026-12-02', '2026-12-01'], ['2026-02-30', '2026-12-01'], ['', '2026-12-01'], ["2026-12-01\n", '2026-12-01'], ['../../..', '2026-12-01']] as [$from, $to]) {
            try {
                $this->summary->delete($from, $to);
                self::fail('A wrong range must not delete anything.');
            } catch (\InvalidArgumentException) {
                continue;
            }
        }
        self::assertCount(3, $this->summary->getSummary('2000-01-01', '2099-12-31')['days']);
    }

    public function testCsvOpensInExcelAndNamesCannotStartAFormula(): void
    {
        $names = ['=1+1', '+A1', '-A1', '@SUM(A1)', '  =1+1', "\u{FF1D}1+1", "\u{200B}=1", 'Say "hi", Talâ', 'Same', 'Same', '2-photo'];
        foreach ($names as $number => $name) {
            $this->summary->addStrip(['id' => 'd-' . $number, 'name' => $name]);
        }
        $this->summary->addStrip(null);
        $csv = DailySummaryService::toCsv($this->summary->getSummary('2026-12-01', '2026-12-31'));

        self::assertStringStartsWith("\xEF\xBB\xBFDay,Strips,\"Printed sheets\",\"Photos taken again\",", $csv);
        self::assertStringEndsWith("\r\n", $csv);
        self::assertStringContainsString('"Say ""hi"", Talâ"', $csv);
        $lines = explode("\r\n", rtrim(substr($csv, 3)));
        self::assertCount(2, $lines);
        $header = str_getcsv($lines[0], ',', '"', '');
        $row = str_getcsv($lines[1], ',', '"', '');
        self::assertCount(count($header), $row);
        self::assertSame(['2026-12-31', '12', '0', '0'], array_slice($row, 0, 4));
        self::assertSame('1', end($row), 'The strip without a design');
        foreach (array_slice($names, 0, 7) as $name) {
            self::assertContains("'" . $name, $header);
        }
        self::assertContains('Same (d-8)', $header);
        self::assertContains('Same (d-9)', $header);
        self::assertContains('2-photo', $header);
        self::assertStringEndsWith("design\"\r\n", DailySummaryService::toCsv($this->summary->getSummary('2020-01-01', '2020-01-02')));
    }

    public function testManyRequestsAtOnceLoseNothing(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('Needs pcntl.');
        }
        $this->paper->setSheets(1000);
        $children = [];
        for ($i = 0; $i < 6; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                for ($j = 0; $j < 20; $j++) {
                    $this->paper->take(1);
                    $this->summary->addSheets(1);
                    $this->summary->addStrip(['id' => 'a', 'name' => 'A']);
                }
                // Without the end of PHPUnit
                posix_kill((int) getmypid(), SIGKILL);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        self::assertSame(880, $this->paper->getStatus()['sheets']);
        $totals = $this->summary->getSummary('2026-12-31', '2026-12-31')['totals'];
        self::assertSame([120, 120], [$totals['sheets'], $totals['strips']]);
        self::assertSame([], glob($this->root . '/data/counts/new-*') ?: []);
    }

    public function testLeftoversOfAPowerCutAreRemoved(): void
    {
        $this->paper->setSheets(5);
        file_put_contents($this->root . '/data/counts/new-0123.php', '<?php exit; ?>' . "\n{\"she");
        self::assertSame(5, $this->paper->getStatus()['sheets']);
        self::assertSame([], $this->summary->getSummary('2026-01-01', '2026-12-31')['damagedMonths']);
        $this->paper->setSheets(6);
        self::assertFileDoesNotExist($this->root . '/data/counts/new-0123.php');
    }
}
