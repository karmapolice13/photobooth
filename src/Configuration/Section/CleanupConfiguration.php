<?php

namespace Photobooth\Configuration\Section;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

/**
 * The Photo Cleanup page saves these. A change in any other way deletes nothing until the owner confirms it
 * there, see PhotoCleanupService.
 */
final class CleanupConfiguration
{
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 365;
    private const DEFAULT_DAYS = 30;

    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('cleanup'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultValue(false)->end()
                ->integerNode('days')
                    ->defaultValue(self::DEFAULT_DAYS)
                    ->min(self::MIN_DAYS)
                    ->max(self::MAX_DAYS)
                    ->beforeNormalization()
                        // A typing mistake in the file must neither stop the booth nor delete photos early.
                        ->always(static fn (mixed $value): int => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['default' => self::DEFAULT_DAYS, 'min_range' => self::MIN_DAYS, 'max_range' => self::MAX_DAYS]]))
                        ->end()
                    ->end()
            ->end();
    }
}
