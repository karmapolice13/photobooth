<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\DownloadService;
use Photobooth\Service\EventService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\ScreenDesignService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\MotionUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\StartPageUtility;

$languageService = LanguageService::getInstance();
$assetService = AssetService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate($key), ENT_QUOTES);

$hasLogin = (bool) $config['login']['enabled'];
$samples = [];
try {
    foreach (ImageUtility::getDemoImages(6, random: false) as $file) {
        $size = getimagesize($file);
        if ($size !== false) {
            $samples[] = ['url' => PathUtility::getPublicPath($file), 'w' => $size[0], 'h' => $size[1]];
        }
    }
} catch (\Exception) {
    // The photos in the small strips stay empty. The page still works.
}

// The looks of the app in the order of the page, with what the small start page needs
$looks = [];
foreach (['normal' => [SeasonLookService::OFF]] + SeasonLookService::LOOKS as $group => $names) {
    foreach ($names as $look) {
        $looks[] = [
            'look' => $look,
            'group' => $group,
            'name' => $languageService->translate('screens:name_' . $look),
            'picture' => $assetService->getUrl(SeasonLookService::getPicture($look)),
            'view' => $look === SeasonLookService::OFF ? null : ScreenDesignService::getInstance()->getAppView($look),
        ];
    }
}
// The start page for each choice of its two buttons. Everything else on it is that of the shop.
$starts = [];
foreach (['strip photo' => [true, true], 'strip' => [true, false], 'photo' => [false, true]] as $name => [$hasStrip, $hasPhoto]) {
    $starts[$name] = StartPageUtility::describe(array_replace_recursive($config, ['collage' => ['enabled' => $hasStrip], 'picture' => ['enabled' => $hasPhoto]]));
}

$collageConfig = CollageConfigFactory::fromConfig($config);
$prefixes = '/^(?:events_|usb_|screens:)/';
$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    'downloadUrl' => PathUtility::getPublicPath('admin/download'),
    'stripsUrl' => PathUtility::getPublicPath('admin/strips'),
    // Dates are those of the booth, also on the phone of the owner.
    'timeZone' => date_default_timezone_get(),
    'kinds' => EventService::KINDS,
    'maxName' => EventService::MAX_NAME,
    'maxHostLine' => EventService::MAX_HOST_LINE,
    'maxLimit' => EventService::MAX_LIMIT,
    'canDownload' => $hasLogin && DownloadService::getInstance()->isTested(),
    'samples' => $samples,
    'cameraFlip' => $collageConfig->pictureFlip,
    'cameraRotation' => $collageConfig->pictureRotation,
    'looks' => $looks,
    'starts' => $starts,
    // Only for the preview, so without HTML
    'shopTexts' => array_values(array_filter(array_map(
        static fn (string $name): string => $config['start_screen'][$name . '_visible'] ? trim(strip_tags((string) $config['start_screen'][$name])) : '',
        ['title', 'subtitle']
    ), static fn (string $words): bool => $words !== '')),
    // Guests pay in the shop, so an event can also be paid by guests.
    'hasCash' => (bool) $config['cash']['enabled'],
    'isCameraBehind' => SeasonLookService::isCameraBehind($config),
    'logos' => array_map(static fn (?string $file): ?string => $file === null ? null : $assetService->getUrl('resources/img/brand/' . $file), ScreenDesignService::LOGOS),
    'minContrast' => ScreenDesignService::MIN_CONTRAST,
    // Words of the guest screens, for the small pictures
    'startLabel' => $languageService->translate('tap_to_start'),
    'menuLabel' => $languageService->translate('strip_design_title'),
    'galleryLabel' => $languageService->translate('gallery'),
    'printLabel' => $languageService->translate('print'),
    // The animation menu
    'motionValues' => MotionUtility::VALUES,
    'motionSets' => MotionUtility::SETS,
    'shapes' => $assetService->getUrl('resources/img/motion/scenes.svg'),
    'guests' => $assetService->getUrl('resources/img/motion/guests.svg'),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => preg_match($prefixes, $key) === 1, ARRAY_FILTER_USE_KEY),
];
// The guide is built with the FAQ. Before that, the link leads to the FAQ itself.
$guide = 'faq/faq/events';
$guideUrl = PathUtility::getPublicPath(is_file(PathUtility::getAbsolutePath($guide . '/index.html')) ? $guide : 'faq') . '/';

// Buttons, cards, and questions look like those of the QR Download page, screens and animations like on Booth Screens.
$adminStyles = ['resources/css/fonts.css', 'resources/css/admin-download.css', 'resources/css/admin-screens.css', 'resources/css/admin-events.css'];
$pageTitle = $languageService->translate('events_title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup events" id="events" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <?= getAdminBar(
        $languageService->translate('events_title'),
        PathUtility::getPublicPath('admin'),
        $languageService->translate('events_back_to_settings'),
        '<a class="qr-button qr-button--plain" href="' . htmlspecialchars($guideUrl, ENT_QUOTES) . '" target="_blank" rel="noopener"><i class="fa fa-circle-question" aria-hidden="true"></i> ' . $t('events_guide') . '</a>'
    ) ?>

    <main class="qr-setup__main">
<?php if (!$hasLogin): ?>
        <section class="qr-card qr-card--warning">
            <h2><i class="fa fa-lock" aria-hidden="true"></i> <?= $t('events_login_off_title') ?></h2>
            <p><?= $t('events_login_off_text') ?></p>
            <a class="qr-button" href="<?= PathUtility::getPublicPath('admin') ?>#authentication"><?= $t('events_login_off_open') ?></a>
        </section>
<?php else: ?>
        <div id="events-usb" hidden></div>
        <div id="events-list"><p class="qr-card" role="status"><?= $t('events_loading') ?></p></div>
        <div id="events-form" hidden></div>
<?php endif; ?>
    </main>
    <dialog class="qr-dialog" id="events-dialog" aria-labelledby="events-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
foreach (['stripsMath', 'motion-menu', 'event-pictures', 'event-form', 'usb-copy', 'events'] as $script) {
    echo '<script src="' . $assetService->getUrl('resources/js/admin/' . $script . '.js') . '"></script>';
}
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
