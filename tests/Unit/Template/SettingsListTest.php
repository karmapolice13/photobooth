<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettingsListTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/admin/helper/settingsGroups.php';
    }

    public function testASettingWithoutAGroupStaysInItsSection(): void
    {
        $fields = ['view' => 'basic', 'new' => [], 'b' => [], 'a' => [], 'c' => [], 'newer' => []];
        $groups = ['first' => ['a', ['b', 'c']], 'gone' => ['removed']];

        self::assertSame([
            ['name' => 'first', 'rows' => [['a'], ['b', 'c']]],
            ['name' => '', 'rows' => [['new'], ['newer']]],
        ], groupSettings($fields, $groups));
        self::assertSame([['name' => '', 'rows' => [['new'], ['b'], ['a'], ['c'], ['newer']]]], groupSettings($fields, []));
    }

    /**
     * Reads the definition as text, because including it needs a configured booth.
     */
    public function testGroupsHaveOnlySettingsOfTheirSectionAndAHeading(): void
    {
        $root = dirname(__DIR__, 3);
        $texts = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $setup = (string) file_get_contents($root . '/lib/configsetup.inc.php');
        self::assertArrayHasKey('settings_group:other', $texts);

        foreach (require $root . '/lib/settingsgroups.inc.php' as $section => $groups) {
            self::assertSame(1, preg_match("/^ {4}'" . $section . "'\s*=> \[\n(.*?)^ {4}\]/ms", $setup, $body), $section);
            preg_match_all("/^ {8}'(\w+)'\s*=> \[/m", $body[1] ?? '', $settings);
            $keys = [];
            foreach ($groups as $group => $rows) {
                self::assertNotSame('', $texts['settings_group:' . $section . ':' . $group] ?? '', $section . ':' . $group);
                $keys = array_merge($keys, ...array_map(static fn (string|array $row): array => (array) $row, $rows));
            }
            self::assertSame([], array_values(array_diff($keys, $settings[1])), $section);
            self::assertSame($keys, array_values(array_unique($keys)), $section);
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function helpTexts(): array
    {
        $long = 'It has many more words, so that the text is too long for one line and the rest of it needs the button that shows all of it at once.';

        return [
            'short' => ['One. Two. Three.', 'One. Two. Three.', ''],
            'sentence' => ['One "two." ' . $long, 'One "two."', $long],
            'short form' => ['A key (e.g. 13 is enter). ' . $long, 'A key (e.g. 13 is enter).', $long],
            'German short form' => ['Zeigt z. B. Fotos bzw. Videos an. ' . $long, 'Zeigt z. B. Fotos bzw. Videos an.', $long],
            'line' => ['One</br></br>' . $long, 'One', $long],
            'paragraph' => ['One<p>Two. ' . $long . '</p>', 'One', '<p>Two. ' . $long . '</p>'],
            'inside of a link' => ['See <a href="https://example.com/a. B">One. Two</a> here. ' . $long, 'See <a href="https://example.com/a. B">One. Two</a> here.', $long],
            'other points' => ['写真を撮ります。' . str_repeat('長い説明', 40), '写真を撮ります。', str_repeat('長い説明', 40)],
            'one long sentence' => [str_repeat('word ', 40) . 'end', str_repeat('word ', 40) . 'end', ''],
        ];
    }

    #[DataProvider('helpTexts')]
    public function testLongHelpTextsStartWithOneSentence(string $text, string $short, string $rest): void
    {
        self::assertSame([$short, $rest], AdminInput::splitHelp($text));
    }

    public function testNoHelpTextIsCutInsideOfAnElement(): void
    {
        foreach (['en', 'de', 'ja', 'fr'] as $language) {
            $texts = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/lang/' . $language . '.json'), true, 512, JSON_THROW_ON_ERROR);
            foreach ($texts as $key => $text) {
                if (!str_starts_with($key, 'manual:')) {
                    continue;
                }
                [$short, $rest] = AdminInput::splitHelp($text);
                foreach (['a', 'code', 'b', 'p'] as $tag) {
                    self::assertSame(preg_match_all('/<' . $tag . '\b/', $short), substr_count($short, '</' . $tag . '>'), $language . ' ' . $key);
                }
                $words = static fn (string $html): string => (string) preg_replace('/\s+/', '', strip_tags($html));
                self::assertSame($words($text), $words($short . $rest), $language . ' ' . $key);
            }
        }
    }

    public function testTheHelpTextBelongsToTheControl(): void
    {
        $texts = [
            'print:a' => 'Print "now"',
            'manual:print:a' => 'Prints at once. ' . str_repeat('Then it waits for a while. ', 8),
            'admin_help_more' => 'More',
            'admin_help_less' => 'Less',
        ];
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnCallback(static fn (string $id): string => $texts[$id] ?? $id);
        $GLOBALS[LanguageService::class] = $language;
        AdminInput::setList(true);
        try {
            $html = AdminInput::renderCheckbox(['name' => 'print[a]', 'value' => 'true', 'note' => '3 < 4'], 'print:a');
            $button = AdminInput::renderButton(['value' => 'test-btn', 'placeholder' => 'Go'], 'print:a', 'x');
            $list = AdminInput::renderList(['name' => 'print[b]', 'value' => []], 'print:b');
        } finally {
            AdminInput::setList(false);
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }

        self::assertSame(1, preg_match('/<input id="([^"]+)" aria-describedby="\1-note \1-help \1-rest" class="sr-only" type="checkbox"/', $html, $found));
        $id = $found[1] ?? '';
        self::assertStringContainsString('<label id="' . $id . '-name" for="' . $id . '">Print "now"</label>', $html);
        self::assertStringContainsString('<span id="' . $id . '-help">Prints at once.</span>', $html);
        self::assertStringContainsString('<span id="' . $id . '-rest" hidden>Then it waits', $html);
        self::assertStringContainsString('id="' . $id . '-note">3 &lt; 4</div>', $html);
        self::assertStringContainsString('<input type="hidden" name="print[a]" value="false" />', $html);
        self::assertStringNotContainsString('adminHelp-button', $html);

        // A tap on the name must not press the button
        self::assertMatchesRegularExpression('/<button type="button" class="qr-button w-full" id="test-btn" aria-describedby="[^"]+-help [^"]+-rest">/', $button);
        self::assertStringNotContainsString(' for=', $button);
        self::assertMatchesRegularExpression('/role="group" aria-labelledby="[^"]+-name">/', $list);
        self::assertStringNotContainsString('adminSettingCard-help', $list);
    }
}
