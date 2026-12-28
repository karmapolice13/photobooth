<?php

require_once '../lib/boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

// Login / Authentication check
if (!(
    !$config['login']['enabled'] ||
    (!$config['protect']['localhost_manual'] && isset($_SERVER['SERVER_ADDR']) &&  $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR']) ||
    (isset($_SESSION['auth']) && $_SESSION['auth'] === true) || !$config['protect']['manual']
)) {
    header('location: ' . PathUtility::getPublicPath('login'));
    exit();
}

$configsetup = require PathUtility::getAbsolutePath('lib/configsetup.inc.php');

$languageService = LanguageService::getInstance();

$appName    = ApplicationService::getInstance()->getTitle();
$appVersion = ApplicationService::getInstance()->getVersion();
$page       = 'Manual';
$pageTitle  = $page . ' - ' . $appName . ' (' . $appVersion . ')';

include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

?>
    <div class="fixed inset-0 flex flex-col md:flex-row bg-brand-2">
<?php
$sidebarHeadline = $page;
include PathUtility::getAbsolutePath('admin/components/sidebar.php');
?>
        <main class="adminContent flex-1 min-w-0 min-h-0 pb-4 overflow-x-hidden overflow-y-auto">
            <form>
<?php
$i = 0;
foreach ($configsetup as $panel => $fields) {
    $panelHidden = 'visible';
    if (empty($fields['view'])) {
        $fields['view'] = 'basic';
    }
    switch ($fields['view']) {
        case 'experimental':
            if (!$config['adminpanel']['experimental_settings']) {
                $panelHidden = 'hidden';
            }
            // no break
        case 'expert':
            if ($config['adminpanel']['view'] == 'advanced') {
                $panelHidden = 'hidden';
            }
            if ($config['adminpanel']['view'] == 'basic') {
                $panelHidden = 'hidden';
            }
            // no break
        case 'advanced':
            if ($config['adminpanel']['view'] == 'basic') {
                $panelHidden = 'hidden';
            }
            // no break
        case 'basic':
            break;
    }

    // headline
    echo '<div id="' . $panel . '" class="adminSection ' . $panelHidden . '">';
    echo '<h2 class="text-brand-1 text-xl font-bold pt-6 px-4 lg:px-6 mb-3">' . $languageService->translate($panel) . '</h2>';
    echo '<div class="px-4 lg:px-6">';
    echo '<div class="qr-card">';

    foreach ($fields as $key => $field) {
        if ($key == 'platform' || $key == 'view') {
            continue;
        }

        if (!isset($field['view'])) {
            $field['view'] = 'basic';
        }

        switch ($field['view']) {
            case 'expert':
                if ($config['adminpanel']['view'] == 'advanced') {
                    $field['type'] = 'hidden';
                }
                // no break
            case 'advanced':
                if ($config['adminpanel']['view'] == 'basic') {
                    $field['type'] = 'hidden';
                }
                // no break
            case 'basic':
                break;
        }

        switch ($field['type']) {
            case 'checkbox':
                echo '<div class="w-full max-w-3xl pb-3 mb-3 border-b border-solid border-gray-200">';
                echo '<h3 class="text-brand-1 text-md font-bold mb-1">' . $languageService->translate($panel . ':' . $key) . '</h3>';
                echo '<p class="leading-normal">' . $languageService->translate('manual:' . $panel . ':' . $key) . '</p>';
                echo '</div>';
                break;
            case 'multi-select':
            case 'range':
            case 'select':
            case 'input':
            case 'password':
                echo '<div class="w-full max-w-3xl pb-3 mb-3 border-b border-solid border-gray-200">';
                echo '<h3 class="text-brand-1 text-md font-bold mb-1">' . $languageService->translate($panel . ':' . $key) . '</h3>';
                echo '<p class="leading-normal">' . $languageService->translate('manual:' . $panel . ':' . $key) . '</p>';
                echo '</div>';
                break;
            case 'color':
            case 'hidden':
                if (is_string($field['value'])) {
                    echo '<input type="hidden" name="' . $field['name'] . '" value="' . $field['value'] . '"/>';
                }
                break;
        }
    }
    echo '</div>';
    echo '</div>';
    echo '</div>';
    $i++;
}
?>
                                <div class="pt-4 px-4 lg:px-6">
                                    <a href="<?=PathUtility::getPublicPath('faq')?>" class="qr-link mr-6" title="FAQ" target="newwin">
                                        <?=$languageService->translate('show_faq')?>
                                        <i class="<?php echo $config['icons']['faq']; ?>"></i>
                                    </a>
                                    <a href="https://photoboothproject.github.io" target="_blank" class="qr-link">
                                        <?=$languageService->translate('show_wiki')?>
                                    </a>
                                </div>
            </form>
        </main>
    </div>

<?php

include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
