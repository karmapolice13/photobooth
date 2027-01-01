<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Exception\CashException;
use Photobooth\Service\CashService;
use Photobooth\Utility\CountStore;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CashServiceTest extends TestCase
{
    private const START = ['page' => 'start', 'camera' => true];

    private ?string $oldRoot;
    private string $root;
    private int $now;
    private CashService $cash;

    protected function setUp(): void
    {
        $this->oldRoot = PathUtility::$rootPathCache ?? null;
        $this->root = sys_get_temp_dir() . '/pb-cash-' . bin2hex(random_bytes(5)) . '/';
        foreach (['data/counts', 'var/run', 'config', 'private'] as $directory) {
            mkdir($this->root . $directory, 0775, true);
        }
        PathUtility::$rootPathCache = $this->root;
        $this->now = (int) strtotime('2027-01-02 15:00:00');
        $this->cash = $this->create();
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->oldRoot;
        (new Filesystem())->remove($this->root);
    }

    /**
     * @param array<string, mixed> $cash
     */
    private function create(array $cash = []): CashService
    {
        $config = [
            'cash' => $cash + ['enabled' => true, 'price' => 150, 'extra_price' => 50, 'max_prints' => 3],
            'print' => ['limit' => 0, 'session_limit' => 0],
        ];

        return new CashService($config, fn (): int => $this->now);
    }

    /**
     * @return iterable<string, array{int, int, int|null, 3?: int}>
     */
    public static function provideAmounts(): iterable
    {
        yield 'nothing' => [0, 0, 150];
        yield 'not enough' => [100, 0, 50];
        yield 'exact' => [150, 1, 50];
        yield 'a part of the next print' => [170, 1, 30];
        yield 'one more' => [200, 2, 50];
        yield 'all' => [250, 3, null];
        yield 'too much' => [1000, 3, null];
        yield 'no extra prints' => [1000, 1, null, 0];
    }

    #[DataProvider('provideAmounts')]
    public function testMoneyBecomesPrints(int $paid, int $prints, ?int $missing, int $extra = 50): void
    {
        self::assertSame(['prints' => $prints, 'missing' => $missing], CashService::calculate($paid, 150, $extra, 3));
    }

    public function testVisitUsesTheCreditAndTakesMoreMoney(): void
    {
        $this->cash->insert(CashService::BILL, 100, 'a');
        self::assertSame(0, $this->cash->getPaidPrints('guest'));
        try {
            $this->cash->startVisit('guest', 0);
            self::fail('Started without enough money.');
        } catch (CashException $e) {
            self::assertSame(CashException::PAYMENT, $e->reason);
        }
        self::assertSame(100, $this->cash->getStatus(self::START)['credit']);

        $this->cash->insert(CashService::BILL, 50, 'b');
        self::assertTrue($this->cash->startVisit('guest', 0));
        self::assertFalse($this->cash->startVisit('guest', 0), 'The same guest pays once.');
        self::assertSame(1, $this->cash->getPaidPrints('guest'));
        self::assertSame(0, $this->cash->getPaidPrints('phone'));

        $this->cash->markMade();
        $this->cash->insert(CashService::COIN, 20, 'c');
        self::assertSame(30, $this->cash->getStatus(['page' => 'result', 'camera' => true])['missing']);
        $this->cash->insert(CashService::BILL, 50, 'd');
        self::assertSame(2, $this->cash->getPaidPrints('guest'));
        $this->cash->endVisit('guest');
        $status = $this->cash->getStatus(self::START);
        self::assertSame([0, false, 150], [$status['credit'], $status['visit'], $status['missing']]);
    }

    public function testSamePaymentCountsOnce(): void
    {
        self::assertTrue($this->cash->insert(CashService::BILL, 100, 'board-1:7'));
        self::assertFalse($this->cash->insert(CashService::BILL, 100, 'board-1:7'));
        self::assertSame(100, $this->cash->getReport()['box']['amount']);
        self::assertSame(100, $this->cash->getReport()['credit']);
    }

    public function testVisitWithoutStripGivesTheMoneyBack(): void
    {
        $this->cash->insert(CashService::BILL, 200, 'a');
        $this->cash->startVisit('guest', 0);
        self::assertTrue($this->cash->getStatus(self::START)['visit'], 'A late request of the start page must not end it.');
        $this->now += 11;
        $status = $this->cash->getStatus(self::START);
        self::assertSame([200, false, 2], [$status['credit'], $status['visit'], $status['prints']]);
        self::assertSame(0, $this->cash->getReport()['days'][0]['visits']);
    }

    public function testSecondWindowDoesNotEndTheVisit(): void
    {
        $this->cash->insert(CashService::BILL, 200, 'a');
        $this->cash->startVisit('guest', 0);
        for ($i = 0; $i < 5; $i++) {
            $this->now += 5;
            $this->cash->getStatus(['page' => 'photos', 'camera' => true]);
            $status = $this->cash->getStatus(self::START);
            self::assertSame([true, 'busy'], [$status['visit'], $status['refused']]);
        }
        self::assertSame(2, $this->cash->getPaidPrints('guest'));
        $this->now += 10;
        self::assertFalse($this->cash->getStatus(self::START)['visit']);
    }

    public function testUsedVisitNeedsANewPayment(): void
    {
        $this->cash->insert(CashService::BILL, 200, 'a');
        $this->cash->startVisit('guest', 0);
        $this->cash->markMade();
        self::assertFalse($this->cash->startVisit('guest', 1), 'One of two paid prints is left.');
        try {
            $this->cash->startVisit('guest', 2);
            self::fail('A third print was free.');
        } catch (CashException $e) {
            self::assertSame(CashException::PAYMENT, $e->reason);
        }
        self::assertSame(2, $this->cash->getPaidPrints('guest'), 'The refused start changes nothing.');
    }

    public function testVisitMovesToANewSession(): void
    {
        $this->cash->insert(CashService::BILL, 200, 'a');
        $this->cash->startVisit('old', 0);
        $this->cash->moveVisit('old', 'new');
        $this->cash->endVisit('old');
        self::assertSame([0, 2], [$this->cash->getPaidPrints('old'), $this->cash->getPaidPrints('new')]);
    }

    public function testNewPricesDoNotChangeAnOpenVisit(): void
    {
        $this->cash->insert(CashService::BILL, 200, 'a');
        $this->cash->startVisit('guest', 0);
        self::assertSame(2, $this->create(['price' => 500])->getPaidPrints('guest'));
    }

    public function testMachineTakesMoneyOnlyWhenItHelps(): void
    {
        self::assertSame('page', $this->cash->getStatus()['refused']);
        self::assertNull($this->cash->getStatus(self::START)['refused']);
        self::assertNull($this->cash->getStatus()['refused'], 'The page told that it is there.');
        self::assertSame('camera', $this->cash->getStatus(['page' => 'start', 'camera' => false])['refused']);
        self::assertSame('busy', $this->cash->getStatus(['page' => 'photos', 'camera' => true])['refused']);
        self::assertSame('off', $this->create(['enabled' => false])->getStatus(self::START)['refused']);
        $this->cash->insert(CashService::BILL, 500, 'a');
        self::assertSame('enough', $this->cash->getStatus(self::START)['refused']);
        $this->now += 16;
        self::assertSame('page', $this->cash->getStatus()['refused']);
    }

    public function testTestMoneyIsNotInTheBox(): void
    {
        $this->cash->insertTest(100, 'test:1');
        self::assertSame(50, $this->cash->give());
        self::assertSame(1, $this->cash->getStatus(self::START)['prints']);
        $report = $this->cash->getReport();
        self::assertSame(['since' => null, 'amount' => 0], $report['box']);
        self::assertSame([0, 100, 50], [$report['days'][0]['amount'], $report['days'][0]['test'], $report['days'][0]['given']]);

        $this->cash->getStatus(['page' => 'photos', 'camera' => true]);
        $this->expectExceptionObject(new CashException(CashException::REFUSED, 'busy'));
        $this->cash->insertTest(100, 'test:2');
    }

    public function testEmptyBoxKeepsNewMoneyAndTheDays(): void
    {
        $this->cash->insert(CashService::BILL, 100, 'a');
        $this->cash->insert(CashService::COIN, 10, 'b');
        $this->cash->emptyBox(100);
        $report = $this->cash->getReport();
        self::assertSame(10, $report['box']['amount']);
        self::assertSame([['at' => $this->now, 'amount' => 100]], $report['emptied']);
        self::assertSame(['day' => '2027-01-02', 'amount' => 110, 'bills' => [100 => 1], 'coins' => [10 => 1], 'visits' => 0, 'given' => 0, 'test' => 0], $report['days'][0]);
        self::assertSame(110, $this->cash->clearCredit());
        self::assertSame(0, $this->cash->getReport()['credit']);

        $this->expectExceptionObject(new CashException(CashException::CHANGED));
        $this->cash->emptyBox(11);
    }

    public function testWrongMoneyIsRefused(): void
    {
        foreach ([['bill', 0, 'a'], ['bill', 5000, 'a'], ['card', 100, 'a'], ['bill', 100, ''], ['bill', 100, 'a b']] as $money) {
            try {
                $this->cash->insert(...$money);
                self::fail('Took ' . json_encode($money));
            } catch (CashException $e) {
                self::assertSame(CashException::AMOUNT, $e->reason);
            }
        }
        self::assertSame(0, $this->cash->getReport()['credit']);
    }

    public function testDamagedFileIsKeptAndTheBoothGoesOn(): void
    {
        file_put_contents(CountStore::getPath('cash'), 'x');
        self::assertSame(0, $this->cash->getStatus(self::START)['credit']);
        self::assertCount(1, (array) glob($this->root . 'data/counts/cash-damaged-*.php'));
        $this->cash->insert(CashService::BILL, 100, 'a');
        self::assertSame(100, $this->create()->getReport()['credit']);
    }
}
