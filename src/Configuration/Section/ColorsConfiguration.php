<?php

namespace Photobooth\Configuration\Section;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class ColorsConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('colors'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->scalarNode('background_countdown')->defaultValue('#efe8d3')->end()
                ->scalarNode('cheese')->defaultValue('#3c4c03')->end()
                ->scalarNode('primary')->defaultValue('#4c371c')->end()
                ->scalarNode('primary_light')->defaultValue('#efe8d3')->end()
                ->scalarNode('secondary')->defaultValue('#d8ccab')->end()
                ->scalarNode('highlight')->defaultValue('#3c4c03')->end()
                ->scalarNode('font')->defaultValue('#4c371c')->end()
                ->scalarNode('font_secondary')->defaultValue('#4c371c')->end()
                ->scalarNode('panel')->defaultValue('#3c4c03')->end()
                ->scalarNode('border')->defaultValue('#4c371c')->end()
                ->scalarNode('box')->defaultValue('#faf6ec')->end()
                ->scalarNode('status_bar')->defaultValue('#4c371c')->end()
                ->scalarNode('gallery_button')->defaultValue('#faf6ec')->end()
            ->end();
    }
}
