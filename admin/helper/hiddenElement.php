<?php

use Photobooth\Environment;

/**
 * Tell which class a section, setting, or menu entry gets. Hidden settings stay in the form, so saving keeps their values.
 */
function isElementHidden($element_class, $setting, ?string $operatingSystem = null)
{
    global $config;
    if (empty($setting['view'])) {
        $setting['view'] = 'expert';
    }

    switch ($setting['view']) {
        case 'experimental':
            if (!$config['adminpanel']['experimental_settings']) {
                $element_class = 'hidden';
            }
            break;
        case 'expert':
            if ($config['adminpanel']['view'] == 'advanced') {
                $element_class = 'hidden';
            }
            if ($config['adminpanel']['view'] == 'basic') {
                $element_class = 'hidden';
            }
            break;
        case 'advanced':
            if ($config['adminpanel']['view'] == 'basic') {
                $element_class = 'hidden';
            }
            break;
        case 'basic':
            break;
    }

    $platform = $setting['platform'] ?? 'all';
    if ($platform !== 'all' && $platform !== ($operatingSystem ?? Environment::getOperatingSystem())) {
        $element_class = 'hidden';
    }

    if (isset($setting['type']) && $setting['type'] == 'hidden') {
        $element_class = 'hidden';
    }

    return $element_class;
}
