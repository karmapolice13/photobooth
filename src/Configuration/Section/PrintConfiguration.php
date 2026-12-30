<?php

namespace Photobooth\Configuration\Section;

use Photobooth\Utility\PrintSheetUtility;
use Photobooth\Utility\ThanksPageUtility;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class PrintConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('print'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->enumNode('method')
                    ->values(['command', 'browser'])
                    ->defaultValue('command')
                    ->end()
                ->enumNode('format')
                    ->values(['original', '4x6'])
                    ->defaultValue('original')
                    ->end()
                ->enumNode('page_size')
                    ->values(['paper', '4x6'])
                    ->defaultValue('paper')
                    ->end()
                ->integerNode('offset_x')
                    ->min(-PrintSheetUtility::MAX_OFFSET)
                    ->max(PrintSheetUtility::MAX_OFFSET)
                    ->defaultValue(0)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $value): int => intval($value))
                        ->end()
                    ->end()
                ->integerNode('offset_y')
                    ->min(-PrintSheetUtility::MAX_OFFSET)
                    ->max(PrintSheetUtility::MAX_OFFSET)
                    ->defaultValue(0)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $value): int => intval($value))
                        ->end()
                    ->end()
                ->floatNode('bleed_scale')
                    ->min(PrintSheetUtility::MIN_SCALE)
                    ->max(PrintSheetUtility::MAX_SCALE)
                    ->defaultValue(100)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $value): float => floatval($value))
                        ->end()
                    ->end()
                ->booleanNode('edge_fill')->defaultValue(true)->end()
                ->scalarNode('printer')->defaultValue('')->end()
                ->scalarNode('printer_strips')->defaultValue('')->end()
                ->booleanNode('from_result')->defaultValue(false)->end()
                ->booleanNode('from_gallery')->defaultValue(false)->end()
                ->booleanNode('auto')->defaultValue(false)->end()
                ->integerNode('auto_delay')
                    ->min(250)
                    ->max(10000)
                    ->defaultValue(1000)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('time')
                    ->min(500)
                    ->max(60000)
                    ->defaultValue(5000)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                // The page that thanks guests after their print. An empty text uses the default.
                ->booleanNode('thanks_page')->defaultValue(true)->end()
                // Seconds until the next guests can start
                ->integerNode('thanks_seconds')
                    ->min(5)
                    ->max(60)
                    ->defaultValue(15)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $value): int => intval($value))
                        ->end()
                    ->end()
                ->append(self::getThanksText('thanks_title'))
                ->append(self::getThanksText('thanks_text'))
                ->integerNode('max_multi')
                    ->min(1)
                    ->max(10)
                    ->defaultValue(1)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('limit')
                    ->defaultValue(0)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('session_limit')
                    ->min(0)
                    ->defaultValue(0)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->scalarNode('locking_msg')->defaultValue('Printing... Print limit reached, print will be locked.')->end()
                ->scalarNode('limit_msg')->defaultValue('No more prints right now. Please ask our staff.')->end()
                ->stringNode('unlock_notice')
                    ->defaultValue('')
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $notice): string => trim($notice))
                    ->end()
                ->end()
                ->booleanNode('no_rotate')->defaultValue(false)->end()
                ->scalarNode('key')->defaultValue('')->end()
                ->booleanNode('qrcode')->defaultValue(false)->end()
                ->integerNode('qrSize')
                    ->defaultValue(4)
                    ->min(4)
                    ->max(10)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->enumNode('qrPosition')
                    ->values(['topLeft', 'top', 'topRight', 'right', 'bottomRight', 'bottom', 'bottomLeft', 'left'])
                    ->defaultValue('bottomRight')
                    ->end()
                ->integerNode('qrOffset')
                    ->defaultValue(10)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('qrMargin')
                    ->defaultValue(4)
                    ->min(0)
                    ->max(10)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->scalarNode('qrBgColor')->defaultValue('#ffffff')->end()
                ->booleanNode('print_frame')->defaultValue(false)->end()
                ->scalarNode('frame')->defaultValue('')->end()
                ->booleanNode('crop')->defaultValue(false)->end()
                ->integerNode('crop_width')
                    ->defaultValue(1000)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('crop_height')
                    ->defaultValue(500)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
            ->end();
    }

    private static function getThanksText(string $setting): NodeDefinition
    {
        return (new TreeBuilder($setting, 'scalar'))->getRootNode()
            ->defaultValue('')
            ->beforeNormalization()
                ->always(static fn (mixed $value): string => ThanksPageUtility::normalize($setting, is_scalar($value) ? (string) $value : ''))
                ->end();
    }
}
