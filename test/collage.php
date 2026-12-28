<?php

require_once __DIR__ . '/../admin/admin_boot.php';
require_once __DIR__ . '/../lib/test-text-position.php';

use Photobooth\Collage;
use Photobooth\Image;
use Photobooth\Enum\FolderEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Processor\ImageProcessor;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\StripDesignService;
use Symfony\Component\Filesystem\Filesystem;

// The strip that guests get. ?design=<id> shows one of several designs.
$stripDesign = StripDesignService::getInstance()->resolve($_GET['design'] ?? null);
if ($stripDesign !== null) {
    $config['collage'] = StripDesignService::applyTo($config['collage'], $stripDesign);
} elseif (Collage::usesEditorLayout($config['collage']['layout'], $config['collage']['orientation'])) {
    header('Location: ' . PathUtility::getPublicPath('admin/generator/'), true, 303);
    exit;
}

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

$languageService = LanguageService::getInstance();
$errorMessage = '';
$database = null;
$processor = null;
$hookWorkspace = null;
$positionPage = 'collage';
$saved = false;

try {
    $positionTarget = Collage::getTextPositionKey($config['collage']['layout'], $config['collage']['orientation']);
    $submittedText = readTestTextSettings($positionTarget);
    $vars['fileName'] = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
    $vars['style'] = 'collage';
    $vars['imageFilter'] = $config['filters']['defaults'];
    $vars['isCollage'] = true;
    $vars['editSingleCollage'] = false;
    $vars['srcImages'] = [];
    $vars['srcImages'][] = $vars['fileName'];
    $vars['singleImageFile'] = $vars['fileName'];
    $workspace = FolderEnum::TEST->absolute() . DIRECTORY_SEPARATOR . substr($vars['fileName'], 0, -4);
    $previewFile = $workspace . DIRECTORY_SEPARATOR . $vars['fileName'];
    $vars['tmpFile'] = $vars['resultFile'] = $previewFile;

    $imageHandler = new Image();
    $imageHandler->debugLevel = $config['dev']['loglevel'];
    $imageHandler->imageModified = false;

    if (class_exists('Photobooth\Processor\ImageProcessor')) {
        $processor = new ImageProcessor($imageHandler, $logger, $database, $vars, $config);
    }

    $preHook = $processor !== null && method_exists($processor, 'preCollageProcessing');
    $postHook = $processor !== null && method_exists($processor, 'postCollageProcessing');
    $usesFileHooks = $preHook || $postHook;
    $allowTextOnlyPreview = !$usesFileHooks;
    if ($usesFileHooks) {
        if (!mkdir($workspace, 0700)) {
            throw new \RuntimeException('Failed to create a test collage workspace.');
        }
        $hookWorkspace = $workspace;
        $vars['collageSrcImagePaths'] = [];
        foreach (ImageUtility::getDemoImages($config['collage']['limit'], random: false) as $i => $image) {
            $path = $hookWorkspace . DIRECTORY_SEPARATOR . $i . '_' . basename($image);
            if (!copy($image, $path)) {
                throw new \Exception('Failed to copy image.');
            }
            $vars['collageSrcImagePaths'][] = $path;
        }
    }

    if ($preHook && $processor !== null) {
        [$imageHandler, $vars, $config] = $processor->preCollageProcessing($imageHandler, $vars, $config);
    }

    $collageConfig = CollageConfigFactory::fromConfig($config);
    if ($stripDesign === null) {
        $collageConfig->textOnCollageEnabled = 'enabled';
    }
    $previewConfig = $config;
    if ($submittedText !== null) {
        $previewConfig['textoncollage']['layout_text_positions'][$positionTarget] = $submittedText;
    }
    $centerText = readTestTextCenter();
    if ($allowTextOnlyPreview && $submittedText !== null && $_POST['position_action'] === 'preview'
        && ($_POST['preview_layer'] ?? '') === 'text'
        && ConfigurationService::getInstance()->isCurrentRevision(readTestConfigurationRevision())
    ) {
        $captionConfig = clone $collageConfig;
        $caption = Collage::renderCollageTextPreview($previewConfig, $captionConfig, $centerText);
        if ($caption !== false && (string) imagesx($caption) === ($_POST['background_width'] ?? null)
            && (string) imagesy($caption) === ($_POST['background_height'] ?? null)
        ) {
            $response = [
                'src' => encodeTestPreviewImage($caption),
                'x' => $captionConfig->textZoneMode ? (int) round($captionConfig->textZoneX) : $captionConfig->textOnCollageLocationX,
                'y' => $captionConfig->textZoneMode ? (int) round($captionConfig->textZoneY) : $captionConfig->textOnCollageLocationY,
            ];
            header('Content-Type: application/json');
            echo json_encode($response, JSON_THROW_ON_ERROR);
            exit;
        }
        unset($caption);
    }

    $rendered = Collage::renderCollagePreview(
        $previewConfig,
        $vars['collageSrcImagePaths'] ?? ImageUtility::getDemoImages($config['collage']['limit'], random: false),
        $vars['imageFilter'],
        $collageConfig,
        $centerText,
        compositeText: $postHook
    );
    if ($rendered === false) {
        throw new \RuntimeException('Failed to generate test collage.');
    }
    [$previewImage, $previewText] = $rendered;
    unset($rendered);

    if ($postHook) {
        $stream = fopen($previewFile, 'xb');
        if ($stream === false) {
            throw new \RuntimeException('Failed to create a test collage file.');
        }
        try {
            if (!imagejpeg($previewImage, $stream, 100)) {
                throw new \RuntimeException('Failed to save the test collage.');
            }
        } finally {
            fclose($stream);
        }
        $vars['tmpFile'] = $vars['resultFile'] = $previewFile;
        [$imageHandler, $vars, $config] = $processor->postCollageProcessing($imageHandler, $vars, $config);
    }
    $positionEditable = $collageConfig->textOnCollageEnabled === 'enabled';
    $positionInZone = $collageConfig->textZoneMode;
    $positionX = $positionInZone ? (int) round($collageConfig->textZoneX) : $collageConfig->textOnCollageLocationX;
    $positionY = $positionInZone ? (int) round($collageConfig->textZoneY) : $collageConfig->textOnCollageLocationY;
    $textLines = [$collageConfig->textOnCollageLine1, $collageConfig->textOnCollageLine2, $collageConfig->textOnCollageLine3];
    $textDimensions = [
        'font_size' => $collageConfig->textOnCollageFontSize,
        'linespace' => $collageConfig->textOnCollageLinespace,
        'rotation' => $positionInZone ? $collageConfig->textZoneRotation : $collageConfig->textOnCollageRotation,
    ];
    if ($positionEditable && $submittedText !== null && $_POST['position_action'] === 'save') {
        $saved = saveTestTextSettings($submittedText, $positionPage, $positionTarget);
    }

    if (!$saved) {
        if ($postHook) {
            $path = $vars['resultFile'] ?? $previewFile;
            if ($path === $previewFile) {
                $path = $vars['tmpFile'] ?? $previewFile;
            }
            $bytes = is_file($path) ? file_get_contents($path) : false;
            if ($bytes === false || ($details = @getimagesizefromstring($bytes)) === false) {
                throw new \RuntimeException('Failed to read the processed test collage.');
            }
            $previewDimensions = [$details[0], $details[1]];
            $previewImageUrl = 'data:' . $details['mime'] . ';base64,' . base64_encode($bytes);
        } else {
            $previewDimensions = [imagesx($previewImage), imagesy($previewImage)];
            $previewImageUrl = encodeTestPreviewImage($previewImage, 100);
            if ($previewText !== null) {
                $previewTextUrl = encodeTestPreviewImage($previewText);
            }
        }
        unset($previewImage, $previewText, $bytes);
    }
} catch (\Exception $e) {
    $errorMessage = $e->getMessage();
    $logger->error($errorMessage);
} finally {
    if ($hookWorkspace !== null) {
        try {
            (new Filesystem())->remove($hookWorkspace);
        } catch (\Exception $e) {
            $logger->error($e->getMessage());
        }
    }
}
if ($saved) {
    exit;
}

$pageTitle = 'Collage test - ' . ApplicationService::getInstance()->getTitle();
$showTestTextStyles = true;
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup">
    <?= getAdminBar($languageService->translate('collageTest'), PathUtility::getPublicPath('test'), $languageService->translate('testMenu')) ?>
    <main class="qr-setup__main flex flex-col items-center">
        <div class="qr-card w-full max-w-3xl">
            <?php
                    if (empty($errorMessage)) {
                        include PathUtility::getAbsolutePath('template/components/test-text-position.php');
                    } else {
                        echo '<div class="flex flex-col gap-2">';
                        echo '<div class="qr-note qr-note--error"><div class="col-span-1">' . htmlspecialchars($errorMessage) . '</div></div>';
                        if (http_response_code() === 409) {
                            echo '<a class="underline" href="' . htmlspecialchars(PathUtility::getPublicPath('test/collage.php')) . '">' . $languageService->translate('reload') . '</a>';
                        }
                        echo '</div>';
                    }
?>
        </div>


        <div class="qr-card w-full max-w-3xl">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <?php
echo getMenuBtn(PathUtility::getPublicPath('admin'), 'admin_panel', $config['icons']['admin']);
echo getMenuBtn(PathUtility::getPublicPath('test'), 'testMenu', $config['icons']['admin']);
echo getMenuBtn(PathUtility::getPublicPath('admin/generator'), 'layout_generator', $config['icons']['take_collage']);
?>
            </div>
        </div>
    </main>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
