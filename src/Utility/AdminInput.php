<?php

namespace Photobooth\Utility;

use Photobooth\Collage;
use Photobooth\Enum\CollageLayoutEnum;
use Photobooth\Enum\Interface\LabelInterface;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\ThemeService;

class AdminInput
{
    protected static bool $themeField = false;
    private static bool $isList = false;
    private static int $idCount = 0;

    public static function setThemeFieldFlag(bool $isThemeField): void
    {
        self::$themeField = $isThemeField;
    }

    /**
     * The settings of the admin panel are a list: name and help text on the left, the control on the right.
     * Without this, the name is above the control and the help text opens with a button.
     */
    public static function setList(bool $isList): void
    {
        self::$isList = $isList;
    }

    /**
     * The layout generator shows the same setting once per photo.
     */
    private static function createId(string $name): string
    {
        return $name . '-' . ++self::$idCount;
    }

    protected static function buildAttributes(array $setting): string
    {
        $attributes = '';

        if (isset($setting['attributes'])) {
            foreach ($setting['attributes'] as $key => $prop) {
                $attributes .= $key . '="' . $prop . '" ';
            }
        }

        foreach ($setting as $key => $value) {
            if (str_starts_with($key, 'data-')) {
                $attributes .= $key . '="' . $value . '" ';
            }
        }

        return $attributes;
    }

    public static function renderInput(array $setting, string $label): string
    {
        $id = self::createId($label);
        $attributes = self::buildAttributes($setting);
        $type = htmlspecialchars((string) ($setting['type'] ?? 'text'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = htmlspecialchars((string) ($setting['name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $value = htmlspecialchars((string) ($setting['value'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
        $placeholder = htmlspecialchars((string) ($setting['placeholder'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);

        return self::renderRow($label, $id, '
            <input
                id="' . $id . '"
                class="adminField mt-auto"
                type="' . $type . '"
                name="' . $name . '"
                value="' . $value . '"
                placeholder="' . $placeholder . '"
				' . $attributes . '
            />
        ');
    }

    public static function renderPassword(array $setting, string $label): string
    {
        $id = self::createId($label);
        // The browser must not fill in the password of the login here
        $setting['attributes'] = ['autocomplete' => 'new-password'] + ($setting['attributes'] ?? []);

        return self::renderRow($label, $id, self::renderPasswordField($id, $setting['name'], LanguageService::getInstance()->translate($label), self::buildAttributes($setting), $setting['value'] ?? '', $setting['placeholder'] ?? ''));
    }

    /**
     * A field for a password or PIN with a button that shows the text. assets/js/admin/index.js handles the button.
     */
    public static function renderPasswordField(string $id, string $name, string $title, string $attributes = '', string $value = '', string $placeholder = ''): string
    {
        global $config;
        $languageService = LanguageService::getInstance();
        $escape = static fn (string $text, bool $isDouble = true): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $isDouble);
        $title = trim(strip_tags($title), ': ');
        $show = $escape(sprintf($languageService->translate('password_show'), $title), false);
        $hide = $escape(sprintf($languageService->translate('password_hide'), $title), false);

        return '<div class="adminPassword mt-auto">
                <input
                    id="' . $escape($id) . '"
                    class="adminField"
                    type="password"
                    name="' . $escape($name) . '"
                    value="' . $escape($value, false) . '"
                    placeholder="' . $escape($placeholder, false) . '"
                    ' . $attributes . '
                />
                <button type="button" class="adminPassword-toggle" aria-controls="' . $escape($id) . '" aria-label="' . $show . '" title="' . $show . '" data-other-label="' . $hide . '" data-icons="' . $escape($config['icons']['password_toggle'] ?? 'fa-eye fa-eye-slash') . '"><i class="' . $escape($config['icons']['password_visibility'] ?? 'fa fa-eye') . '" aria-hidden="true"></i></button>
            </div>';
    }

    public static function renderTextarea(array $setting, string $label): string
    {
        $id = $label . '-input';

        return self::renderRow($label, $id, '
            <textarea id="' . $id . '"
                class="adminField font-mono"
                name="' . $setting['name'] . '" rows="8" spellcheck="false" ' . self::buildAttributes($setting) . '>
' . htmlspecialchars($setting['value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</textarea>');
    }

    public static function renderHidden(array $setting): string
    {
        return '<input type="hidden" name="' . $setting['name'] . '" value="' . $setting['value'] . '"/>';
    }

    public static function renderInfo(array $setting, string $label): string
    {
        $value = htmlspecialchars((string) ($setting['value'] ?? ''), ENT_QUOTES);

        return self::renderRow($label, '', '
            <div class="adminInfoValue mt-auto text-sm text-brand-1 break-words">' . $value . '</div>
        ');
    }

    public static function renderCta(string $label, string $btnId = '', ?array $config = null): string
    {
        $languageService = LanguageService::getInstance();

        $labels = '';
        if ($config !== null) {
            $labels = '
                <span class="hidden success"><i class="' . $config['icons']['admin_save_success'] . '"></i> ' . $languageService->translate('success') . '</span>
                <span class="hidden error"><i class="' . $config['icons']['admin_save_error'] . '"></i> ' . $languageService->translate('saveerror') . '</span>
            ';
        }

        return '
            <button type="button" class="qr-button w-full" id="' . $btnId . '">
                <span class="save">
                    ' . $languageService->translate($label) . '
                </span>
                ' . $labels . '
            </button>
        ';
    }

    public static function renderButton(array $setting, string $label, string $key, ?array $config = null): string
    {
        $btn = self::renderCta($setting['placeholder'], $setting['value'], $config);
        $info = '';
        switch ($key) {
            case 'check_version':
                $languageService = LanguageService::getInstance();
                $currentVersion = ApplicationService::getInstance()->getVersion();
                $info = '
                    <table id="version_text_table" class="mb-2">
                        <tr>
                            <td><span id="current_version_text">' . $languageService->translate('current_version') . '</span></td>
                            <td><span id="current_version">' . $currentVersion . '</span></td>
                        </tr>
                        <tr>
                            <td><span id="available_version_text"></span></td>
                            <td><span id="available_version"></span></td>
                        </tr>
                    </table>
                ';
                break;
            default:
                break;
        }

        return self::renderRow($label, '', $info . '
            <div class="w-full flex flex-col">
                ' . $btn . '
            </div>
        ', '', $setting['value']);
    }

    public static function renderCheckbox(array $setting, string $label): string
    {
        $id = self::createId($label);
        $languageService = LanguageService::getInstance();
        $init = $setting['value'];
        $note = $setting['note'] ?? '';

        $attributes = self::buildAttributes($setting);

        return self::renderRow($label, $id, '
            <label class="adminCheckbox mt-auto">
                <input type="hidden" name="' . $setting['name'] . '" value="false" />
                <input id="' . $id . '" class="sr-only" type="checkbox" ' . ($setting['value'] == 'true' ? ' checked="checked"' : '') . ' name="' . $setting['name'] . '" value="true" ' . $attributes . ' />
                <div class="adminSwitch"></div>
                <span class="font-medium">
                    <label class="adminCheckbox-true ' . ($init == 'true' ? '' : 'hidden') . '">' . $languageService->translate('adminpanel_toggletextON') . '</label>
                    <label class="adminCheckbox-false ' . ($init != 'true' ? '' : 'hidden') . '">' . $languageService->translate('adminpanel_toggletextOFF') . '</label>
                </span>
            </label>
        ', htmlspecialchars((string) $note, ENT_QUOTES));
    }

    public static function renderColor(array $setting, string $label): string
    {
        $id = self::createId($label);
        $attributes = self::buildAttributes($setting);

        return self::renderRow($label, $id, '
            <input
                id="' . $id . '"
                class="adminField mt-auto"
                type="color"
                name="' . $setting['name'] . '"
                value="' . $setting['value'] . '"
                placeholder="' . $setting['placeholder'] . '"
				' . $attributes . '
            />
        ');
    }

    public static function renderIcon(array $setting, string $label): string
    {
        $id = self::createId($label);
        return self::renderRow($label, $id, ($setting['value'] !== '' ? '<div class="adminIcon text-center mb-3 p-3 border border-gray-200 rounded-lg"><i class="' . $setting['value'] . '" aria-hidden="true"></i></div>' : '') . '
            <input
                id="' . $id . '"
                class="adminField mt-auto"
                type="' . ($setting['type'] === 'number' ? 'number' : 'text') . '"
                name="' . $setting['name'] . '"
                value="' . $setting['value'] . '"
                placeholder="' . $setting['placeholder'] . '"
            />
        ');
    }

    public static function renderRange(array $setting, string $label): string
    {
        $id = self::createId($label);
        $languageService = LanguageService::getInstance();
        $inputClass = 'adminRangeInput adminRange';
        $attributes = self::buildAttributes($setting);

        return self::renderRow($label, $id, '
            <div class="adminRangeBox">
                <label id="' . $setting['name'] . '-value" for="' . $setting['name'] . '" class="block font-bold">
                    <span class="mr-1">' . $setting['value'] . '</span>
                    ' . ($setting['unit'] == 'empty' ? '' : $languageService->translate($setting['unit'])) . '
                </label>
                <input
                    id="' . $id . '"
                    type="range"
                    name="' . $setting['name'] . '"
                    class="' . $inputClass . '"
                    value="' . $setting['value'] . '"
                    min="' . $setting['range_min'] . '"
                    max="' . $setting['range_max'] . '"
                    step="' . $setting['range_step'] . '"
                    placeholder="' . $setting['placeholder'] . '"
					' . $attributes . '
                />
                <div class="adminRangeBox-ends">
                    <span>' . $setting['range_min'] . '</span>
                    <span class="ml-auto">' . $setting['range_max'] . '</span>
                </div>
            </div>
        ');
    }

    public static function renderSelect(array $setting, string $label): string
    {
        $id = self::createId($label);
        $className = $setting['type'] === 'multi-select' ? 'min-h-11 h-32 resize-y ' : '';
        $className .= 'adminField mt-auto';
        $settingName = $setting['name'] . '' . ($setting['type'] === 'multi-select' ? '[]' : '');
        $options = '';

        $attributes = self::buildAttributes($setting);

        foreach ($setting['options'] as $value => $option) {
            $optionLabel = $option;
            $optionValue = $value;
            if ($option instanceof \BackedEnum) {
                $optionLabel = ($option instanceof LabelInterface) ? $option->label() : $option->name;
                $optionValue = $option;
            }

            $selected = '';
            if ((is_array($setting['value']) && in_array($optionValue, $setting['value'])) || $optionValue === $setting['value']
                || (is_int($optionValue) && is_string($setting['value']) && (string) $optionValue === $setting['value'])) {
                $selected = ' selected="selected"';
            }
            $styles = '';
            if ($settingName === 'text_font_family') {
                $styles = 'style="font-family:' . $optionLabel . '"';
            }
            $options .= '<option ' . $selected . ' value="' . htmlspecialchars((string) ($optionValue instanceof \BackedEnum ? $optionValue->value : $optionValue), ENT_QUOTES) . '"' . $styles . '>' . htmlspecialchars((string) $optionLabel, ENT_QUOTES) . '</option>';
        }

        return self::renderRow($label, $id, '
            <select
                id="' . $id . '"
                class="' . $className . '"
                name="' . $settingName . '"
                ' . ($setting['type'] === 'multi-select' ? ' multiple="multiple"' : '') . '
				        ' . $attributes . '
            >
                ' . $options . '
            </select>
        ');
    }

    public static function renderImageSelect(array $setting, string $label): string
    {
        $id = self::createId($label);
        $languageService = LanguageService::getInstance();
        $images = '';

        $attributes = self::buildAttributes($setting);

        if (isset($setting['paths']) && is_array($setting['paths'])) {
            foreach ($setting['paths'] as $path) {
                $relativeBase = str_replace(PathUtility::getRootPath(), '', $path);

                // Heading for each path in file selector
                $images .= '
                <div class="col-span-3">
                    <h2 class="font-bold">' . $relativeBase . '</h2>
                </div>
            ';
                try {
                    $files = ImageUtility::getImagesFromPath($path, false);
                    if (count($files) === 0) {
                        $images .= '
                        <div class="col-span-3">
                            <p>' . $languageService->translate('error_path_noImages') . '</p>
                        </div>
                    ';
                    }
                    foreach ($files as $file) {
                        $publicPath = PathUtility::getPublicPath($file);
                        // Store project relative path
                        $relativeImagePathToStore = str_replace(PathUtility::getRootPath(), '', $file);
                        $filename                 = basename($file);

                        $images .= '
                        <div class="w-full">
                            <div class="relative h-0 pb-2/3 cursor-pointer hover:shadow-lg" >
                                <img
                                    onclick="adminImageSelect(this, \'' . $setting['name'] . '\');"
                                    data-origin="' . $relativeImagePathToStore . '"
                                    class="w-full h-full left-0 top-0 absolute object-contain"
                                    data-src="' . $publicPath . '"
                                    loading="lazy"
                                    title="' . $publicPath . '"
                                >
                            </div>
                            <div class="w-full text-center text-sm text-gray-700 truncate">
                                ' . $filename . '
                            </div>
                        </div>
                    ';
                    }
                } catch (\Exception $e) {
                    $images .= '
                    <div class="col-span-3">
                        <p>' . $e->getMessage() . '</p>
                    </div>
                ';
                }
            }
        }

        $hiddenPreview = '';
        if (empty($setting['value'])) {
            $hiddenPreview = 'hidden';
        }
        if (str_starts_with($setting['value'], 'http')) {
            $hiddenPreview = 'hidden';
        }

        $selectedImage = $setting['value'];
        $selectedImagePublic = $selectedImage !== '' ? PathUtility::getPublicPath($selectedImage) : '';

        // The list has the name on the left, and the field shows the path.
        $picker = '
            <div class="adminImageSelection group">
                <div class="adminPicker">
                    <div class="adminPicker-preview adminPicker-preview--border hover:shadow-lg ' . $hiddenPreview . '" onclick="openAdminImageSelect(this)">
                        <img class="adminImageSelection-preview object-contain" src="' . $selectedImagePublic . '" loading="lazy">
                    </div>
                    <div class="w-full min-w-0 flex flex-col"' . (self::$isList ? ' hidden' : '') . '>
                        ' . (self::$isList ? '' : self::renderHeadline($label, $id)) . '
                        <div class="adminImageSelection-text text-xs mb-3 -mt-2 break-all">
                            ' . $setting['value'] . '
                        </div>
                    </div>
                </div>
                ' . ($images !== '' ? '<button type="button" class="adminPicker-button qr-button" onclick="openAdminImageSelect(this)">' . $languageService->translate('choose_image') . '</button>' : '') . '
                <div class="hidden group-[&.isOpen]:grid w-full h-full fixed left-0 top-0 z-50 place-items-center">
                    <div class="w-full h-full left-0 top-0 z-10 absolute bg-black/55 cursor-pointer" onclick="closeAdminImageSelect()"></div>
                    <div class="adminChooser">
                        <div class="adminChooser__head">
                            <h2>
                                ' . $languageService->translate('choose_image') . '
                            </h2>
                            <button type="button" class="adminChooser__close fa fa-close" aria-label="' . $languageService->translate('close') . '" onclick="closeAdminImageSelect()"></button>
                        </div>
                        <div class="flex w-full h-full flex-col overflow-y-auto">
                            <div class="grid grid-cols-3 gap-4">
                                ' . $images . '
                            </div>
                        </div>
                    </div>
                </div>
                <input
                    id="' . $id . '"
                    type="input"
                    class="adminField mt-auto"
                    name="' . $setting['name'] . '"
                    value="' . $setting['value'] . '"
					' . $attributes . '
                />
            </div>
        ';

        return self::$isList ? self::renderRow($label, $id, $picker) : $picker;
    }

    public static function renderFontSelect(array $setting, string $label): string
    {
        $id = self::createId($label);
        $languageService = LanguageService::getInstance();
        $fonts = '';

        $attributes = self::buildAttributes($setting);

        if (isset($setting['paths']) && is_array($setting['paths'])) {
            $pathIndex = 0;
            foreach ($setting['paths'] as $path) {
                $relativeBase = str_replace(PathUtility::getRootPath(), '', $path);

                $fonts .= '
                <div class="col-span-3">
                    <h2 class="font-bold">' . $relativeBase . '</h2>
                </div>
            ';
                $fontClassName = 'font-' . $pathIndex;
                try {
                    $files = FontUtility::getFontsFromPath($path, false);
                    if (count($files) === 0) {
                        $fonts .= '
                        <div class="col-span-3">
                            <p>' . $languageService->translate('error_path_noFonts') . '</p>
                        </div>
                    ';
                    }
                    $fontIndex = 0;
                    foreach ($files as $name => $fontPath) {
                        $fontClassName .= '-' . $fontIndex;
                        // Public URL for preview image
                        $publicPath = PathUtility::getPublicPath($fontPath);
                        // Project-relative path (no installation root, no leading slash) to be stored in config
                        $origin = str_replace(PathUtility::getRootPath(), '', $fontPath);
                        $origin = ltrim($origin, '/');
                        $imageAttributes = [
                            'onClick' => 'adminFontSelect(this, "' . $setting['name'] . '", "' . $fontClassName . '");',
                            'data-origin' => $origin,
                            'title' => $name,
                            'class' => 'w-full h-full left-0 top-0 absolute object-contain cursor-pointer hover:shadow-lg',
                        ];
                        $fonts .= '<style>.' . $fontClassName . ' {font-family:"' . $name . '"}</style>';
                        $fonts           .= '<div class="w-full relative h-0 pb-2/3">' . FontUtility::getFontPreviewImage(fontPath: $publicPath, attributes: $imageAttributes) . '</div>';
                        $fontIndex++;
                    }
                } catch (\Exception $e) {
                    $fonts .= '
                    <div class="col-span-3">
                        <p>' . $e->getMessage() . '</p>
                    </div>
                ';
                }
                $pathIndex++;
            }
        }

        $selectedFont = $setting['value'];

        // The list has the name on the left, and the field shows the path.
        $picker = '
            <div class="adminFontSelection group">
                <div class="adminPicker">
                    <div class="adminPicker-preview adminPicker-preview--border hover:shadow-lg" onclick="openAdminFontSelect(this)">
                        ' . FontUtility::getFontPreviewImage(fontPath: $selectedFont, attributes: ['class' => 'adminFontSelection-preview object-contain']) . '
                    </div>
                    <div class="w-full min-w-0 flex flex-col"' . (self::$isList ? ' hidden' : '') . '>
                        ' . (self::$isList ? '' : self::renderHeadline($label, $id)) . '
                        <div class="adminFontSelection-text text-xs mb-3 -mt-2 break-all">
                            ' . $setting['value'] . '
                        </div>
                    </div>
                </div>
                ' . ($fonts !== '' ? '<button type="button" class="adminPicker-button qr-button" onclick="openAdminFontSelect(this)">' . $languageService->translate('choose_font') . '</button>' : '') . '
                <div class="hidden group-[&.isOpen]:grid w-full h-full fixed left-0 top-0 z-50 place-items-center">
                    <div class="w-full h-full left-0 top-0 z-10 absolute bg-black/55 cursor-pointer" onclick="closeAdminFontSelect()"></div>
                    <div class="adminChooser">
                        <div class="adminChooser__head">
                            <h2>
                                ' . $languageService->translate('choose_font') . '
                            </h2>
                            <button type="button" class="adminChooser__close fa fa-close" aria-label="' . $languageService->translate('close') . '" onclick="closeAdminFontSelect()"></button>
                        </div>
                        <div class="flex w-full h-full flex-col overflow-y-auto">
                            <div class="grid grid-cols-3 gap-4">
                                ' . $fonts . '
                            </div>
                        </div>
                    </div>
                </div>
                <input
                    id="' . $id . '"
                    type="input"
                    class="adminField mt-auto"
                    name="' . $setting['name'] . '"
                    value="' . $setting['value'] . '"
					' . $attributes . '
                />
            </div>
        ';

        return self::$isList ? self::renderRow($label, $id, $picker) : $picker;
    }

    public static function renderTheme(array $setting, string $label): string
    {
        $languageService = LanguageService::getInstance();
        $currentTheme = $setting['current'] ?? '';

        $themes = ThemeService::getInstance()->getAll();
        $themeNames = array_keys($themes);
        sort($themeNames);

        $options = '
            <option value="">
                ' . $languageService->translate('theme_choose') . '
            </option>
        ';
        foreach ($themeNames as $name) {
            $options .= '<option value="' . htmlspecialchars($name, ENT_QUOTES) . '">' . htmlspecialchars($name, ENT_QUOTES) . '</option>';
        }

        return self::renderRow($label, '', '
            <div class="adminTheme flex flex-col gap-2">
                <div class="grid gap-2 lg:grid-cols-2">
                    <input
                        type="hidden"
                        name="theme[current]"
                        value="' . htmlspecialchars($currentTheme, ENT_QUOTES) . '"
                    />
                    <input
                        id="theme-name"
                        aria-label="' . $languageService->translate('theme_name_placeholder') . '"
                        type="text"
                        value="' . htmlspecialchars($currentTheme, ENT_QUOTES) . '"
                        autocomplete="off"
                        class="adminField"
                        placeholder="' . $languageService->translate('theme_name_placeholder') . '"
                    />
                    <select
                        id="theme-select"
                        aria-label="' . $languageService->translate('theme_choose') . '"
                        class="adminField"
                    >
                        ' . $options . '
                    </select>
                </div>
                <div class="flex flex-row gap-2 items-center justify-between">
                    <div class="flex flex-row gap-2">
                        <button
                            id="theme-save-btn"
                            type="button"
                            class="qr-button qr-button--round"
                            title="' . $languageService->translate('theme_save') . '"
                            aria-label="' . $languageService->translate('theme_save') . '"
                        >
                            <i class="fa fa-save"></i>
                        </button>
                    </div>
                    <div class="flex flex-row gap-2">
                        <button
                            id="theme-export-btn"
                            type="button"
                            class="qr-button qr-button--plain qr-button--round"
                            title="' . $languageService->translate('theme_export') . '"
                            aria-label="' . $languageService->translate('theme_export') . '"
                        >
                            <i class="fa fa-download"></i>
                        </button>
                        <button
                            id="theme-import-btn"
                            type="button"
                            class="qr-button qr-button--plain qr-button--round"
                            title="' . $languageService->translate('theme_import') . '"
                            aria-label="' . $languageService->translate('theme_import') . '"
                        >
                            <i class="fa fa-upload"></i>
                        </button>
                        <input id="theme-import-input" type="file" class="hidden" accept=".zip" />
                        <button
                            id="theme-load-btn"
                            type="button"
                            class="qr-button qr-button--plain qr-button--round"
                            title="' . $languageService->translate('theme_load') . '"
                            aria-label="' . $languageService->translate('theme_load') . '"
                        >
                            <i class="fa fa-refresh"></i>
                        </button>
                        <button
                            id="theme-delete-btn"
                            type="button"
                            class="qr-button qr-button--danger qr-button--round"
                            title="' . $languageService->translate('theme_delete') . '"
                            aria-label="' . $languageService->translate('theme_delete') . '"
                        >
                            <i class="fa fa-trash"></i>
                        </button>
                    </div>
                </div>
            </div>
        ');
    }

    public static function renderVideoSelect(array $setting, string $label): string
    {
        $id = self::createId($label);
        $languageService = LanguageService::getInstance();
        $videos = '';
        $attributes = self::buildAttributes($setting);

        if (isset($setting['paths']) && is_array($setting['paths'])) {
            foreach ($setting['paths'] as $path) {
                $relativeBase = str_replace(PathUtility::getRootPath(), '', $path);

                $videos .= '
                <div class="col-span-3">
                    <h2 class="font-bold">' . $relativeBase . '</h2>
                </div>
            ';
                try {
                    $files = VideoUtility::getVideosFromPath($path, false);
                    if (count($files) === 0) {
                        $videos .= '
                        <div class="col-span-3">
                            <p>' . $languageService->translate('error_path_noVideos') . '</p>
                        </div>
                    ';
                    }
                    foreach ($files as $file) {
                        // Store project relative path
                        $relativeVideoPath = str_replace(PathUtility::getRootPath(), '', $file);
                        $filename          = basename($file);
                        $videoAttributes = [
                            'onClick' => 'adminVideoSelect(this, "' . $setting['name'] . '");',
                            'data-origin' => $relativeVideoPath,
                            'title' => $file,
                            'class'       => 'w-full h-full left-0 top-0 absolute object-contain cursor-pointer hover:shadow-lg',
                        ];
                        $videos            .= '
                            <div class="w-full">
                                <div class="relative h-0 pb-2/3 cursor-pointer hover:shadow-lg">' .
                                              VideoUtility::getVideoPreview($relativeVideoPath, $videoAttributes, defer: true) . '
                                </div>
                                <div class="w-full text-center text-sm text-gray-700 truncate">
                                    ' . $filename . '
                                </div>
                            </div>
                        ';
                    }
                } catch (\Exception $e) {
                    $videos .= '
                    <div class="col-span-3">
                        <p>' . $e->getMessage() . '</p>
                    </div>
                ';
                }
            }
        }

        $selectedVideo = $setting['value'];

        // The list has the name on the left, and the field shows the path.
        $picker = '
            <div class="adminVideoSelection group">
                <div class="adminPicker">
                    <div class="adminPicker-preview adminPicker-preview--border hover:shadow-lg" onclick="openAdminVideoSelect(this)">
                        ' . VideoUtility::getVideoPreview($selectedVideo, ['class' => 'adminVideoSelection-preview object-contain'], defer: true) . '
                    </div>
                    <div class="w-full min-w-0 flex flex-col"' . (self::$isList ? ' hidden' : '') . '>
                        ' . (self::$isList ? '' : self::renderHeadline($label, $id)) . '
                        <div class="adminVideoSelection-text text-xs mb-3 -mt-2 break-all">
                            ' . $setting['value'] . '
                        </div>
                    </div>
                </div>
                ' . ($videos !== '' ? '<button type="button" class="adminPicker-button qr-button" onclick="openAdminVideoSelect(this)">' . $languageService->translate('choose_video') . '</button>' : '') . '
                <div class="hidden group-[&.isOpen]:grid w-full h-full fixed left-0 top-0 z-50 place-items-center">
                    <div class="w-full h-full left-0 top-0 z-10 absolute bg-black/55 cursor-pointer" onclick="closeAdminVideoSelect()"></div>
                    <div class="adminChooser">
                        <div class="adminChooser__head">
                            <h2>
                                ' . $languageService->translate('choose_video') . '
                            </h2>
                            <button type="button" class="adminChooser__close fa fa-close" aria-label="' . $languageService->translate('close') . '" onclick="closeAdminVideoSelect()"></button>
                        </div>
                        <div class="flex w-full h-full flex-col overflow-y-auto">
                            <div class="grid grid-cols-3 gap-4">
                                ' . $videos . '
                            </div>
                        </div>
                    </div>
                </div>
                <input
                    id="' . $id . '"
                    type="input"
                    class="adminField mt-auto"
                    name="' . $setting['name'] . '"
                    value="' . $setting['value'] . '"
                    ' . $attributes . '
                />
            </div>
        ';

        return self::$isList ? self::renderRow($label, $id, $picker) : $picker;
    }

    /**
     * Name, help text, and control of one setting.
     *
     * @param string $inputId   Field that belongs to the name. Empty for a button or several fields.
     * @param string $note      A text as HTML that always stays in sight
     * @param string $controlId Element that gets the help text for screen readers, if it is not the field
     */
    private static function renderRow(string $label, string $inputId, string $control, string $note = '', string $controlId = ''): string
    {
        if (!self::$isList) {
            return self::renderHeadline($label, $inputId) . ($note === '' ? '' : '<div class="mb-2 text-sm text-gray-600">' . $note . '</div>') . $control;
        }

        $id = $inputId === '' ? self::createId($label) : $inputId;
        $title = LanguageService::getInstance()->translate($label);
        [$short, $rest] = self::getHelp($label);
        $texts = array_filter([
            $note === '' ? '' : $id . '-note',
            $short === '' ? '' : $id . '-help',
            $rest === '' ? '' : $id . '-rest',
        ]);
        $described = $texts === [] ? '' : ' aria-describedby="' . implode(' ', $texts) . '"';

        $target = $inputId === '' ? $controlId : $inputId;
        $group = '';
        if ($target === '') {
            $group = ' role="group" aria-labelledby="' . $id . '-name"' . $described;
        } else {
            // The value of the attribute "aria-controls" is the same, so the space is needed.
            $control = (string) preg_replace('/(\sid="' . preg_quote($target, '/') . '")/', '$1' . $described, $control, 1);
        }

        $help = '';
        if ($short !== '') {
            $languageService = LanguageService::getInstance();
            $help = '<div class="adminSettingCard-help"><span id="' . $id . '-help">' . $short . '</span>'
                . ($rest === '' ? '' : ' <span id="' . $id . '-rest" hidden>' . $rest . '</span> <button type="button" class="adminSettingCard-more" id="' . $id . '-more" aria-expanded="false" aria-controls="' . $id . '-rest" aria-labelledby="' . $id . '-more ' . $id . '-name" data-other="' . htmlspecialchars($languageService->translate('admin_help_less'), ENT_QUOTES) . '">' . $languageService->translate('admin_help_more') . '</button>')
                . '</div>';
        }

        return '
            <div class="adminSettingCard-text">
                <div class="adminSettingCard-header">
                    <label id="' . $id . '-name"' . ($inputId === '' ? '' : ' for="' . $inputId . '"') . '>' . $title . '</label>
                    ' . (self::$themeField ? '<span class="adminSettingCard-theme">Theme</span>' : '') . '
                </div>
                ' . ($note === '' ? '' : '<div class="adminSettingCard-note" id="' . $id . '-note">' . $note . '</div>') . $help . '
            </div>
            <div class="adminSettingCard-control"' . $group . '>' . $control . '</div>
        ';
    }

    /**
     * The help text of a setting: a short text, and the rest of it for "More".
     *
     * @return array{string, string}
     */
    private static function getHelp(string $label): array
    {
        $key = 'manual:' . $label;
        $text = LanguageService::getInstance()->translate($key);

        return $text === $key ? ['', ''] : self::splitHelp($text);
    }

    /**
     * Cut a long text after its first sentence, but never inside of an element.
     *
     * @return array{string, string}
     */
    public static function splitHelp(string $text): array
    {
        $text = trim($text);
        if (mb_strlen(strip_tags($text)) <= 130) {
            return [$text, ''];
        }

        // A point after a short form such as "e.g." is no end, and a sentence starts with a capital letter.
        $end = '/(?<![\s.(]\p{L})(?<!etc|usw|bzw|ggf|inkl|min|max|vgl)[.!?]["”)]*(?=\s+["“„(]?[\p{Lu}\p{Lo}]|\s*$)|[。！？]/u';
        $depth = 0;
        preg_match_all('/<[^>]*>|[^<]+/', $text, $parts, PREG_OFFSET_CAPTURE);
        foreach ($parts[0] as [$part, $start]) {
            $cut = 0;
            if (preg_match('/^<(?:\/?br\b|p\b)/i', $part) === 1) {
                $cut = $depth === 0 ? $start : 0;
                $depth += strncasecmp($part, '<p', 2) === 0 ? 1 : 0;
            } elseif ($part[0] === '<') {
                $depth += $part[1] === '/' ? -1 : 1;
            } elseif ($depth === 0 && preg_match($end, $part, $found, PREG_OFFSET_CAPTURE) === 1) {
                $cut = $start + $found[0][1] + strlen($found[0][0]);
            }
            if ($cut > 0) {
                $rest = trim((string) preg_replace('/^(?:\s|<\/?br\s*\/?>)+/i', '', substr($text, $cut)));

                return [trim(substr($text, 0, $cut)), $rest];
            }
        }

        return [$text, ''];
    }

    /**
     * Title of a card. With an input ID it is the label of that field.
     * A text "manual:<label>" adds a button that explains the setting.
     */
    protected static function renderHeadline(string $label, string $inputId = ''): string
    {
        $languageService = LanguageService::getInstance();

        $title = $languageService->translate($label);
        $manualKey = 'manual:' . $label;
        $manual = $languageService->translate($manualKey);
        $hasHelp = $manual !== '' && $manual !== $manualKey;

        return '
            <div class="adminSettingCard-header mb-3 relative flex items-center flex-wrap justify-between gap-x-2 min-h-[32px]' . ($hasHelp ? ' pr-9' : '') . '">
                <label class="min-w-0 text-md font-bold break-words"' . ($inputId === '' ? '' : ' for="' . $inputId . '"') . '>' . $title . '</label>
                ' . (self::$themeField ? '<span class="text-xs font-semibold uppercase tracking-wide text-brand-1">Theme</span>' : '') . '
                ' . ($hasHelp ? self::renderHelp($title, $manual) : '') . '
            </div>
        ';
    }

    /**
     * The browser opens and closes the text. assets/js/admin/index.js places it.
     */
    private static function renderHelp(string $title, string $text): string
    {
        $id = self::createId('admin-help');
        $name = htmlspecialchars(LanguageService::getInstance()->translate('admin_help') . ': ' . strip_tags($title), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);

        return '<button type="button" class="adminHelp-button" popovertarget="' . $id . '" aria-label="' . $name . '" aria-expanded="false" aria-controls="' . $id . '"><span aria-hidden="true">?</span></button>
                <div id="' . $id . '" class="adminHelp-text" popover="auto" role="note"><strong>' . $title . '</strong><div>' . $text . '</div></div>';
    }

    public static function renderList(array $setting, string $label): string
    {
        $languageService = LanguageService::getInstance();
        $items = is_array($setting['value']) ? $setting['value'] : [];
        $name = $setting['name'] . '[]';
        $placeholder = $setting['placeholder'] ?? '';

        $html = '
        <div class="adminList" data-name="' . $setting['name'] . '">
            <div class="adminList-items flex flex-col gap-2">';

        foreach ($items as $value) {
            $value = htmlspecialchars($value, ENT_QUOTES);
            $html .= '
            <div class="adminList-item flex gap-2">
                <input type="text"
                       name="' . $name . '"
                       value="' . $value . '"
                       class="adminField"/>
                <button type="button"
                        class="adminList-remove qr-button qr-button--danger qr-button--round" aria-label="' . $languageService->translate('delete') . '"
                        onclick="this.parentElement.remove()">
                    ×
                </button>
            </div>';
        }

        $html .= '
            </div>

            <button type="button"
                    class="adminList-add qr-button qr-button--plain mt-3"
                    onclick="adminListAdd(this)">
                + ' . $languageService->translate('add_entry') . '
            </button>
        </div>

        <script>
        function adminListAdd(button) {
            const container = button.parentElement.querySelector(".adminList-items");
            const name = button.parentElement.dataset.name + "[]";
            const item = document.createElement("div");
            item.className = "adminList-item flex gap-2";
            item.innerHTML = `
                <input type="text"
                       name="` + name + `"
                       value=""
                       class="adminField"/>
                <button type="button"
                        class="adminList-remove qr-button qr-button--danger qr-button--round" aria-label="' . $languageService->translate('delete') . '"
                        onclick="this.parentElement.remove()">
                    ×
                </button>
            `;
            container.appendChild(item);
        }
        </script>
    ';

        return self::renderRow($label, '', $html);
    }

    public static function renderToggleButtonGroupModal(array $setting, string $label): string
    {
        $languageService = LanguageService::getInstance();

        $settingName = $setting['name'];
        $options = $setting['options'];

        $selectedValues = is_array($setting['value']) ? $setting['value'] : [];
        $selectedStringValues = array_map(
            static fn ($v): string => $v instanceof \BackedEnum ? (string) $v->value : (string) $v,
            $selectedValues
        );

        $previewOrientation = (string) ($setting['preview_orientation'] ?? 'landscape');
        $buttonLabel = (string) ($setting['button_label'] ?? 'Auswählen');

        $uniqueId = 'toggle-modal-' . md5($settingName . microtime());
        $gridId = $uniqueId . '-grid';
        $attributes = self::buildAttributes($setting);

        $buttons = '';
        foreach ($options as $value => $option) {
            $optionLabel = $option;
            $optionValue = $value;

            if ($option instanceof \BackedEnum) {
                $optionLabel = ($option instanceof LabelInterface) ? $option->label() : $option->name;
                $optionValue = $option;
            }

            $actualValue = $optionValue instanceof \BackedEnum ? (string) $optionValue->value : (string) $optionValue;
            $isSelected = in_array($actualValue, $selectedStringValues, true);
            $activeClass = $isSelected
                ? 'bg-brand-1 text-white border-brand-1'
                : 'bg-white text-gray-700 border-gray-300 hover:border-brand-1';

            $previewSvg = '';
            if ($optionValue instanceof CollageLayoutEnum) {
                $previewSvg = self::renderCollageLayoutPreviewSvg($optionValue, $previewOrientation);
            }

            $buttonBaseClasses = 'toggle-button px-3 py-1.5 border text-sm rounded-md text-center transition-all ' . $activeClass;
            $buttonInnerHtml = htmlspecialchars((string) $optionLabel, ENT_QUOTES);

            if ($previewSvg !== '') {
                $buttonBaseClasses = 'toggle-button p-1 border rounded-md transition-all flex flex-col ' . $activeClass;
                $buttonInnerHtml =
                    '<div class="mb-1 rounded bg-white p-1">' . $previewSvg . '</div>' .
                    '<div class="text-sm leading-tight font-semibold text-center">' . htmlspecialchars((string) $optionLabel, ENT_QUOTES) . '</div>';
            }

            $buttons .= '
                <label class="relative cursor-pointer">
                    <input
                        type="checkbox"
                        name="' . $settingName . '[]"
                        value="' . htmlspecialchars($actualValue, ENT_QUOTES) . '"
                        class="hidden toggle-checkbox"
                        ' . ($isSelected ? 'checked' : '') . '
                        ' . $attributes . '
                    />
                    <div class="' . $buttonBaseClasses . '">
                        ' . $buttonInnerHtml . '
                    </div>
                </label>
            ';
        }

        $gridClass = 'grid gap-2 mt-2';

        return self::renderRow($label, '', '
            <div id="' . $uniqueId . '" class="group">
                <button type="button"
                    class="qr-button w-full"
                    onclick="document.getElementById(\'' . $uniqueId . '\').classList.add(\'isOpen\')">
                    ' . htmlspecialchars($languageService->translate($buttonLabel), ENT_QUOTES) . '
                </button>

                <div class="hidden group-[&.isOpen]:grid w-full h-full fixed left-0 top-0 z-50 place-items-center">
                    <div class="w-full h-full left-0 top-0 z-10 absolute bg-black/55 cursor-pointer"
                        onclick="document.getElementById(\'' . $uniqueId . '\').classList.remove(\'isOpen\')"></div>

                    <div class="adminChooser max-w-[1400px]">
                        <div class="adminChooser__head">
                            <h2>' . htmlspecialchars($languageService->translate($label), ENT_QUOTES) . '</h2>
                            <button type="button" class="adminChooser__close fa fa-close" aria-label="' . $languageService->translate('close') . '" onclick="document.getElementById(\'' . $uniqueId . '\').classList.remove(\'isOpen\')"></button>
                        </div>

                        <div class="flex w-full h-full flex-col overflow-y-auto">
                            <div id="' . $gridId . '" class="' . $gridClass . '" data-setting-name="' . htmlspecialchars($settingName, ENT_QUOTES) . '" style="grid-template-columns:repeat(auto-fill,minmax(192px,1fr));">
                                ' . $buttons . '
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <script>
            (function() {
                const container = document.getElementById("' . $gridId . '");
                container.querySelectorAll(".toggle-checkbox").forEach(checkbox => {
                    checkbox.addEventListener("change", function() {
                        const button = this.nextElementSibling;
                        if (this.checked) {
                            button.classList.remove("bg-white", "text-gray-700", "border-gray-300", "hover:border-brand-1");
                            button.classList.add("bg-brand-1", "text-white", "border-brand-1");
                        } else {
                            button.classList.remove("bg-brand-1", "text-white", "border-brand-1");
                            button.classList.add("bg-white", "text-gray-700", "border-gray-300", "hover:border-brand-1");
                        }
                    });

                    const button = checkbox.nextElementSibling;
                    button.addEventListener("click", function(e) {
                        e.preventDefault();
                        checkbox.click();
                    });
                });

                const allowSelection = document.querySelector(`input[type="checkbox"][name="collage[allow_selection]"]`);
                if (allowSelection) {
                    const allowWrapper = allowSelection.closest(".adminCheckbox");
                    const warningId = "collage-allow-selection-warning";
                    let warning = document.getElementById(warningId);

                    if (!warning && allowWrapper) {
                        warning = document.createElement("div");
                        warning.id = warningId;
                        warning.className = "text-sm text-(--bad)";
                        warning.style.display = "none";                        warning.textContent = ' . json_encode($languageService->translate('collage_select_min_two_layouts'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';
                        allowWrapper.insertAdjacentElement("afterend", warning);
                    }

                    const syncAllowToggleText = function(isChecked) {
                        if (!allowWrapper) return;
                        const onLabel = allowWrapper.querySelector(".adminCheckbox-true");
                        const offLabel = allowWrapper.querySelector(".adminCheckbox-false");
                        if (onLabel && offLabel) {
                            if (isChecked) {
                                onLabel.classList.remove("hidden");
                                offLabel.classList.add("hidden");
                            } else {
                                onLabel.classList.add("hidden");
                                offLabel.classList.remove("hidden");
                            }
                        }
                    };

                    const getUniqueSelectedLayoutCount = function() {
                        const checked = document.querySelectorAll(`input[type="checkbox"][name="collage[layouts_enabled][]"]:checked`);
                        const values = new Set();
                        checked.forEach(cb => values.add(cb.value));
                        return values.size;
                    };

                    const guardAllowSelection = function() {
                        const count = getUniqueSelectedLayoutCount();
                        if (warning) {
                            warning.style.display = count < 2 ? "block" : "none";
                        }

                        if (allowSelection.checked && count < 2) {
                            allowSelection.checked = false;
                            syncAllowToggleText(false);
                        }
                    };

                    allowSelection.addEventListener("change", guardAllowSelection);
                    container.querySelectorAll(".toggle-checkbox").forEach(cb => cb.addEventListener("change", guardAllowSelection));
                    guardAllowSelection();
                }
            })();
            </script>
        ');
    }
    public static function renderToggleButtonGroup(array $setting, string $label): string
    {
        $settingName = $setting['name'];
        $options = $setting['options'];

        $selectedValues = is_array($setting['value']) ? $setting['value'] : [];
        $selectedStringValues = array_map(
            static fn ($v): string => $v instanceof \BackedEnum ? (string) $v->value : (string) $v,
            $selectedValues
        );

        $previewOrientation = (string) ($setting['preview_orientation'] ?? 'landscape');

        $uniqueId = 'toggle-group-' . md5($settingName . microtime());
        $attributes = self::buildAttributes($setting);

        $hasPreviews = false;
        foreach ($options as $option) {
            if ($option instanceof CollageLayoutEnum) {
                $hasPreviews = true;
                break;
            }
        }

        $buttons = '';
        foreach ($options as $value => $option) {
            $optionLabel = $option;
            $optionValue = $value;

            if ($option instanceof \BackedEnum) {
                $optionLabel = ($option instanceof LabelInterface) ? $option->label() : $option->name;
                $optionValue = $option;
            }

            $actualValue = $optionValue instanceof \BackedEnum ? (string) $optionValue->value : (string) $optionValue;
            $isSelected = in_array($actualValue, $selectedStringValues, true);
            $activeClass = $isSelected
                ? 'bg-brand-1 text-white border-brand-1'
                : 'bg-white text-gray-700 border-gray-300 hover:border-brand-1';

            $previewSvg = '';
            if ($optionValue instanceof CollageLayoutEnum) {
                $previewSvg = self::renderCollageLayoutPreviewSvg($optionValue, $previewOrientation);
            }

            $buttonBaseClasses = 'toggle-button px-3 py-1.5 border text-sm rounded-md text-center transition-all ' . $activeClass;
            $buttonInnerHtml = htmlspecialchars((string) $optionLabel, ENT_QUOTES);

            if ($previewSvg !== '') {
                $buttonBaseClasses = 'toggle-button p-1 border rounded-md transition-all flex flex-col ' . $activeClass;
                $buttonInnerHtml =
                    '<div class="mb-1 rounded bg-white p-1">' . $previewSvg . '</div>' .
                    '<div class="text-sm font-semibold text-center">' . htmlspecialchars((string) $optionLabel, ENT_QUOTES) . '</div>';
            }

            $buttons .= '
                <label class="relative cursor-pointer">
                    <input
                        type="checkbox"
                        name="' . $settingName . '[]"
                        value="' . htmlspecialchars($actualValue, ENT_QUOTES) . '"
                        class="hidden toggle-checkbox"
                        ' . ($isSelected ? 'checked' : '') . '
                        ' . $attributes . '
                    />
                    <div class="' . $buttonBaseClasses . '">
                        ' . $buttonInnerHtml . '
                    </div>
                </label>
            ';
        }

        $gridClass = $hasPreviews
            ? 'grid grid-cols-3 md:grid-cols-4 lg:grid-cols-6 gap-2 mt-2 grid-flow-dense'
            : 'grid grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-2 mt-2';

        return self::renderRow($label, '', '
            <div id="' . $uniqueId . '" class="' . $gridClass . '" data-setting-name="' . htmlspecialchars($settingName, ENT_QUOTES) . '">
                ' . $buttons . '
            </div>
            <script>
            (function() {
                const container = document.getElementById("' . $uniqueId . '");
                container.querySelectorAll(".toggle-checkbox").forEach(checkbox => {
                    checkbox.addEventListener("change", function() {
                        const button = this.nextElementSibling;
                        if (this.checked) {
                            button.classList.remove("bg-white", "text-gray-700", "border-gray-300", "hover:border-brand-1");
                            button.classList.add("bg-brand-1", "text-white", "border-brand-1");
                        } else {
                            button.classList.remove("bg-brand-1", "text-white", "border-brand-1");
                            button.classList.add("bg-white", "text-gray-700", "border-gray-300", "hover:border-brand-1");
                        }
                    });

                    const button = checkbox.nextElementSibling;
                    button.addEventListener("click", function(e) {
                        e.preventDefault();
                        checkbox.click();
                    });
                });
            })();
            </script>
        ');
    }

    private static function evaluateLayoutExpression(mixed $expr, float $x, float $y): float
    {
        if (is_int($expr) || is_float($expr)) {
            return (float) $expr;
        }

        $exprString = str_replace(['x', 'y'], [(string) $x, (string) $y], (string) $expr);

        try {
            if (preg_match('/^[\d\.\+\-\*\/\(\)\s]+$/', $exprString)) {
                return (float) eval("return $exprString;");
            }
        } catch (\Throwable $e) {
            return 0.0;
        }

        return (float) $exprString;
    }

    private static function renderCollageLayoutPreviewSvg(CollageLayoutEnum $layout, string $orientation = 'landscape', ?float &$aspectRatio = null): string
    {
        $width = 1800.0;
        $height = 1200.0;
        $scale = 0.1;
        $layoutArray = null;

        $jsonPath = Collage::getCollageConfigPath($layout->value, $orientation);
        if ($jsonPath !== null && is_file($jsonPath)) {
            $decoded = json_decode((string) file_get_contents($jsonPath), true);
            if (is_array($decoded)) {
                if (isset($decoded['width']) && isset($decoded['height'])) {
                    $width = (float) $decoded['width'];
                    $height = (float) $decoded['height'];
                }
                $layoutArray = !empty($decoded['layout']) ? $decoded['layout'] : $decoded;
            }
        }

        if ($height > 0) {
            $aspectRatio = $width / $height;
        }

        if (!is_array($layoutArray) || $layoutArray === []) {
            $positions = [
                ['x' => 0, 'y' => 0, 'w' => 90, 'h' => 60, 'num' => 1],
                ['x' => 90, 'y' => 0, 'w' => 90, 'h' => 60, 'num' => 2],
                ['x' => 0, 'y' => 60, 'w' => 90, 'h' => 60, 'num' => 3],
                ['x' => 90, 'y' => 60, 'w' => 90, 'h' => 60, 'num' => 4],
            ];
        } else {
            $isPhotostrip = in_array($layout, [
                CollageLayoutEnum::TWO_X_FOUR_1,
                CollageLayoutEnum::TWO_X_FOUR_2,
                CollageLayoutEnum::TWO_X_FOUR_3,
                CollageLayoutEnum::TWO_X_FOUR_4,
                CollageLayoutEnum::TWO_X_THREE_1,
                CollageLayoutEnum::TWO_X_THREE_2,
            ], true);

            $layoutCount = count($layoutArray);
            $uniquePhotoCount = $isPhotostrip ? (int) ($layoutCount / 2) : $layoutCount;

            $positions = [];
            $photoNum = 1;
            foreach ($layoutArray as $index => $photoLayout) {
                if (!is_array($photoLayout) || count($photoLayout) < 4) {
                    continue;
                }

                $x = self::evaluateLayoutExpression($photoLayout[0], $width, $height);
                $y = self::evaluateLayoutExpression($photoLayout[1], $width, $height);
                $w = self::evaluateLayoutExpression($photoLayout[2], $width, $height);
                $h = self::evaluateLayoutExpression($photoLayout[3], $width, $height);

                $displayNum = $isPhotostrip && $index >= $uniquePhotoCount
                    ? ((int) $index - $uniquePhotoCount + 1)
                    : $photoNum;

                $positions[] = [
                    'x' => $x * $scale,
                    'y' => $y * $scale,
                    'w' => $w * $scale,
                    'h' => $h * $scale,
                    'num' => $displayNum,
                ];

                if (!$isPhotostrip || $index < $uniquePhotoCount - 1) {
                    $photoNum++;
                } elseif ($index === $uniquePhotoCount - 1) {
                    $photoNum = 1;
                }
            }
        }

        $viewBoxWidth = (int) round($width * $scale);
        $viewBoxHeight = (int) round($height * $scale);

        $svg = sprintf(
            '<svg class="w-full h-auto block" style="max-height:112px" viewBox="0 0 %d %d" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">',
            $viewBoxWidth,
            $viewBoxHeight
        );

        foreach ($positions as $pos) {
            $svg .= sprintf(
                '<rect x="%s" y="%s" width="%s" height="%s" fill="#3c4c03" stroke="#FFFFFF" stroke-width="2" rx="2"/>',
                number_format($pos['x'] + 2, 1, '.', ''),
                number_format($pos['y'] + 2, 1, '.', ''),
                number_format($pos['w'] - 4, 1, '.', ''),
                number_format($pos['h'] - 4, 1, '.', '')
            );

            $centerX = $pos['x'] + $pos['w'] / 2;
            $centerY = $pos['y'] + $pos['h'] / 2;
            $svg .= sprintf(
                '<text x="%s" y="%s" text-anchor="middle" dominant-baseline="middle" fill="#FFFFFF" font-size="28" font-weight="bold" font-family="Arial, sans-serif">%d</text>',
                number_format($centerX, 1, '.', ''),
                number_format($centerY + 2, 1, '.', ''),
                (int) $pos['num']
            );
        }

        $drawDashedLine = in_array($layout->value, ['2x4-2', '2x4-3', '2x3-1'], true);
        if ($drawDashedLine) {
            if ($orientation === 'portrait') {
                $x1 = $viewBoxWidth * 0.03;
                $x2 = $viewBoxWidth * 0.97;
                $y1 = $viewBoxHeight / 2;
                $y2 = $viewBoxHeight / 2;
            } else {
                $x1 = $viewBoxWidth / 2;
                $x2 = $viewBoxWidth / 2;
                $y1 = 0;
                $y2 = $viewBoxHeight;
            }

            $svg .= sprintf(
                '<line x1="%s" y1="%s" x2="%s" y2="%s" stroke="#000000" stroke-width="2" stroke-dasharray="10 10" opacity="0.6" />',
                number_format($x1, 1, '.', ''),
                number_format($y1, 1, '.', ''),
                number_format($x2, 1, '.', ''),
                number_format($y2, 1, '.', '')
            );
        }

        $svg .= sprintf(
            '<rect x="0" y="0" width="%s" height="%s" fill="none" stroke="#666666" stroke-width="1" rx="2"/>',
            number_format((float) $viewBoxWidth, 1, '.', ''),
            number_format((float) $viewBoxHeight, 1, '.', '')
        );
        $svg .= '</svg>';

        return $svg;
    }

}
