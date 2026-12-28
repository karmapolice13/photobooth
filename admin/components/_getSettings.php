<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminInput;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();

$settingsGroups = require PathUtility::getAbsolutePath('lib/settingsgroups.inc.php');
AdminInput::setList(true);

foreach ($configsetup as $section => $fields) {

    // hidden
    $hiddenSection = 'visible';
    $sectionId = 'id="' . $section . '"';
    if (isElementHidden('setting_section ', $fields) == 'hidden') {
        $sectionId = '';
        $hiddenSection = 'hidden';
    }

    // section container
    echo '<section class="adminSection ' . $hiddenSection . '" ' . $sectionId . '>';
    echo '<h2 class="adminSection-title">' . $languageService->translate($section) . '</h2>';

    $groups = groupSettings($fields, $settingsGroups[$section] ?? []);
    foreach ($groups as ['name' => $group, 'rows' => $rows]) {
        $isVisible = static fn (string $key): bool => isElementHidden('setting_element', $fields[$key]) !== 'hidden';
        $hasVisible = array_filter(array_merge(...$rows), $isVisible) !== [];
        echo '<div class="adminGroup' . ($hasVisible ? '' : ' hidden') . '">';
        if (count($groups) > 1) {
            echo '<h3 class="adminGroup-title">' . $languageService->translate($group === '' ? 'settings_group:other' : 'settings_group:' . $section . ':' . $group) . '</h3>';
        }

        foreach ($rows as $keys) {
            $isPair = count(array_filter($keys, $isVisible)) > 1;
            echo $isPair ? '<div class="adminPair">' : '';
            foreach ($keys as $key) {
                $setting = $fields[$key];
                $i18ntag = $section . ':' . $key;
                $className = 'adminSettingCard';
                $className .= in_array($setting['type'], ['textarea', 'list', 'theme'], true) || ($setting['type'] === 'input' && $section === 'commands') ? ' adminSettingCard--wide' : '';
                $className .= $isVisible($key) ? '' : ' hidden';
                $needs = getMissingView($fields, $setting);
                echo '<!-- ' . strtoupper($setting['type']) . ' ' . strtoupper($setting['name']) . ' -->';
                echo '<div class="' . $className . '" id="' . $i18ntag . '"' . ($needs === '' ? '' : ' data-needs="' . $needs . '"') . '>';

                $isThemeField = ($setting['data-theme-field'] ?? '') === 'true' || ($setting['data-theme-field'] ?? false) === true;
                AdminInput::setThemeFieldFlag($isThemeField);

                // Populate setting elements by type

                switch ($setting['type']) {
                    case 'icon':
                        echo AdminInput::renderIcon($setting, $i18ntag);
                        break;
                    case 'input':
                    case 'number':
                        echo AdminInput::renderInput($setting, $i18ntag);
                        break;
                    case 'password':
                        echo AdminInput::renderPassword($setting, $i18ntag);
                        break;
                    case 'textarea':
                        echo AdminInput::renderTextarea($setting, $i18ntag);
                        break;
                    case 'range':
                        echo AdminInput::renderRange($setting, $i18ntag);
                        break;
                    case 'color':
                        echo AdminInput::renderColor($setting, $i18ntag);
                        break;
                    case 'info':
                        echo AdminInput::renderInfo($setting, $i18ntag);
                        break;
                    case 'hidden':
                        echo AdminInput::renderHidden($setting);
                        break;
                    case 'checkbox':
                        echo AdminInput::renderCheckbox($setting, $i18ntag);
                        break;
                    case 'toggle-button-group':
                        echo AdminInput::renderToggleButtonGroup($setting, $i18ntag);
                        break;
                    case 'toggle-button-group-modal':
                        echo AdminInput::renderToggleButtonGroupModal($setting, $i18ntag);
                        break;
                    case 'multi-select':
                    case 'select':
                        echo AdminInput::renderSelect($setting, $i18ntag);
                        break;
                    case 'button':
                        echo AdminInput::renderButton($setting, $i18ntag, $key, $config);
                        break;
                    case 'image':
                        echo AdminInput::renderImageSelect($setting, $i18ntag);
                        break;
                    case 'font':
                        echo AdminInput::renderFontSelect($setting, $i18ntag);
                        break;
                    case 'video':
                        echo AdminInput::renderVideoSelect($setting, $i18ntag);
                        break;
                    case 'list':
                        echo AdminInput::renderList($setting, $i18ntag);
                        break;
                    case 'theme':
                        echo AdminInput::renderTheme($setting, 'theme_title');
                        break;
                }

                echo '</div>';
            }
            echo $isPair ? '</div>' : '';
        }
        echo '</div>';
    }
    echo '</section>';
}
AdminInput::setList(false);
