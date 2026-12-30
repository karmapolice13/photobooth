<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use PHPUnit\Framework\TestCase;

final class BackupPageTest extends TestCase
{
    public function testEveryTextOfThePageExistsAndIsUsed(): void
    {
        $root = dirname(__DIR__, 3);
        $texts = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $page = (string) file_get_contents($root . '/admin/backup/index.php');
        $script = (string) file_get_contents($root . '/assets/js/admin/backup.js');
        preg_match_all('/\\$t\\(\'(\\w+)\'\\)/', $page, $inPage);
        preg_match_all('/\'((?:in|know)_\\w+)\'/', $page, $inLists);
        preg_match_all('/\\btext\\(\\s*\'(\\w+[a-z])\'[,)]/', $script, $inScript);
        self::assertSame(1, preg_match('/const PROBLEMS = \\[([^\\]]+)\\]/', $script, $problems));
        preg_match_all('/\\w+/', $problems[1], $reasons);
        $keys = [
            ...$inPage[1], ...$inLists[1], ...$inScript[1], ...array_map(static fn (string $reason): string => 'problem_' . $reason, $reasons[0]),
            'title', 'back_to_settings', 'notice', 'on', 'off', 'drive_none', 'drive_choose', 'error_offline', 'error_server', 'error_drive', 'problem_failed',
            'state_off', 'state_ready', 'state_due', 'state_running', 'state_problem', 'state_old',
        ];
        $keys = array_unique(array_map(static fn (string $key): string => 'backup:' . $key, $keys));
        $known = array_filter(array_map(strval(...), array_keys($texts)), static fn (string $key): bool => str_starts_with($key, 'backup:'));

        self::assertGreaterThan(60, count($keys));
        self::assertEqualsCanonicalizing($known, $keys);
    }
}
