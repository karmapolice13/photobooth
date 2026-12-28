<?php

require_once __DIR__ . '/admin_boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$appName = ApplicationService::getInstance()->getTitle();
$appVersion = ApplicationService::getInstance()->getVersion();
$page = LanguageService::getInstance()->translate('admin_panel');

$pageTitle = $page . ' - ' . $appName . ' (' . $appVersion . ')';
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

$showConfigLoader = true;
require_once PathUtility::getAbsolutePath('admin/components/loader.admin.php');
$configsetup = require PathUtility::getAbsolutePath('lib/configsetup.inc.php');

?>

    <div class="fixed inset-0 flex flex-col md:flex-row bg-brand-2">
        <?php
            $sidebarHeadline = $page;
include PathUtility::getAbsolutePath('admin/components/sidebar.php');
?>
        <main class="flex flex-1 flex-col min-w-0 min-h-0">
            <?php include PathUtility::getAbsolutePath('admin/components/content.php'); ?>
        </main>
    </div>

<?php

include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
