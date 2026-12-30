<?php

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Service\StripDesignService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class GuestScreensTest extends TestCase
{
    private const STRIP = ['enabled' => true, 'layout' => '1x4-02'];
    private const PHONE_LINK = ['enabled' => true, 'address' => '192.168.8.10'];

    public function testResultButtonsStartWithPrintAndEndWithDelete(): void
    {
        $html = $this->renderResult(['qr' => self::PHONE_LINK]);

        self::assertSame(['homebtn', 'printbtn', 'qrbtn', 'imageFilter', 'newcollage', 'deletebtn'], $this->commands($html));
        self::assertMatchesRegularExpression('/class="button printbtn button--primary rotaryfocus"/', $html);
        self::assertMatchesRegularExpression('/stage-result__end"[^>]*>\s*<button[^>]*deletebtn/', $html);
        self::assertStringContainsString('Retake', $html);
        self::assertStringContainsString('Done', $html);
        self::assertStringContainsString('No strip? Please ask our staff.', $html);
    }

    public function testQrButtonIsHiddenWhilePhonesCannotOpenTheCode(): void
    {
        self::assertNotContains('qrbtn', $this->commands($this->renderResult(['qr' => ['enabled' => true, 'url' => 'http://localhost/view.php?image=']])));
        self::assertNotContains('qrbtn', $this->commands($this->renderResult(['qr' => ['enabled' => false] + self::PHONE_LINK])));
    }

    public function testDisabledButtonsLeaveNoEmptyArea(): void
    {
        $html = $this->renderResult([
            'print' => ['from_result' => false, 'auto' => false],
            'filters' => ['enabled' => false],
            'button' => ['homescreen' => false],
            'picture' => ['enabled' => false, 'allow_delete' => false],
            'ui' => ['result_buttons' => false],
        ]);

        self::assertSame([], $this->commands($html));
        self::assertStringNotContainsString('stage-result__panel', $html);
        self::assertStringNotContainsString('print-help', $html);
    }

    public function testOtherModesKeepGeneralLabels(): void
    {
        $html = $this->renderResult(['picture' => ['enabled' => true], 'collage' => ['enabled' => true, 'layout' => '2+2-1']]);

        self::assertStringNotContainsString('Retake', $html);
        self::assertStringNotContainsString('No strip?', $html);
        self::assertStringContainsString('Nothing printed? Please ask our staff.', $html);
    }

    public function testStripDesignsReplaceTheLayout(): void
    {
        $designs = $this->createStub(StripDesignService::class);
        $designs->method('getDesigns')->willReturn(['holidays' => []]);
        $GLOBALS[StripDesignService::class] = $designs;
        try {
            $html = $this->renderResult(['collage' => ['enabled' => true, 'layout' => '2+2-1', 'allow_selection' => true]]);
        } finally {
            unset($GLOBALS[StripDesignService::class]);
        }

        self::assertStringContainsString('No strip? Please ask our staff.', $html);
    }

    public function testStartShowsOneBigButtonForOneMode(): void
    {
        $html = $this->renderStart(['picture' => ['enabled' => false], 'collage' => self::STRIP]);

        self::assertSame(1, substr_count($html, 'button--start'));
        self::assertStringContainsString('data-command="takeCollage"', $html);
        self::assertStringContainsString('Tap to start', $html);
    }

    public function testStartKeepsOneButtonPerMode(): void
    {
        $html = $this->renderStart(['picture' => ['enabled' => true], 'collage' => self::STRIP, 'video' => ['enabled' => true]]);

        self::assertSame(['takeCollage', 'takePic', 'takeVideo'], $this->commands($html));
        self::assertSame(3, substr_count($html, 'button--start'));
        self::assertStringNotContainsString('Tap to start', $html);
    }

    public function testStartKeepsTheTextOfACustomButton(): void
    {
        $html = $this->renderStart([
            'picture' => ['enabled' => false],
            'collage' => ['enabled' => false],
            'custom' => ['enabled' => true, 'btn_text' => 'Boomerang'],
        ]);

        self::assertStringContainsString('Boomerang', $html);
        self::assertStringNotContainsString('Tap to start', $html);
    }

    public function testWithoutTheLockTheHiddenCornerOpensTheStaffPanel(): void
    {
        $settings = [
            'ui' => ['admin_shortcut' => false],
            'login' => ['staff_panel' => true, 'staff_pin' => password_hash('4321', PASSWORD_DEFAULT)],
        ];
        self::assertStringContainsString('class="staff-lock ', $this->render('start.stafflock.php', $settings));
        self::assertStringNotContainsString('adminsettings()', $this->render('start.adminshortcut.php', $settings));

        $settings['ui']['start_lock'] = false;
        self::assertSame('', $this->render('start.stafflock.php', $settings));
        $corner = $this->render('start.adminshortcut.php', $settings);
        self::assertMatchesRegularExpression('/<button type="button" class="adminshortcut [^"]*adminshortcut--staff[^>]*aria-label="[^"]+"[^>]*adminsettings\(\)/', $corner);
        self::assertStringContainsString('staffpanel.js', $corner);
    }

    public function testStripMenuIsHiddenAndCanBeLeft(): void
    {
        $html = $this->render('stage.designs.php', ['collage' => self::STRIP]);

        self::assertStringContainsString('data-stage="designs"', $html);
        self::assertStringNotContainsString('stage--active', $html);
        self::assertMatchesRegularExpression('/<button[^>]*class="capture-cancel rotaryfocus" id="btnStripMenuCancel" aria-label="Cancel"/', $html);
        self::assertMatchesRegularExpression('/aria-labelledby="stripMenuTitle"/', $html);
    }

    public function testStripMenuTextsExist(): void
    {
        $texts = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach (['strip_design_title', 'strip_design_count_title', 'strip_design_photo', 'strip_design_photos', 'strip_design_or', 'strip_folder_title', 'strip_folder_strip', 'strip_folder_strips', 'strip_folder_more', 'back', 'cancel'] as $key) {
            self::assertNotEmpty($texts[$key] ?? '', $key);
        }
        self::assertStringContainsString('%s', $texts['strip_design_photos']);
        self::assertStringContainsString('%s', $texts['strip_folder_strips']);
    }

    /**
     * @return list<string>
     */
    private function commands(string $html): array
    {
        preg_match_all('/data-command="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    private function renderResult(array $settings): string
    {
        return $this->render('stage.results.php', array_replace_recursive([
            'picture' => ['enabled' => false],
            'collage' => self::STRIP,
            'gallery' => ['enabled' => false],
            'print' => ['from_result' => true],
        ], $settings));
    }

    private function renderStart(array $settings): string
    {
        return $this->render('actionBtn.php', ['gallery' => ['enabled' => false]] + $settings);
    }

    private function render(string $template, array $settings): string
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [$settings]);
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/template/components/' . $template;

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
