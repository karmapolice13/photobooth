<?php

namespace Photobooth;

use Photobooth\Service\LanguageService;

/**
 * Class HealthCheck
 *
 * Performs a health check on the PHP environment.
 */
class HealthCheck
{
    public const MINIMUM_PHP_VERSION = '8.2.0';
    public const REQUIRED_PHP_EXTENSIONS = [
        'gd',
        'mbstring',
        'xml',
        'zip'
    ];

    public bool $healthStatus = true;

    private LanguageService $languageService;

    public function __construct()
    {
        if (version_compare(self::phpVersion(), self::MINIMUM_PHP_VERSION, '<')) {
            $this->healthStatus = false;
        }
        foreach (self::REQUIRED_PHP_EXTENSIONS as $extension) {
            if (!extension_loaded($extension)) {
                $this->healthStatus = false;
            }
        }

        $this->languageService = LanguageService::getInstance();
    }

    public static function phpVersion(): string
    {
        return \PHP_VERSION;
    }

    public function renderReport(): string
    {
        $content = [];

        $line = static fn (bool $isGood, string $text): string => '<li><i class="fa ' . ($isGood ? 'fa-check' : 'fa-times') . '" aria-hidden="true"></i><span>' . $text . '</span></li>';

        $content[] = '<div class="adminReport">';
        $content[] = '<h2>' . $this->languageService->translate('healthStatus') . '</h2>';
        $content[] = '<p class="qr-note my-3' . ($this->healthStatus ? '' : ' qr-note--error') . '"><b>' . $this->languageService->translate($this->healthStatus ? 'healthGood' : 'healthError') . '</b></p>';
        $content[] = '<ul>';
        $isSupported = version_compare(self::phpVersion(), self::MINIMUM_PHP_VERSION, '>=');
        $text = $this->languageService->translate('currentPhpVersion') . ' ' . self::phpVersion() . '<br>'
            . $this->languageService->translate($isSupported ? 'phpVersionOk' : 'phpVersionError');
        if (!$isSupported) {
            $text .= '<br>' . $this->languageService->translate('phpVersionWarning') . ' ' . $this->languageService->translate('phpUpdateRequired');
        }
        $content[] = $line($isSupported, $text);
        foreach (self::REQUIRED_PHP_EXTENSIONS as $extension) {
            $isLoaded = extension_loaded($extension);
            $content[] = $line($isLoaded, sprintf($this->languageService->translate($isLoaded ? 'php-extension-enabled' : 'php-extension-disabled'), $extension));
        }
        $content[] = '</ul>';
        $content[] = '</div>';

        return implode('', $content);
    }
}
