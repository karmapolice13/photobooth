<?php

namespace Photobooth\Configuration\Section;

use Photobooth\Enum\TimezoneEnum;
use Photobooth\Service\SeasonLookService;
use Photobooth\Utility\MotionUtility;
use Photobooth\Utility\PrivacyNoticeUtility;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class UiConfiguration
{
    public static function getNode(): NodeDefinition
    {
        $root = (new TreeBuilder('ui'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->enumNode('language')
                    ->values(['cs', 'de', 'en', 'es', 'fr', 'hr', 'it', 'nl', 'pt', 'tr'])
                    ->defaultValue('en')
                    ->end()
                ->enumNode('local_timezone')
                    ->values(TimezoneEnum::cases())
                    ->defaultValue(TimezoneEnum::EUROPE_LONDON)
                    ->beforeNormalization()
                        ->always(function ($value) {
                            if (is_string($value)) {
                                $value = TimezoneEnum::from($value);
                            }
                            return $value;
                        })
                        ->end()
                    ->end()
                ->integerNode('notification_timeout')
                    ->defaultValue(5)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->booleanNode('show_fork')->defaultValue(false)->end()
                ->booleanNode('skip_welcome')->defaultValue(false)->end()
                ->booleanNode('admin_shortcut')->defaultValue(true)->end()
                ->booleanNode('start_lock')->defaultValue(true)->end()
                // The button "Privacy" on the start page. The notice says what the booth does with the photos.
                ->booleanNode('privacy_notice')->defaultValue(false)->end()
                ->append(self::getPrivacyText('privacy_text'))
                ->append(self::getPrivacyText('privacy_contact'))
                ->enumNode('admin_shortcut_position')
                    ->values(['top-left', 'top-right', 'bottom-left', 'bottom-right'])
                    ->defaultValue('bottom-right')
                    ->end()
                ->enumNode('startpage_text_position')
                    ->values(['top', 'center', 'bottom', 'left-top', 'left-center', 'left-bottom', 'right-top', 'right-center', 'right-bottom'])
                    ->defaultValue('bottom')
                    ->end()
                ->booleanNode('selfie_mode')->defaultValue(false)->end()
                ->enumNode('style')
                    ->values(['classic', 'classic_rounded', 'modern', 'modern_squared'])
                    ->defaultValue('modern_squared')
                    ->end()
                ->enumNode('button')
                    ->values(['classic', 'classic_rounded', 'modern', 'modern_squared'])
                    ->defaultValue('modern_squared')
                    ->end()
                ->booleanNode('animations')->defaultValue(true)->end()
                ->append(self::getSeasonNode('season'))
                ->append(self::getSeasonNode('season_christmas'))
                ->append(self::getSeasonNode('season_halloween'))
                ->append(self::getSeasonNode('season_summer'))
                ->booleanNode('season_random')->defaultValue(false)->end()
                ->integerNode('scale')
                    ->defaultValue(100)
                    ->min(100)
                    ->max(200)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('scale_resultImage')
                    ->defaultValue(100)
                    ->min(10)
                    ->max(100)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->booleanNode('shutter_animation')->defaultValue(true)->end()
                ->scalarNode('shutter_cheese_img')->defaultValue('')->end()
                ->booleanNode('result_buttons')->defaultValue(true)->end()
                ->booleanNode('decore_lines')->defaultValue(true)->end()
                ->scalarNode('custom_css')
                    ->defaultValue('')
                    ->validate()
                        ->always(static function (mixed $value): string {
                            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                                throw new \InvalidArgumentException('Custom CSS must be UTF-8 text.');
                            }
                            return str_replace(["\r\n", "\r"], "\n", $value);
                        })
                        ->end()
                    ->end()
            ->end();
        foreach (MotionUtility::VALUES as $moment => $values) {
            $root->append(self::getMotionNode(MotionUtility::PREFIX . $moment, $values[0]));
        }

        return $root;
    }

    private static function getPrivacyText(string $setting): NodeDefinition
    {
        return (new TreeBuilder($setting, 'scalar'))->getRootNode()
            ->defaultValue('')
            ->beforeNormalization()
                ->always(static fn (mixed $value): string => PrivacyNoticeUtility::normalize($setting, is_scalar($value) ? (string) $value : ''))
                ->end();
    }

    /**
     * An animation that is not known, for example from another version, counts as the default.
     */
    private static function getMotionNode(string $name, string $default): NodeDefinition
    {
        $node = (new TreeBuilder($name, 'scalar'))->getRootNode();
        $node->defaultValue($default)
            ->beforeNormalization()
                ->ifTrue(static fn (mixed $value): bool => !MotionUtility::isValue($name, $value))
                ->then(static fn (): string => $default)
                ->end();

        return $node;
    }

    /**
     * A look that is not known, for example from another version, does not stop the booth. The default is used.
     * Own screens are "own:<id>".
     */
    private static function getSeasonNode(string $name): NodeDefinition
    {
        $default = SeasonLookService::getValues($name)[0];
        $node = (new TreeBuilder($name, 'scalar'))->getRootNode();
        $node->defaultValue($default)
            ->beforeNormalization()
                ->ifTrue(static fn (mixed $value): bool => !SeasonLookService::isValue($name, $value))
                ->then(static fn (): string => $default)
                ->end();

        return $node;
    }
}
