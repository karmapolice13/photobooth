<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Service\ActivityLogService;
use PHPUnit\Framework\TestCase;

final class ActivityPageTest extends TestCase
{
    public function testEveryTextExistsAndIsUsed(): void
    {
        $root = dirname(__DIR__, 3);
        $texts = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $script = (string) file_get_contents($root . '/assets/js/admin/activity.js');
        $service = (string) file_get_contents($root . '/src/Service/ActivityLogService.php');
        preg_match_all('/\\$t\\(\'(\\w+[a-z])\'\\)/', (string) file_get_contents($root . '/admin/activity/index.php'), $inPage);
        preg_match_all('/\\btext\\(\\s*\'(\\w+[a-z])\'[,)]/', $script, $inScript);
        preg_match_all('/\\bamount\\(\'(\\w+)\',/', $script, $amounts);
        preg_match_all('/const [A-Z_]+ = \'(\\w+)\';/', $service, $constants);
        $keys = [
            ...$inPage[1], ...$inScript[1], ...array_diff($constants[1], ['admin', 'staff', 'booth', 'unknown']),
            'title', 'back_to_settings', 'time', 'by', 'group', 'what', 'by_admin', 'by_staff', 'by_booth', 'by_unknown',
            'error_offline', 'error_login', 'error_server', 'event_id', 'more_settings', 'reset_photos', 'reset_prints', 'reset_settings',
            ...array_map(static fn (string $kind): string => 'kind_' . $kind, ActivityLogService::KINDS),
        ];
        foreach ([...$amounts[1], 'tries', 'pesos', 'photos', 'designs', 'folders', 'days', 'files'] as $key) {
            array_push($keys, $key . '_one', $key . '_some');
        }
        $keys = array_values(array_unique(array_map(static fn (string $key): string => 'activity:' . $key, $keys)));
        $known = array_filter(array_map(strval(...), array_keys($texts)), static fn (string $key): bool => str_starts_with($key, 'activity:'));

        self::assertEqualsCanonicalizing(array_values($known), $keys);
    }
}
