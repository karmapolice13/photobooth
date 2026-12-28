<?php

namespace Photobooth\Configuration\Section;

use Photobooth\Enum\TimezoneEnum;
use Photobooth\Service\SeasonLookService;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class UiConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('ui'))->getRootNode()->addDefaultsIfNotSet()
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
                ->append(self::getSeasonNode('season', [SeasonLookService::OFF, SeasonLookService::AUTO, ...array_merge(...array_values(SeasonLookService::LOOKS))]))
                ->append(self::getSeasonNode('season_christmas', SeasonLookService::LOOKS['christmas']))
                ->append(self::getSeasonNode('season_halloween', SeasonLookService::LOOKS['halloween']))
                ->append(self::getSeasonNode('season_summer', SeasonLookService::LOOKS['summer']))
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
                ->booleanNode('rounded_corners')->defaultValue(false)->end()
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
    }

    /**
     * A look that is not known, for example from another version, does not stop the booth. The first value is used.
     *
     * @param list<string> $values
     */
    private static function getSeasonNode(string $name, array $values): NodeDefinition
    {
        $node = (new TreeBuilder($name, 'enum'))->getRootNode();
        $node->values($values)->defaultValue($values[0])
            ->beforeNormalization()
                ->ifTrue(static fn (mixed $value): bool => !in_array($value, $values, true))
                ->then(static fn (): string => $values[0])
                ->end();

        return $node;
    }
}
