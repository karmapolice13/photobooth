<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Configuration\Section\CashConfiguration;
use Photobooth\Exception\CashException;
use Photobooth\Utility\CountStore;
use Photobooth\Utility\DiskSpace;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ProtectedJsonFile;

/**
 * Money of the guests at the booth, see "paying with cash" in docs/workflow.md.
 *
 * Money is credit until the first photo. Then it belongs to the visit, and more money adds prints. A visit that ends
 * without a strip gives its money back as credit. There is one booth, so there is one credit and one visit.
 *
 * data/counts/cash.php holds everything. It is written before anyone is told about the money, so a power cut loses none.
 * The report only counts money in the box: never test money, and never what staff gave.
 *
 * @phpstan-type Visit array{session: string, paid: int, price: int, extra: int, max: int, made: bool, day: string, time: int}
 * @phpstan-type Offer array{prints: int, missing: int|null}
 * @phpstan-type Day array{day: string, amount: int, bills: array<int, int>, coins: array<int, int>, visits: int, given: int, test: int}
 */
final class CashService
{
    public const BILL = 'bill';
    public const COIN = 'coin';
    /** From the buttons of the page Cash Payment. It is credit like other money, but it is not in the box. */
    public const TEST = 'test';
    /** What the page of the booth shows */
    public const PAGES = ['start', 'question', 'photos', 'result'];

    private const FILE = 'cash';
    private const MAX_AMOUNT = 1000;
    private const MAX_CREDIT = 100000;
    /** Payments that came twice are found in the last ones. */
    private const KEPT_IDS = 200;
    private const KEPT_DAYS = 800;
    private const KEPT_BOXES = 60;
    /** A late request of the start page, or a second window with it, must not end the visit of a guest. */
    private const START_SECONDS = 10;
    /** The page tells every few seconds that it is there. */
    private const PAGE_SECONDS = 15;
    private const PAGE_SAVE_SECONDS = 5;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param array<string, mixed> $config All settings, with those of the running event
     * @param (\Closure(): int)|null $clock Only given by tests
     */
    public function __construct(private readonly array $config, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function isOn(array $config): bool
    {
        return (bool) ($config['cash']['enabled'] ?? false);
    }

    /**
     * The money is in front of the booth, so no phone in the network can use it.
     *
     * @param array<string, mixed> $server
     * @throws CashException
     */
    public static function checkBooth(array $server): void
    {
        if (!UnfinishedStripService::isBooth($server)) {
            throw new CashException(CashException::PAYMENT);
        }
    }

    /**
     * How many prints this money pays, and how much is missing for the next one. Null if there is no next one.
     *
     * @return Offer
     */
    public static function calculate(int $paid, int $price, int $extra, int $max): array
    {
        if ($paid < $price) {
            return ['prints' => 0, 'missing' => $price - $paid];
        }
        $prints = $extra > 0 ? min($max, 1 + intdiv($paid - $price, $extra)) : 1;

        return ['prints' => $prints, 'missing' => $extra > 0 && $prints < $max ? $extra - ($paid - $price) % $extra : null];
    }

    /**
     * What the page of the booth shows. "refused" says why the machine takes no money now, or is null.
     *
     * @param array{page: string, camera: bool}|null $page What the page shows now, or null if another page asks
     * @return array{price: int, extra: int, credit: int, prints: int, missing: int|null, visit: bool, refused: string|null}
     */
    public function getStatus(?array $page = null): array
    {
        if ($page !== null) {
            $now = ($this->clock)();
            if ($now - $this->rememberPage($page) >= self::START_SECONDS && $page['page'] === 'start') {
                $this->endVisit(null);
            }
        }
        [$credit, $visit] = CountStore::change(function (): array {
            $data = self::read();

            return [(int) ($data['credit'] ?? 0), $data['visit'] ?? null];
        });
        $offer = $visit === null ? $this->calculateCredit($credit) : self::calculateVisit($visit);

        return [
            'price' => (int) $this->config['cash']['price'],
            'extra' => (int) ($visit['extra'] ?? $this->config['cash']['extra_price']),
            'credit' => $visit === null ? $credit : (int) $visit['paid'],
            'prints' => $offer['prints'],
            'missing' => $offer['missing'],
            'visit' => $visit !== null,
            'refused' => $this->findRefusal($offer, $page ?? $this->readPage(), $visit !== null),
        ];
    }

    /**
     * Money from the machine. It is already in the box, so it always counts, also if the machine should have refused it.
     *
     * @param string $id Names this bill or coin. The same one never counts twice.
     * @return bool False if it was counted before
     */
    public function insert(string $kind, int $amount, string $id): bool
    {
        if (!in_array($kind, [self::BILL, self::COIN, self::TEST], true) || $amount < 1 || $amount > self::MAX_AMOUNT || preg_match('/^[\w:-]{1,64}$/D', $id) !== 1) {
            throw new CashException(CashException::AMOUNT);
        }

        return $this->change(function (array &$data) use ($kind, $amount, $id): bool {
            $ids = (array) ($data['ids'] ?? []);
            if (in_array($id, $ids, true)) {
                return false;
            }
            $data['ids'] = array_slice([...$ids, $id], -self::KEPT_IDS);
            self::addMoney($data, $amount);
            $day = $this->getToday();
            if ($kind === self::TEST) {
                self::count($data, $day, 'test', $amount);
            } else {
                $data['days'][$day][$kind . 's'][$amount] = (int) ($data['days'][$day][$kind . 's'][$amount] ?? 0) + 1;
                $data['box'] ??= ['since' => ($this->clock)(), 'amount' => 0];
                $data['box']['amount'] += $amount;
            }

            return true;
        });
    }

    /**
     * Test money is refused like real money, so the owner can try that, too. It does not need an open page of the booth.
     */
    public function insertTest(int $amount, string $id): void
    {
        $refused = $this->getStatus()['refused'];
        if ($refused !== null && $refused !== 'page') {
            throw new CashException(CashException::REFUSED, $refused);
        }
        $this->insert(self::TEST, $amount, $id);
    }

    /**
     * Before the first photo of a strip. The money pays for this visit now. A guest with a paid print that is not made
     * yet can take another strip for it.
     *
     * @param int $printed How many prints this guest has made
     * @return bool True if it is a new visit, so the prints of the guest count from 0
     * @throws CashException If guests have not paid enough
     */
    public function startVisit(string $session, int $printed): bool
    {
        return $this->change(function (array &$data) use ($session, $printed): bool {
            $visit = $data['visit'] ?? null;
            if ($visit !== null && $visit['session'] === $session && (!$visit['made'] || $printed < self::calculateVisit($visit)['prints'])) {
                return false;
            }
            $this->finish($data);
            $credit = (int) ($data['credit'] ?? 0);
            if ($this->calculateCredit($credit)['prints'] === 0) {
                throw new CashException(CashException::PAYMENT);
            }
            $cash = $this->config['cash'];
            $day = $this->getToday();
            $data['visit'] = ['session' => $session, 'paid' => $credit, 'price' => $cash['price'], 'extra' => $cash['extra_price'], 'max' => $cash['max_prints'], 'made' => false, 'day' => $day, 'time' => ($this->clock)()];
            $data['credit'] = 0;
            self::count($data, $day, 'visits', 1);

            return true;
        });
    }

    /**
     * The strip is ready, so the money is used. Never throws.
     */
    public function markMade(): void
    {
        CountStore::count(self::FILE, static function (): void {
            $data = self::read();
            if (isset($data['visit']) && !$data['visit']['made']) {
                $data['visit']['made'] = true;
                CountStore::write(self::FILE, $data);
            }
        });
    }

    /**
     * @param string|null $session Only the visit of this guest, or null for the one that an open start page has left
     */
    public function endVisit(?string $session): void
    {
        $now = ($this->clock)();
        CountStore::change(function () use ($session, $now): void {
            $data = self::read();
            $visit = $data['visit'] ?? null;
            if ($visit === null || ($session === null ? abs($now - $visit['time']) < self::START_SECONDS : $visit['session'] !== $session)) {
                return;
            }
            $this->finish($data);
            CountStore::write(self::FILE, $data);
        });
    }

    /**
     * The same guest goes on with a new session, for example after the browser was started again.
     */
    public function moveVisit(string $from, string $to): void
    {
        $this->change(function (array &$data) use ($from, $to): void {
            if (($data['visit']['session'] ?? null) === $from) {
                $data['visit']['session'] = $to;
                $data['visit']['time'] = ($this->clock)();
            }
        });
    }

    /**
     * How many prints this guest has paid. 0 without a visit, for example for a phone in the network.
     */
    public function getPaidPrints(string $session): int
    {
        return CountStore::change(static function () use ($session): int {
            $visit = self::read()['visit'] ?? null;

            return $visit !== null && $visit['session'] === $session ? self::calculateVisit($visit)['prints'] : 0;
        });
    }

    /**
     * Staff give a guest what is missing for the next print: a whole visit before the photos, or one more print.
     *
     * @return int The worth of it, 0 if there is no next print
     */
    public function give(): int
    {
        return $this->change(function (array &$data): int {
            $visit = $data['visit'] ?? null;
            $missing = ($visit === null ? $this->calculateCredit((int) ($data['credit'] ?? 0)) : self::calculateVisit($visit))['missing'] ?? 0;
            if ($missing > 0) {
                self::addMoney($data, $missing);
                self::count($data, $this->getToday(), 'given', $missing);
            }

            return $missing;
        });
    }

    /**
     * Staff take away credit that nobody uses, for example of a guest who left. Money in the box stays in the report.
     *
     * @return int How much it was
     */
    public function clearCredit(): int
    {
        return $this->change(static function (array &$data): int {
            $credit = (int) ($data['credit'] ?? 0);
            $data['credit'] = 0;

            return $credit;
        });
    }

    /**
     * The days with money or visits from the newest, the money in the box, and when the box was emptied.
     *
     * @return array{days: list<Day>, box: array{since: int|null, amount: int}, emptied: list<array{at: int, amount: int}>, credit: int}
     */
    public function getReport(): array
    {
        $data = CountStore::change(self::read(...));
        $days = [];
        foreach ($data['days'] ?? [] as $day => $counts) {
            [$bills, $coins] = [(array) ($counts['bills'] ?? []), (array) ($counts['coins'] ?? [])];
            krsort($bills);
            krsort($coins);
            $days[] = [
                'day' => (string) $day,
                'amount' => self::sum($bills) + self::sum($coins),
                'bills' => $bills,
                'coins' => $coins,
                'visits' => (int) ($counts['visits'] ?? 0),
                'given' => (int) ($counts['given'] ?? 0),
                'test' => (int) ($counts['test'] ?? 0),
            ];
        }
        usort($days, static fn (array $a, array $b): int => strcmp($b['day'], $a['day']));

        return [
            'days' => $days,
            'box' => ['since' => $data['box']['since'] ?? null, 'amount' => (int) ($data['box']['amount'] ?? 0)],
            'emptied' => array_reverse(array_values($data['emptied'] ?? [])),
            'credit' => (int) ($data['credit'] ?? 0),
        ];
    }

    /**
     * The owner took the money out of the box.
     *
     * @param int $asked The amount that the page showed. Money that came since stays in the box.
     */
    public function emptyBox(int $asked): void
    {
        $this->change(function (array &$data) use ($asked): void {
            $amount = (int) ($data['box']['amount'] ?? 0);
            if ($asked < 1 || $asked > $amount) {
                throw new CashException(CashException::CHANGED);
            }
            $now = ($this->clock)();
            $data['box'] = ['since' => $now, 'amount' => $amount - $asked];
            $data['emptied'] = array_slice([...($data['emptied'] ?? []), ['at' => $now, 'amount' => $asked]], -self::KEPT_BOXES);
        });
    }

    /**
     * @throws CashException
     */
    public static function saveSettings(bool $isEnabled, ?int $price, ?int $extra, ?int $max): void
    {
        foreach ([
            CashException::PRICE => $price !== null && $price >= 1 && $price <= CashConfiguration::MAX_PRICE,
            CashException::EXTRA_PRICE => $extra !== null && $extra >= 0 && $extra <= CashConfiguration::MAX_PRICE,
            CashException::MAX_PRINTS => $max !== null && $max >= 1 && $max <= CashConfiguration::MAX_PRINTS,
        ] as $reason => $isValid) {
            if (!$isValid) {
                throw new CashException($reason);
            }
        }
        $configuration = new ConfigurationService();
        $old = $configuration->getProcessedConfiguration();
        $cash = ['enabled' => $isEnabled, 'price' => $price, 'extra_price' => $extra, 'max_prints' => $max];
        if (!$configuration->update(['cash' => $cash] + $old, $configuration->getConfigurationRevision())) {
            throw new CashException(CashException::CHANGED);
        }
    }

    /**
     * @param array<string, mixed> $visit
     * @return Offer
     */
    private static function calculateVisit(array $visit): array
    {
        return self::calculate($visit['paid'], $visit['price'], $visit['extra'], $visit['max']);
    }

    /**
     * @return Offer
     */
    private function calculateCredit(int $credit): array
    {
        $cash = $this->config['cash'];

        return self::calculate($credit, $cash['price'], $cash['extra_price'], $cash['max_prints']);
    }

    /**
     * Money for something that the booth cannot do now must not go into the box.
     *
     * @param Offer $offer
     * @param array{page: string, camera: bool}|null $page
     */
    private function findRefusal(array $offer, ?array $page, bool $isVisit): ?string
    {
        $disk = DiskSpace::getStatus();
        $usage = PrintManagerService::getInstance()->getUsage($this->config['print'], null);

        return match (true) {
            !self::isOn($this->config) => 'off',
            $disk !== null && $disk['free'] < DiskSpace::FULL => 'disk',
            $usage['locked'] => 'locked',
            (new PaperCounterService())->getStatus()['state'] === 'empty' => 'paper',
            $page === null => 'page',
            $page['page'] === 'photos', $page['page'] === 'question' => 'busy',
            // The visit before this one ends in a moment.
            $page['page'] === 'start' && $isVisit => 'busy',
            $page['page'] === 'start' && !$page['camera'] => 'camera',
            $offer['missing'] === null => 'enough',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function addMoney(array &$data, int $amount): void
    {
        if (isset($data['visit'])) {
            $data['visit']['paid'] = min(self::MAX_CREDIT, $data['visit']['paid'] + $amount);
        } else {
            $data['credit'] = min(self::MAX_CREDIT, (int) ($data['credit'] ?? 0) + $amount);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function finish(array &$data): void
    {
        $visit = $data['visit'] ?? null;
        unset($data['visit']);
        if ($visit !== null && !$visit['made']) {
            $data['credit'] = min(self::MAX_CREDIT, (int) ($data['credit'] ?? 0) + $visit['paid']);
            self::count($data, $visit['day'], 'visits', -1);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function count(array &$data, string $day, string $name, int $number): void
    {
        $data['days'][$day][$name] = max(0, (int) ($data['days'][$day][$name] ?? 0) + $number);
    }

    /**
     * @param array<int, int> $pieces Number of bills or coins by their value
     */
    private static function sum(array $pieces): int
    {
        $sum = 0;
        foreach ($pieces as $value => $number) {
            $sum += $value * $number;
        }

        return $sum;
    }

    private function getToday(): string
    {
        return date('Y-m-d', ($this->clock)());
    }

    /**
     * @template T
     * @param callable(array<string, mixed>&): T $job
     * @return T
     */
    private function change(callable $job): mixed
    {
        return CountStore::change(static function () use ($job): mixed {
            $data = $old = self::read();
            $result = $job($data);
            if ($data !== $old) {
                if (count($data['days'] ?? []) > self::KEPT_DAYS) {
                    ksort($data['days']);
                    $data['days'] = array_slice($data['days'], -self::KEPT_DAYS, null, true);
                }
                CountStore::write(self::FILE, $data);
            }

            return $result;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function read(): array
    {
        $data = CountStore::read(self::FILE);
        if ($data === null) {
            // The booth goes on, and the damaged file stays for a look at it.
            $path = CountStore::getPath(self::FILE);
            if (!@rename($path, CountStore::getPath(self::FILE . '-damaged-' . date('Y-m-d_His')))) {
                throw new \RuntimeException('The cash file is damaged.');
            }
            LoggerService::getInstance()->getLogger('main')->error('The cash file was damaged. Money starts at 0 again.');

            return [];
        }

        return $data;
    }

    /**
     * @param array{page: string, camera: bool} $page
     * @return int When a page last showed a guest who is not on the start page
     */
    private function rememberPage(array $page): int
    {
        $visited = 0;
        try {
            $file = new ProtectedJsonFile(self::getPagePath());
            $old = $file->read();
            $now = ($this->clock)();
            $visited = $page['page'] === 'start' ? min($now, (int) ($old['visited'] ?? 0)) : $now;
            if (array_diff_key($old, ['time' => 0, 'visited' => 0]) !== $page || abs($now - ($old['time'] ?? 0)) >= self::PAGE_SAVE_SECONDS) {
                $file->update(static fn (): array => $page + ['time' => $now, 'visited' => $visited]);
            }
        } catch (\RuntimeException) {
            // Damaged by a power cut
            @unlink(self::getPagePath());
        }

        return $visited;
    }

    /**
     * @return array{page: string, camera: bool}|null
     */
    private function readPage(): ?array
    {
        try {
            $page = (new ProtectedJsonFile(self::getPagePath()))->read();
        } catch (\RuntimeException) {
            return null;
        }

        return isset($page['page'], $page['camera']) && abs(($this->clock)() - ($page['time'] ?? 0)) <= self::PAGE_SECONDS
            ? ['page' => (string) $page['page'], 'camera' => (bool) $page['camera']]
            : null;
    }

    private static function getPagePath(): string
    {
        return PathUtility::getAbsolutePath('var/run/cash_page.php');
    }
}
