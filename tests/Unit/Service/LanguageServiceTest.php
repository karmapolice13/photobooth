<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\LanguageService;
use PHPUnit\Framework\TestCase;

final class LanguageServiceTest extends TestCase
{
    public function testWholePrintsAreNotCalledStrips(): void
    {
        $service = new LanguageService();
        $texts = $service->all();
        self::assertSame('Choose your strip', $service->translate('strip_design_title'));

        $service->setForWholePrints(true);
        $changed = $service->all();
        foreach (LanguageService::STRIP_TEXTS as $id) {
            self::assertStringContainsStringIgnoringCase('strip', $texts[$id]);
            self::assertStringNotContainsStringIgnoringCase('strip', $changed[$id]);
            self::assertSame($changed[$id], $service->translate($id));
        }
        self::assertSame($texts, array_replace($changed, array_intersect_key($texts, array_flip(LanguageService::STRIP_TEXTS))), 'Everything else stays');
    }
}
