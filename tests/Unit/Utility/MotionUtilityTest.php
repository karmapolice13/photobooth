<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Configuration\Section\UiConfiguration;
use Photobooth\Utility\MotionUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class MotionUtilityTest extends TestCase
{
    /**
     * @param array<string, mixed> $ui
     * @return array<string, mixed>
     */
    private static function process(array $ui): array
    {
        return ['ui' => (new Processor())->process(UiConfiguration::getNode()->getNode(true), [$ui])];
    }

    public function testSettingsWithoutTheMenuKeepTheAnimations(): void
    {
        $config = self::process(['animations' => true]);
        self::assertSame(MotionUtility::SETS['calm'], MotionUtility::getChoices($config));
        self::assertSame(MotionUtility::SETS['calm'], MotionUtility::getActive($config));
        self::assertSame(array_map(static fn (array $values): string => $values[0], MotionUtility::VALUES), MotionUtility::SETS['calm']);
        self::assertSame(MotionUtility::SETS['calm'], MotionUtility::getChoices([]));
    }

    public function testUnknownValuesCountAsTheDefault(): void
    {
        $config = self::process(['motion_start' => 'spin', 'motion_scene' => 'hearts', 'motion_cards' => null, 'motion_photo' => 3]);
        self::assertSame(['fade', 'hearts', 'rise', 'flash'], [$config['ui']['motion_start'], $config['ui']['motion_scene'], $config['ui']['motion_cards'], $config['ui']['motion_photo']]);
        self::assertSame('fade', MotionUtility::getChoices(['ui' => ['motion_start' => '"><script>']])['start']);
    }

    public function testASetFillsInEveryMoment(): void
    {
        self::assertCount(count(MotionUtility::SETS), array_unique(MotionUtility::SETS, SORT_REGULAR));
        foreach (MotionUtility::SETS as $name => $set) {
            self::assertSame(array_keys(MotionUtility::VALUES), array_keys($set));
            $config = self::process((array) MotionUtility::getSetSettings($name));
            self::assertSame($set, MotionUtility::getChoices($config), $name);
        }
        self::assertNull(MotionUtility::getSetSettings('loud'));
    }

    public function testNothingMovesOverTheCameraBehindTheStartPage(): void
    {
        $config = self::process(['motion_scene' => 'snow']) + ['preview' => ['asBackground' => true, 'mode' => 'device_cam']];
        self::assertSame('snow', MotionUtility::getChoices($config)['scene']);
        self::assertSame('none', MotionUtility::getActive($config)['scene']);
    }

    /**
     * The page needs a name for everything, and each background three shapes.
     */
    public function testEveryChoiceHasItsNameAndItsShapes(): void
    {
        $root = dirname(__DIR__, 3);
        $texts = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $shapes = (string) file_get_contents($root . '/resources/img/motion/scenes.svg');
        foreach (MotionUtility::VALUES as $moment => $values) {
            self::assertArrayHasKey('screens:anim_' . $moment, $texts);
            foreach ($values as $value) {
                self::assertArrayHasKey('screens:anim_value_' . $value, $texts);
                if ($moment === 'scene' && $value !== 'screen' && $value !== 'none') {
                    foreach ([1, 2, 3] as $number) {
                        self::assertStringContainsString(' id="' . $value . '-' . $number . '"', $shapes);
                    }
                }
            }
        }
        foreach (array_keys(MotionUtility::SETS) as $set) {
            self::assertArrayHasKey('screens:anim_set_' . $set, $texts);
            self::assertArrayHasKey('screens:anim_set_' . $set . '_text', $texts);
        }
    }
}
