<?php

declare(strict_types=1);

namespace Photobooth\Configuration\Section;

use Symfony\Component\Config\Definition\Builder\IntegerNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

/**
 * Paying with cash. The page Cash Payment saves these. All prices are whole pesos.
 */
final class CashConfiguration
{
    public const MAX_PRICE = 100000;
    public const MAX_PRINTS = 20;

    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('cash'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultValue(false)->end()
                // One visit with one print
                ->append(self::getNumber('price', 150, 1, self::MAX_PRICE))
                // Each further print. With 0, guests cannot buy more.
                ->append(self::getNumber('extra_price', 50, 0, self::MAX_PRICE))
                // The most prints for one visit, with the first one
                ->append(self::getNumber('max_prints', 5, 1, self::MAX_PRINTS))
            ->end();
    }

    private static function getNumber(string $name, int $default, int $min, int $max): IntegerNodeDefinition
    {
        $node = new IntegerNodeDefinition($name);
        $node->defaultValue($default)->min($min)->max($max)
            ->beforeNormalization()
                // A typing mistake in the file must not stop the booth.
                ->always(static fn (mixed $value): int => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['default' => $default, 'min_range' => $min, 'max_range' => $max]]))
                ->end();

        return $node;
    }
}
