<?php

namespace Photobooth\Configuration\Section;

use Photobooth\Utility\ReadyPageUtility;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class CollageConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('collage'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->validate()
                ->always(function (array $value): array {
                    $layouts = $value['layouts_enabled'] ?? [];
                    $layouts = is_array($layouts) ? $layouts : [];

                    $layoutValues = array_map(
                        static fn ($l): string => $l instanceof \BackedEnum ? (string) $l->value : (string) $l,
                        $layouts
                    );

                    $uniqueCount = count(array_unique($layoutValues));

                    if (($value['allow_selection'] ?? false) && $uniqueCount < 2) {
                        $value['allow_selection'] = false;
                    }

                    return $value;
                })
                ->end()
            ->children()
                ->booleanNode('enabled')->defaultValue(true)->end()
                ->integerNode('cntdwn_time')
                    ->defaultValue(3)
                    ->min(0)
                    ->max(10)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                // 0 uses the countdown of the other photos.
                ->integerNode('first_cntdwn_time')
                    ->defaultValue(0)
                    ->min(0)
                    ->max(10)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->booleanNode('continuous')->defaultValue(true)->end()
                ->integerNode('continuous_time')
                    ->defaultValue(5)
                    ->min(0)
                    ->max(20)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->booleanNode('review')->defaultValue(false)->end()
                ->integerNode('review_time')
                    ->defaultValue(20)
                    ->min(5)
                    ->max(60)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('idle_timeout')
                    ->defaultValue(120)
                    ->min(0)
                    ->max(600)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                // Minutes after the last photo in which a strip can be continued after a crash. 0 turns it off.
                ->integerNode('resume_minutes')
                    ->defaultValue(5)
                    ->min(0)
                    ->max(15)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                // The page before the first photo that asks guests to get ready. An empty text uses the default.
                ->booleanNode('ready_page')->defaultValue(true)->end()
                // Seconds until the photos start by themselves. 0 waits for a tap.
                ->integerNode('ready_seconds')
                    ->defaultValue(15)
                    ->min(0)
                    ->max(60)
                    ->beforeNormalization()
                        ->ifTrue(static fn (mixed $value): bool => is_string($value) || is_int($value))
                        ->then(static fn (int|string $value): int => ReadyPageUtility::normalizeSeconds(intval($value)))
                        ->end()
                    ->end()
                ->append(self::getReadyText('ready_title'))
                ->append(self::getReadyText('ready_text'))
                ->append(self::getReadyText('ready_button'))
                ->enumNode('orientation')
                    ->values(['landscape', 'portrait'])
                    ->defaultValue('landscape')
                    ->end()
                ->scalarNode('layout')
                    ->defaultValue('2+2-2')
                    ->beforeNormalization()
                        ->always(function ($value) {
                            if ($value instanceof \BackedEnum) {
                                return (string) $value->value;
                            }
                            return (string) $value;
                        })
                        ->end()
                    ->end()
                ->booleanNode('allow_selection')->defaultValue(false)->end()
                ->arrayNode('layouts_enabled')
                    ->scalarPrototype()
                        ->beforeNormalization()
                            ->always(function ($value) {
                                if ($value instanceof \BackedEnum) {
                                    return (string) $value->value;
                                }
                                return (string) $value;
                            })
                            ->end()
                        ->end()
                    ->end()
                ->integerNode('limit')
                    ->defaultValue(4)
                    ->min(1)
                    ->max(999)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->scalarNode('dashedline_color')->defaultValue('#000000')->end()
                ->booleanNode('keep_single_images')->defaultValue(false)->end()
                ->scalarNode('key')
                    ->info('specify key id (e.g. 13 is the enter key) to use that key to reload the page, use for example https://keycode.info to get the key code')
                    ->defaultValue('')
                    ->end()
                ->scalarNode('background_color')->defaultValue('#ffffff')->end()
                ->enumNode('take_frame')
                    ->values(['off', 'always', 'once'])
                    ->defaultValue('off')
                    ->end()
                ->scalarNode('frame')->defaultValue('')->end()
                ->booleanNode('polaroid_effect')->defaultValue(false)->end()
                ->integerNode('polaroid_rotation')
                    ->defaultValue(0)
                    ->min(-359)
                    ->max(359)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->booleanNode('placeholder')->defaultValue(false)->end()
                ->integerNode('placeholderposition')
                    ->defaultValue(1)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->scalarNode('placeholderpath')->defaultValue('')->end()
                ->scalarNode('background')->defaultValue('')->end()
                ->integerNode('limit')
                    ->defaultValue(4)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
            ->end();
    }

    private static function getReadyText(string $setting): NodeDefinition
    {
        return (new TreeBuilder($setting, 'scalar'))->getRootNode()
            ->defaultValue('')
            ->beforeNormalization()
                ->always(static fn (mixed $value): string => ReadyPageUtility::normalize($setting, is_scalar($value) ? (string) $value : ''))
                ->end();
    }
}
