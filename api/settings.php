<?php

use Photobooth\Configuration\FrontendConfiguration;
use Photobooth\Environment;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\StripDesignService;
use Photobooth\Service\StripFolderService;

require_once '../lib/boot.php';

use Photobooth\Utility\PathUtility;

header('Content-Type: application/javascript');

$config = FrontendConfiguration::create(ConfigurationService::getInstance()->getConfiguration());

if (!empty($config['logo']['path'])) {
    $config['logo']['path'] = PathUtility::getPublicPath($config['logo']['path']);
}
if (!empty($config['ui']['shutter_cheese_img'])) {
    $config['ui']['shutter_cheese_img'] = PathUtility::getPublicPath($config['ui']['shutter_cheese_img']);
}
if (!empty($config['picture']['frame'])) {
    $config['picture']['frame'] = PathUtility::getPublicPath($config['picture']['frame']);
}
if (!empty($config['collage']['background'])) {
    $config['collage']['background'] = PathUtility::getPublicPath($config['collage']['background']);
}
if (!empty($config['collage']['frame'])) {
    $config['collage']['frame'] = PathUtility::getPublicPath($config['collage']['frame']);
}
if (!empty($config['background']['defaults'])) {
    $config['background']['defaults'] = PathUtility::getPublicPath($config['background']['defaults']);
}
if (!empty($config['background']['admin'])) {
    $config['background']['admin'] = PathUtility::getPublicPath($config['background']['admin']);
}
if (!empty($config['screensaver']['image_source']) && $config['screensaver']['mode'] !== 'folder') {
    $config['screensaver']['image_source'] = PathUtility::getPublicPath($config['screensaver']['image_source']);
}
if (!empty($config['screensaver']['video_source'])) {
    $config['screensaver']['video_source'] = PathUtility::getPublicPath($config['screensaver']['video_source']);
}
if (!empty($config['screensaver']['text_font'])) {
    $config['screensaver']['text_font'] = PathUtility::getPublicPath($config['screensaver']['text_font']);
}
if (!empty($config['fonts']['start_screen_title'])) {
    $config['fonts']['start_screen_title'] = PathUtility::getPublicPath($config['fonts']['start_screen_title']);
}
if (!empty($config['fonts']['event_text'])) {
    $config['fonts']['event_text'] = PathUtility::getPublicPath($config['fonts']['event_text']);
}
if (!empty($config['fonts']['screensaver_text'])) {
    $config['fonts']['screensaver_text'] = PathUtility::getPublicPath($config['fonts']['screensaver_text']);
}
if (!empty($config['fonts']['gallery_title'])) {
    $config['fonts']['gallery_title'] = PathUtility::getPublicPath($config['fonts']['gallery_title']);
}
if (empty($config['screensaver']['text_position'])) {
    $config['screensaver']['text_position'] = 'center';
}

$config['strip_designs'] = empty($config['collage']['enabled']) ? [] : StripDesignService::getInstance()->getMenu();
$config['strip_folders'] = StripFolderService::getInstance()->getMenuFolders($config['strip_designs']);
// Designs can have dates, so a page that is still open then asks api/stripMenu.php.
$config['strip_designs_seconds'] = StripDesignService::getInstance()->getSecondsUntilTomorrow();

echo 'const config = ' . json_encode($config) . ';';
// Server paths are only needed by the Node.js services, which read them on the command line.
$environment = (new Environment())->jsonSerialize();
unset($environment['absoluteFolders']);

echo 'const environment = ' . json_encode($environment) . ';';
echo 'const csrf = { key: "csrf", token: "' . $_SESSION['csrf'] . '" };';
