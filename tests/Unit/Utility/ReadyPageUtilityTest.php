<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Utility\ReadyPageUtility;
use Photobooth\Utility\StartPageUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class ReadyPageUtilityTest extends TestCase
{
    /**
     * @param array<string, mixed> $collage
     * @return array<string, mixed>
     */
    private function config(array $collage = []): array
    {
        return (new Processor())->processConfiguration(new PhotoboothConfiguration(), [['collage' => $collage]]);
    }

    public function testThePageIsOnWithItsDefaultTexts(): void
    {
        $config = $this->config();

        self::assertTrue(ReadyPageUtility::isOn($config));
        self::assertSame('', $config['collage']['ready_title']);
        self::assertSame([
            'ready_title' => 'Get your props ready!',
            'ready_text' => 'Pick a hat, glasses, or a sign, and get close together.',
            'ready_button' => 'Start now',
        ], ReadyPageUtility::getTexts($config));
    }

    public function testOnlyStripsHaveThePage(): void
    {
        self::assertFalse(ReadyPageUtility::isOn($this->config(['ready_page' => false])));
        self::assertFalse(ReadyPageUtility::isOn($this->config(['enabled' => false])));
        self::assertFalse(ReadyPageUtility::isOn(['ui' => ['selfie_mode' => true]] + $this->config()));
    }

    #[DataProvider('texts')]
    public function testTextsAreSavedAsPlainText(string $setting, mixed $text, string $expected): void
    {
        $config = $this->config([$setting => $text]);

        self::assertSame($expected, $config['collage'][$setting]);
        self::assertSame($expected, $this->config([$setting => $expected])['collage'][$setting], 'Saving again changes nothing');
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function texts(): array
    {
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";

        return [
            'HTML and quotes stay as they are' => ['ready_title', '<b>"Hi" & \'you\'</b>', '<b>"Hi" & \'you\'</b>'],
            'an emoji of several characters' => ['ready_title', ' ' . $family . ' ', $family],
            'spaces' => ['ready_title', " \t ", ''],
            'spaces that nobody can see' => ['ready_text', " \u{00A0}\u{200B}\r\n\u{3000}\u{FEFF} ", ''],
            'one line for the title' => ['ready_title', "Get\r\nready", 'Get ready'],
            'line breaks of Windows' => ['ready_text', "One  \r\nTwo\r\n\r\n\r\n\r\nThree", "One\nTwo\n\nThree"],
            'too many lines' => ['ready_text', implode("\n", range(1, 10)), "1\n2\n3\n4\n5\n6\n7\n8 9 10"],
            'a title that is too long' => ['ready_title', str_repeat('ä', 41), str_repeat('ä', 40)],
            'a message that is too long' => ['ready_text', str_repeat("\u{1F389}", 201), str_repeat("\u{1F389}", 200)],
            'a button that is too long' => ['ready_button', str_repeat('x', 30), str_repeat('x', 24)],
            'control characters' => ['ready_button', "Go\x07now", 'Go now'],
            'broken characters' => ['ready_button', "Go\xFF", 'Go?'],
            'a list' => ['ready_button', ['x'], ''],
        ];
    }

    public function testTheSecondsLeaveTimeForAProp(): void
    {
        self::assertSame(15, $this->config()['collage']['ready_seconds']);
        foreach (['0' => 0, '1' => 5, '5' => 5, '60' => 60] as $posted => $saved) {
            self::assertSame($saved, $this->config(['ready_seconds' => (string) $posted])['collage']['ready_seconds']);
        }
        $this->expectException(InvalidConfigurationException::class);
        $this->config(['ready_seconds' => 61]);
    }

    public function testOneEmptyTextUsesOnlyItsOwnDefault(): void
    {
        $texts = ReadyPageUtility::getTexts($this->config(['ready_title' => 'Hüte auf!', 'ready_text' => '   ']));

        self::assertSame('Hüte auf!', $texts['ready_title']);
        self::assertStringStartsWith('Pick a hat', $texts['ready_text']);
    }

    public function testAWaitingStartPageSeesEveryChange(): void
    {
        $versions = array_map(fn (array $collage): string => StartPageUtility::getVersion($this->config($collage)), [
            [], ['ready_page' => false], ['ready_title' => 'A'], ['ready_text' => 'A'], ['ready_button' => 'A'], ['ready_seconds' => 0],
        ]);

        self::assertCount(6, array_unique($versions));
        self::assertSame($versions[0], StartPageUtility::getVersion($this->config(['ready_title' => ' '])));
    }

    public function testTheWordsWhileAPhotoIsTakenAreSavedAsOnePlainLine(): void
    {
        $save = static fn (mixed $text): array => (new Processor())->processConfiguration(new PhotoboothConfiguration(), [['picture' => ['cheese_text' => $text]]]);

        self::assertSame('', $this->config()['picture']['cheese_text']);
        foreach ([" Say\r\nTala! " => 'Say Tala!', " \t " => '', '<b>Hi</b>' => '<b>Hi</b>', str_repeat('ä', 41) => str_repeat('ä', 40)] as $posted => $saved) {
            self::assertSame($saved, $save($posted)['picture']['cheese_text']);
        }
        self::assertSame('', $save(['x'])['picture']['cheese_text']);
        self::assertNotSame(StartPageUtility::getVersion($this->config()), StartPageUtility::getVersion($save('Say Tala!')), 'A waiting start page loads again');
        self::assertSame(StartPageUtility::getVersion($this->config()), StartPageUtility::getVersion($save(' ')));
    }

    public function testThePageShowsHtmlAsText(): void
    {
        $config = $this->config(['ready_title' => '<img src=x onerror=alert(1)>', 'ready_text' => "A\n\"B\"", 'ready_button' => "</button>'"]);
        ob_start();
        require dirname(__DIR__, 3) . '/template/components/stage.ready.php';
        $html = (string) ob_get_clean();

        self::assertStringContainsString('>&lt;img src=x onerror=alert(1)&gt;</h2>', $html);
        self::assertStringContainsString(">A\n&quot;B&quot;</p>", $html);
        self::assertStringContainsString('>&lt;/button&gt;&#039;</span>', $html);
        self::assertStringContainsString('class="ready__video off"', $html);

        $config['preview'] = ['flip' => 'flip-horizontal', 'rotation' => '-90deg'];
        ob_start();
        require dirname(__DIR__, 3) . '/template/components/stage.ready.php';
        self::assertStringContainsString('class="ready__video flip-horizontal ready__video--turned"', (string) ob_get_clean());
    }
}
