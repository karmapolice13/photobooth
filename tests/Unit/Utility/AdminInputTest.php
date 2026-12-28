<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminInput;
use PHPUnit\Framework\TestCase;

final class AdminInputTest extends TestCase
{
    public function testSelectEscapesDynamicPrinterNamesAndSelectsNumericQueue(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;
        try {
            $name = '\"><script>alert(1)</script>';
            $html = AdminInput::renderSelect([
                'type' => 'select',
                'name' => 'print[printer]',
                'value' => '123',
                'options' => [$name => $name, 123 => '123'],
            ], 'print:printer');
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringContainsString(htmlspecialchars($name, ENT_QUOTES), $html);
            $this->assertStringContainsString('selected="selected" value="123"', $html);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }

    public function testRenderInputDoesNotDoubleEncodeExistingEntities(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;
        try {
            $html = AdminInput::renderInput([
                'type' => 'input',
                'name' => 'textonpicture[line1]',
                'value' => htmlentities("Lina\u{2019}s 18th"),
                'placeholder' => htmlentities("Lina\u{2019}s Party"),
            ], 'textonpicture:line1');

            self::assertStringContainsString('value="Lina&rsquo;s 18th"', $html);
            self::assertStringNotContainsString('&amp;rsquo;', $html);
            self::assertStringContainsString('placeholder="Lina&rsquo;s Party"', $html);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }

    public function testRenderInputStillEscapesRawQuotesAndTags(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;
        try {
            $html = AdminInput::renderInput([
                'type' => 'input',
                'name' => 'test[field]',
                'value' => 'a"b<script>',
                'placeholder' => '',
            ], 'test:field');

            self::assertStringContainsString('value="a&quot;b&lt;script&gt;"', $html);
            self::assertStringNotContainsString('<script>', $html);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }

    public function testHelpButtonNamesTheSettingAndOpensItsText(): void
    {
        $html = $this->renderWithTexts(['print:auto' => 'Print "now"', 'manual:print:auto' => 'Prints at once.', 'admin_help' => 'Help'], 'print:auto');

        self::assertSame(1, preg_match('/<button type="button" class="adminHelp-button" popovertarget="([^"]+)" aria-label="Help: Print &quot;now&quot;" aria-expanded="false" aria-controls="\1">/', $html, $matches));
        self::assertMatchesRegularExpression('/<div id="' . ($matches[1] ?? '') . '" class="adminHelp-text" popover="auto"[^>]*>.*Prints at once\./s', $html);
        self::assertSame(1, preg_match('/<label [^>]*for="([^"]+)">Print/', $html, $matches));
        self::assertStringContainsString('<input id="' . ($matches[1] ?? '') . '" class="hidden peer" type="checkbox"', $html);
    }

    public function testSettingWithoutTextHasNoHelpButton(): void
    {
        $html = $this->renderWithTexts(['print:auto' => 'Print'], 'print:auto');

        self::assertStringNotContainsString('adminHelp', $html);
        self::assertStringNotContainsString('manual:', $html);
    }

    /**
     * Reads the definition as text, because including it needs a configured booth.
     */
    public function testEverySettingOfTheAdminPanelIsExplained(): void
    {
        $root = dirname(__DIR__, 3);
        $texts = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $definition = (string) file_get_contents($root . '/lib/configsetup.inc.php');
        $definition = substr($definition, (int) strrpos($definition, "\nreturn ["));

        $missing = [];
        $count = 0;
        preg_match_all("/^ {4}'(\w+)'\s*=> \[\n(.*?)^ {4}\]/ms", $definition, $sections, PREG_SET_ORDER);
        foreach ($sections as [, $section, $body]) {
            preg_match_all("/^ {8}'(\w+)'\s*=> \[\n(.*?)^ {8}\]/ms", $body, $settings, PREG_SET_ORDER);
            foreach ($settings as [, $key, $setting]) {
                self::assertSame(1, preg_match("/^ {12}'type'\s*=> '([\w-]+)'/m", $setting, $type), $section . ':' . $key);
                $type = $type[1] ?? '';
                if ($type === 'hidden') {
                    continue;
                }
                $count++;
                $label = $type === 'theme' ? 'theme_title' : $section . ':' . $key;
                foreach ([$label, 'manual:' . $label] as $textKey) {
                    if (trim((string) ($texts[$textKey] ?? '')) === '') {
                        $missing[] = $textKey;
                    }
                }
            }
        }

        self::assertGreaterThan(400, $count);
        self::assertSame([], $missing, 'Add these texts to resources/lang/en.json.');
    }

    /**
     * @param array<string, string> $texts
     */
    private function renderWithTexts(array $texts, string $label): string
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnCallback(static fn (string $id): string => $texts[$id] ?? $id);
        $GLOBALS[LanguageService::class] = $language;
        try {
            return AdminInput::renderCheckbox(['name' => 'print[auto]', 'value' => 'false'], $label);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }
}
