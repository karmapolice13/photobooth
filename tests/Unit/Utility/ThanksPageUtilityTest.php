<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Utility\StartPageUtility;
use Photobooth\Utility\ThanksPageUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class ThanksPageUtilityTest extends TestCase
{
    /**
     * @param array<string, mixed> $print
     * @return array<string, mixed>
     */
    private function config(array $print = []): array
    {
        return (new Processor())->processConfiguration(new PhotoboothConfiguration(), [['print' => $print + ['from_result' => true]]]);
    }

    public function testThePageIsOnWithItsDefaultTexts(): void
    {
        $config = $this->config();

        self::assertTrue(ThanksPageUtility::isOn($config));
        self::assertSame([true, 15, '', ''], [$config['print']['thanks_page'], $config['print']['thanks_seconds'], $config['print']['thanks_title'], $config['print']['thanks_text']]);
        foreach (ThanksPageUtility::getTexts($config) as $setting => $text) {
            self::assertNotSame($setting . '_default', $text);
            self::assertSame($text, ThanksPageUtility::normalize($setting, $text), 'The default fits into its own limit');
        }
    }

    public function testThePageNeedsAPrint(): void
    {
        self::assertFalse(ThanksPageUtility::isOn($this->config(['thanks_page' => false])));
        self::assertFalse(ThanksPageUtility::isOn($this->config(['from_result' => false, 'auto' => false])));
        self::assertTrue(ThanksPageUtility::isOn($this->config(['from_result' => false, 'auto' => true])));
        self::assertFalse(ThanksPageUtility::isOn(['ui' => ['selfie_mode' => true]] + $this->config()));
    }

    public function testTextsAreCleanedAndEmptyOnesBringTheDefaultBack(): void
    {
        $config = $this->config(['thanks_title' => "  Salamat\r\npo! ", 'thanks_text' => "One \r\n\r\n\r\n\r\nTwo"]);
        self::assertSame(['Salamat po!', "One\n\nTwo"], [$config['print']['thanks_title'], $config['print']['thanks_text']]);
        self::assertSame(40, mb_strlen($this->config(['thanks_title' => str_repeat('ä', 50)])['print']['thanks_title']));
        self::assertSame(ThanksPageUtility::getTexts($this->config()), ThanksPageUtility::getTexts($this->config(['thanks_title' => " \u{200B} "])));
        self::assertSame(ThanksPageUtility::getTexts($this->config()), ThanksPageUtility::getTexts(['print' => ['thanks_title' => ['a']]]));
    }

    public function testTheTimeHasLimits(): void
    {
        self::assertSame(60, $this->config(['thanks_seconds' => 60])['print']['thanks_seconds']);
        $this->expectException(InvalidConfigurationException::class);
        $this->config(['thanks_seconds' => 61]);
    }

    public function testOpenStartPagesLoadAgainAfterAChange(): void
    {
        $versions = array_map(fn (array $print): string => StartPageUtility::getVersion($this->config($print)), [
            [], ['thanks_page' => false], ['thanks_title' => 'Hi'], ['thanks_text' => 'Hi'], ['thanks_seconds' => 20],
        ]);
        self::assertSame($versions, array_values(array_unique($versions)));
    }
}
