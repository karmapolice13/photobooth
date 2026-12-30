<?php

use Photobooth\Service\AssetService;
use Photobooth\Utility\PathUtility;

if ($config['logo']['enabled']) {
    $logo = PathUtility::toProjectRelative($config['logo']['path']);
    // With a version in its address, the browser keeps the logo and does not ask for it at every start page.
    $logo = PathUtility::isUrl($logo) ? $logo : AssetService::getInstance()->getUrl(ltrim($logo, '/'));
    echo '
        <div class="logo logo--' . ($config['logo']['position'] ?? 'center') . '">
            <img src="' . htmlspecialchars($logo) . '">
        </div>
    ';
}
