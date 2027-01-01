<?php

require_once 'lib/boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\ProcessService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ReadyPageUtility;
use Photobooth\Utility\StartPageUtility;
use Photobooth\Utility\ThanksPageUtility;
use Photobooth\Utility\ThemeUtility;

$assetService = AssetService::getInstance();
$noCacheFlag = !empty($_GET['refresh']);

if (!isset($_SESSION['asset_extra_version'])) {
    $_SESSION['asset_extra_version'] = '';
}

if ($noCacheFlag) {
    $_SESSION['asset_extra_version'] = (string) time();
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

$assetService->setExtraVersion($_SESSION['asset_extra_version'] ?: null);

if (!$config['ui']['skip_welcome']) {
    if (!is_file(PathUtility::getAbsolutePath('welcome/.skip_welcome'))) {
        header('location: ' . PathUtility::getPublicPath('welcome'));
        exit();
    }
}

// Login / Authentication check
if (
    !$config['login']['enabled'] ||
    in_array($_SERVER['REMOTE_ADDR'] ?? '', $config['protect']['ip_whitelist'] ?? [], true) ||
    (!$config['protect']['localhost_index'] && (isset($_SERVER['SERVER_ADDR']) && $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR'])) ||
    ((isset($_SESSION['auth']) && $_SESSION['auth'] === true) || !$config['protect']['index'])
) {
    LanguageService::getInstance()->setForWholePrints(StripDesignService::getInstance()->hasWholePrints());
    $pageTitle = ApplicationService::getInstance()->getTitle();
    // Only the gallery needs these files.
    $photoswipe = (bool) $config['gallery']['enabled'];
    $randomImage = false;
    $remoteBuzzer = true;
} else {
    header('location: ' . $config['protect']['index_redirect']);
    exit();
}

$useGalleryStatusBar = true;
// The next guests get the next screen of a random theme at once, so they never see the old one.
SeasonLookService::getInstance()->moveOn($config, $_SERVER);
$season = SeasonLookService::getInstance()->describe($config);
$isCameraBehind = SeasonLookService::isCameraBehind($config);
include PathUtility::getAbsolutePath('template/components/main.head.php');
?>

<body id="<?= ThemeUtility::getEventId($config) ?>" class="gallery-mode--overlay <?= $isCameraBehind ? 'camera-behind' : '' ?>" data-start-page="<?= StartPageUtility::getVersion($config) ?>">
<?php
// The camera picture takes its place.
if (!$isCameraBehind) {
    include PathUtility::getAbsolutePath('template/components/video.background.php');
}
?>
<?php include PathUtility::getAbsolutePath('template/components/preview.php'); ?>

<?php if ($config['video']['enabled'] && $config['video']['animation']): ?>
    <div id="videoAnimation">
        <ul class="left">
            <?php for ($i = 1; $i <= 50; $i++) {
                print '<li class="reel-item"></li>';
            } ?>
        </ul>
        <ul class="right">
            <?php for ($i = 1; $i <= 50; $i++) {
                print '<li class="reel-item"></li>';
            } ?>
        </ul>
    </div>
<?php endif; ?>
<?php
$privateStageStart = PathUtility::getAbsolutePath('private/components/stage.start.php');
$stageStart = PathUtility::getAbsolutePath('template/components/stage.start.php');

include file_exists($privateStageStart) ? $privateStageStart : $stageStart;
if (!$config['ui']['selfie_mode']) {
    if ($config['collage']['enabled']) {
        include PathUtility::getAbsolutePath('template/components/stage.designs.php');
        if (ReadyPageUtility::isOn($config)) {
            include PathUtility::getAbsolutePath('template/components/stage.ready.php');
        }
    }
    include PathUtility::getAbsolutePath('template/components/stage.loader.php');
    include PathUtility::getAbsolutePath('template/components/stage.results.php');
    if (ThanksPageUtility::isOn($config)) {
        include PathUtility::getAbsolutePath('template/components/stage.thanks.php');
    }
}

if ($config['gallery']['enabled']) {
    include PathUtility::getAbsolutePath('template/components/gallery.php');
}

if (($config['filters']['enabled'] || $config['filters']['page']) && !$config['ui']['selfie_mode']) {
    include PathUtility::getAbsolutePath('template/components/filter.php');
}

include PathUtility::getAbsolutePath('template/components/main.footer.php');

if ($config['ui']['selfie_mode']) {
    echo '<script src="' . $assetService->getUrl('resources/js/selfie.js') . '"></script>';
}
?>

<script src="<?=$assetService->getUrl('resources/js/preview.js')?>"></script>
<script src="<?=$assetService->getUrl('resources/js/virtualKeyboard.js')?>"></script>
    <script src="<?=$assetService->getUrl('resources/js/screensaver.js')?>"></script>
    <script src="<?=$assetService->getUrl('resources/js/core.js')?>"></script>

<?php include PathUtility::getAbsolutePath('template/components/start.adminshortcut.php'); ?>
<?php ProcessService::getInstance()->boot(); ?>

<script>
    // Only available on localhost or over HTTPS
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker
            .register(<?= json_encode(PathUtility::getPublicPath('sw.js'), JSON_THROW_ON_ERROR) ?>, { updateViaCache: 'none' })
            .catch((error) => console.log('Offline cache is not available:', String(error)));
    }
</script>
<?php if ($noCacheFlag): ?>
<script>
    (function () {
        try {
            const url = new URL(window.location.href);
            url.searchParams.delete('refresh');
            window.history.replaceState(null, '', url.toString());
        } catch (e) {
            // ignore
        }
    })();
</script>
<?php endif; ?>
</body>
</html>
