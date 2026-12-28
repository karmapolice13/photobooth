<?php

namespace Photobooth\Tests\Unit\Configuration;

use Photobooth\Configuration\PhotoboothConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class PrintConfigurationTest extends TestCase
{
    public function testUnlockNoticeIsOptionalAndKeepsTheConfiguredText(): void
    {
        $processor = new Processor();
        $definition = new PhotoboothConfiguration();

        $existing = $processor->processConfiguration($definition, [['print' => ['limit' => 10]]]);
        self::assertSame('', $existing['print']['unlock_notice']);

        $blank = $processor->processConfiguration($definition, [['print' => ['unlock_notice' => "  \t  "]]]);
        self::assertSame('', $blank['print']['unlock_notice']);

        $notice = 'Beim Entsperren gelten die Preise aus dem Angebot „Foto & Druck“. ';
        $configured = $processor->processConfiguration($definition, [['print' => ['unlock_notice' => $notice]]]);
        self::assertSame(rtrim($notice), $configured['print']['unlock_notice']);
    }

    public function testNewLimitAndCountdownKeepExistingBoothsUnchanged(): void
    {
        $processor = new Processor();
        $definition = new PhotoboothConfiguration();

        $existing = $processor->processConfiguration($definition, [['print' => ['limit' => 10], 'collage' => ['cntdwn_time' => 7]]]);
        self::assertSame(0, $existing['print']['session_limit']);
        self::assertSame(10, $existing['print']['limit']);
        // 0 stands for the countdown of the other photos.
        self::assertSame(0, $existing['collage']['first_cntdwn_time']);
        self::assertSame(7, $existing['collage']['cntdwn_time']);

        $saved = $processor->processConfiguration($definition, [['print' => ['session_limit' => '3'], 'collage' => ['first_cntdwn_time' => '8']]]);
        self::assertSame(3, $saved['print']['session_limit']);
        self::assertSame(8, $saved['collage']['first_cntdwn_time']);
    }

    public function testThePrintCorrectionHasLimits(): void
    {
        $processor = new Processor();
        $definition = new PhotoboothConfiguration();
        $read = static fn (array $print): array => array_intersect_key(
            $processor->processConfiguration($definition, [['print' => $print]])['print'],
            ['offset_x' => 0, 'offset_y' => 0, 'bleed_scale' => 0, 'edge_fill' => 0, 'page_size' => 0]
        );

        self::assertEquals(['page_size' => 'paper', 'offset_x' => 0, 'offset_y' => 0, 'bleed_scale' => 100, 'edge_fill' => true], $read([]));
        self::assertEquals(
            ['page_size' => '4x6', 'offset_x' => -12, 'offset_y' => 60, 'bleed_scale' => 97.5, 'edge_fill' => false],
            $read(['page_size' => '4x6', 'offset_x' => '-12', 'offset_y' => '60', 'bleed_scale' => '97.5', 'edge_fill' => false])
        );
        $this->expectException(InvalidConfigurationException::class);
        $read(['offset_x' => 61]);
    }
}
