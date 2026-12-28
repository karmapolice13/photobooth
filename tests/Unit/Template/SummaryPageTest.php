<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use PHPUnit\Framework\TestCase;

final class SummaryPageTest extends TestCase
{
    public function testEveryTextOfThePagesExists(): void
    {
        $root = dirname(__DIR__, 3);
        $texts = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $script = (string) file_get_contents($root . '/assets/js/admin/summary.js');
        preg_match_all('/\\$t\\(\'(\\w+)\'\\)/', (string) file_get_contents($root . '/admin/summary/index.php'), $inPage);
        preg_match_all('/\\btext\\(\\s*\'(\\w+)\'[,)]/', $script, $inScript);
        preg_match_all('/\\bamount\\(\'(\\w+)\',/', $script, $amounts);
        $keys = [...$inPage[1], ...$inScript[1], 'error_offline', 'error_range', 'error_server', 'dates_missing', 'dates_order'];
        foreach (['strips', 'sheets', 'retakes'] as $total) {
            array_push($keys, $total, $total . '_help');
        }
        foreach ($amounts[1] as $key) {
            array_push($keys, $key . '_one', $key . '_some');
        }
        $keys = array_map(static fn (string $key): string => 'summary:' . $key, $keys);
        preg_match_all('/\'(staff_p\\w+[a-z])\'/', (string) file_get_contents($root . '/assets/js/staffpanel.js'), $inPanel);
        foreach (['loading', 'off', 'off_note', 'ok', 'low', 'empty', 'empty_note', 'damaged', 'error', 'left_none', 'left_one'] as $key) {
            $keys[] = 'staff_paper_' . $key;
        }

        self::assertGreaterThan(40, count($keys));
        self::assertGreaterThan(15, count($inPanel[1]));
        self::assertSame([], array_values(array_filter([...$keys, ...$inPanel[1]], static fn (string $key): bool => ($texts[$key] ?? '') === '')));
    }
}
