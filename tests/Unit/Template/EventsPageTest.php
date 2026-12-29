<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use PHPUnit\Framework\TestCase;

final class EventsPageTest extends TestCase
{
    /** Texts whose names are put together, and the parts that can follow */
    private const PARTS = [
        'events_error_' => ['damaged', 'not_found', 'offline', 'printing', 'running', 'server', 'storage'],
        'events_fact_' => ['copy', 'photos', 'sheets', 'strips'],
        'events_form_' => ['animations', 'basics', 'designs', 'limits', 'screen', 'start'],
        'events_kind_' => ['baptism', 'birthday', 'other', 'wedding'],
        'events_stopped_' => ['event_damaged', 'event_missing'],
        'events_' => [
            'gone_text', 'gone_title', 'stale_text', 'stale_title', 'print_limit_text', 'guest_limit_text',
            'count_strips_one', 'count_strips_some', 'count_photos_one', 'count_photos_some',
        ],
        'usb_drives_' => ['none', 'platform'],
        'usb_error_' => ['choice', 'drive', 'drives_failed', 'event', 'nothing', 'read_only'],
        'usb_reason_' => ['changed', 'drives_failed', 'folder', 'gone', 'read_only', 'verify_failed', 'write_failed'],
        'usb_waiting_' => ['busy', 'print', 'visit'],
        'usb_' => ['copying_title', 'done_title', 'paused_title', 'stopped_title', 'waiting_title', 'photos_text', 'strips_text'],
    ];

    public function testEveryTextOfThePageExistsAndIsUsed(): void
    {
        $root = dirname(__DIR__, 3);
        $texts = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $known = array_filter(
            array_map(strval(...), array_keys($texts)),
            static fn (string $key): bool => str_starts_with($key, 'events_') || str_starts_with($key, 'usb_')
        );
        $code = '';
        foreach (['admin/events/index.php', 'admin/components/sidebar.php', 'assets/js/admin/events.js', 'assets/js/admin/event-form.js', 'assets/js/admin/event-pictures.js', 'assets/js/admin/usb-copy.js'] as $file) {
            $code .= file_get_contents($root . '/' . $file);
        }
        $keys = [];
        foreach (self::PARTS as $start => $ends) {
            foreach ($ends as $end) {
                $keys[] = $start . $end;
            }
        }
        self::assertSame([], array_values(array_diff($keys, $known)), 'These texts are missing');

        // Every plain text that the scripts ask for
        preg_match_all('/\btext\(\s*[\'"](\w+[a-z])[\'"]\s*[,)]/', $code, $inScripts);
        preg_match_all('/\bamount\(\s*[\'"](\w+)[\'"]\s*,/', $code, $amounts);
        $asked = $inScripts[1];
        foreach ($amounts[1] as $key) {
            array_push($asked, $key . '_one', $key . '_some');
        }
        self::assertGreaterThan(80, count($asked));
        $missing = array_filter(
            array_unique($asked),
            static fn (string $key): bool => !isset($texts['events_' . $key]) && !isset($texts[$key]) && !isset($texts['screens:' . $key])
        );
        self::assertSame([], array_values($missing), 'The scripts ask for these texts');

        // And no text that nobody sees
        $unused = array_filter($known, static function (string $key) use ($keys, $code): bool {
            $name = preg_replace('/^events_|_(?:one|some)$/', '', $key);

            return !in_array($key, $keys, true) && preg_match('/[\'"`](?:events_)?' . $name . '(?:_one|_some)?[\'"`]/', $code) !== 1;
        });
        self::assertSame([], array_values($unused), 'Nobody uses these texts');
    }
}
