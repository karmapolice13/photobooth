<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\PathUtility;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\Loader\JsonFileLoader;
use Symfony\Component\Translation\Translator;

class LanguageService
{
    /** Texts for guests that speak of a strip. "whole_print:" in front gives the text for prints without a cut. */
    public const STRIP_TEXTS = ['looks_done', 'newCollage', 'print_help_strip', 'strip_design_title', 'strip_resume_title', 'takeCollage'];

    /** Groups of texts that no script of a guest page reads. LanguageServiceTest finds a text that is missing there. */
    private const ADMIN_GROUPS = [
        'activity', 'authentication', 'backup', 'cash', 'cleanup', 'collage', 'commands', 'custom', 'debugpanel', 'events', 'file_upload', 'fonts', 'frontpage', 'ftp',
        'gallery', 'general', 'get_request', 'jpeg_quality', 'manual', 'outbox', 'pictures', 'power', 'preview', 'print_alignment', 'qr',
        'remotebuzzer', 'reset', 'screens', 'settings_check', 'settings_group', 'slideshow', 'sound', 'strips', 'summary', 'synctodrive',
        'template', 'userinterface', 'version', 'video',
    ];

    private bool $isForWholePrints = false;
    private string $locale;
    private Translator $translator;
    private ?MessageCatalogueInterface $catalogue = null;
    private NamedLogger $logger;
    /** @var array<string,bool> */
    private array $missingLogged = [];

    public function __construct()
    {
        $this->locale = ConfigurationService::getInstance()->getConfiguration()['ui']['language'];

        $translator = new Translator($this->locale);
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('json', new JsonFileLoader());

        $path = PathUtility::getAbsolutePath(FolderEnum::LANG->value);
        if (PathUtility::isAbsolutePath($path)) {
            foreach (new \DirectoryIterator($path) as $file) {
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'json') {
                    continue;
                }
                $translator->addResource('json', $path . '/' . $file->getFilename(), $file->getBasename('.' . $file->getExtension()), 'photobooth');
            }
        }

        $this->translator = $translator;
        $this->logger = LoggerService::getInstance()->getLogger('i18n');

        // Only keep the catalogue cached when debug logging is enabled to avoid overhead in production
        if ($this->logger->getLevel() >= 2) {
            $this->catalogue = $translator->getCatalogue($this->locale);
        }
    }

    /** Only for the pages that guests see */
    public function setForWholePrints(bool $isForWholePrints): void
    {
        $this->isForWholePrints = $isForWholePrints;
    }

    public function translate(string $id): string
    {
        if ($this->isForWholePrints && in_array($id, self::STRIP_TEXTS, true)) {
            $id = 'whole_print:' . $id;
        }
        $translated = $this->translator->trans($id, [], 'photobooth');

        // Detect locale-specific misses even if a fallback string was returned
        $isDefinedInLocale = $this->catalogue?->defines($id, 'photobooth') ?? true;

        if (!$isDefinedInLocale && !isset($this->missingLogged[$id])) {
            $this->missingLogged[$id] = true;
            $this->logger->debug('Missing translation', [
                'key'    => $id,
                'locale' => $this->locale,
            ]);
        }

        return $translated;
    }

    public function all(): array
    {
        $fallbackLang = $this->translator->getCatalogue('en')->all('photobooth');
        $currentLang = $this->translator->getCatalogue($this->locale)->all('photobooth');

        $texts = array_replace($fallbackLang, $currentLang);
        foreach ($this->isForWholePrints ? self::STRIP_TEXTS : [] as $id) {
            $texts[$id] = $texts['whole_print:' . $id] ?? $texts[$id];
        }

        return $texts;
    }

    /**
     * The texts for the scripts of the pages that guests see. They load at every start page, so the texts of the admin panel are left out.
     *
     * @return array<string,string>
     */
    public function forGuests(): array
    {
        // Of the QR download, the staff panel only shows why an upload waits.
        return array_filter(
            $this->all(),
            static fn (string $id): bool => str_starts_with($id, 'qr_download:')
                ? str_starts_with($id, 'qr_download:reason_')
                : !in_array(strstr($id, ':', true), self::ADMIN_GROUPS, true),
            ARRAY_FILTER_USE_KEY
        );
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
