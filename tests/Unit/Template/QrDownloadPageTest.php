<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Exception\DownloadStorageException;
use Photobooth\Service\OutboxService;
use Photobooth\Utility\QrCodeUtility;
use PHPUnit\Framework\TestCase;

final class QrDownloadPageTest extends TestCase
{
    /** @var array<string, string> */
    private array $texts;
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
        $this->texts = json_decode((string) file_get_contents($this->root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testEveryReasonIsExplained(): void
    {
        $keys = array_map(
            static fn (string $reason): string => 'qr_download:reason_' . $reason,
            array_values((new \ReflectionClass(DownloadStorageException::class))->getConstants())
        );
        $keys[] = 'outbox:type_' . OutboxService::TYPE_ONLINE_UPLOAD;
        $keys[] = 'outbox:type_' . OutboxService::TYPE_ONLINE_DELETE;
        foreach (['ok', 'missing', 'short', 'long', 'unknown'] as $rule) {
            $keys[] = 'qr_download:rule_' . $rule;
        }

        self::assertSame([], array_values(array_filter($keys, fn (string $key): bool => ($this->texts[$key] ?? '') === '')));
    }

    public function testEveryTextOfThePagesExists(): void
    {
        $page = (string) file_get_contents($this->root . '/admin/download/index.php');
        $script = (string) file_get_contents($this->root . '/assets/js/admin/download.js');
        preg_match_all('/\\$(?:t|rich)\\(\'(\\w+)\'\\)/', $page, $inPage);
        preg_match_all('/\\btext\\(\'(\\w+)\'[,)]/', $script, $inScript);
        $keys = array_map(static fn (string $key): string => 'qr_download:' . $key, [...$inPage[1], ...$inScript[1]]);
        preg_match_all('/\'(qr_online_\\w+)\'/', (string) file_get_contents($this->root . '/assets/js/core.js'), $inBooth);

        self::assertGreaterThan(45, count($keys));
        self::assertCount(7, array_unique($inBooth[1]));
        self::assertSame([], array_values(array_diff([...$keys, ...$inBooth[1]], array_keys($this->texts))));
    }

    /**
     * The result page counts on it to show every module with whole pixels.
     */
    public function testLongLinksGetACodeInPureBlackAndWhite(): void
    {
        $image = imagecreatefromstring(QrCodeUtility::createForLongLink('https://example.com/' . str_repeat('a1B2', 95))->getString());
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame((69 + 8) * 8, imagesx($image));
        $color = static fn (int $x, int $y): array => array_slice(imagecolorsforindex($image, (int) imagecolorat($image, $x, $y)), 0, 3);

        self::assertSame(['red' => 255, 'green' => 255, 'blue' => 255], $color(31, 31));
        self::assertSame(['red' => 0, 'green' => 0, 'blue' => 0], $color(32, 32));
    }
}
