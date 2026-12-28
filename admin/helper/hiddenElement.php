<?php

use Photobooth\Environment;

/**
 * Tell what shows a hidden setting: "advanced" or "expert" for the view, and "experimental" for the experimental settings.
 * Empty for a visible setting, and for one that this computer never shows.
 */
function getMissingView(array $section, array $setting, ?string $operatingSystem = null): string
{
    global $config;
    $levels = ['basic', 'advanced', 'expert'];
    $current = (int) array_search($config['adminpanel']['view'], $levels, true);
    $needed = $current;
    $isExperimental = false;

    foreach ([$section, $setting] as $part) {
        $platform = $part['platform'] ?? 'all';
        if (($part['type'] ?? '') === 'hidden' || ($platform !== 'all' && $platform !== ($operatingSystem ?? Environment::getOperatingSystem()))) {
            return '';
        }
        $view = empty($part['view']) ? 'expert' : $part['view'];
        if ($view === 'experimental') {
            $isExperimental = $isExperimental || !$config['adminpanel']['experimental_settings'];
        } else {
            $needed = max($needed, (int) array_search($view, $levels, true));
        }
    }

    return trim(($needed > $current ? $levels[$needed] : '') . ($isExperimental ? ' experimental' : ''));
}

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
