<?php

/** @var array<string, mixed> $config */
require_once '../lib/boot.php';

use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Service\LoggerService;
use Photobooth\Service\StripDesignService;
use Photobooth\Service\StripGifService;

/*
 * The photos that were just taken, in every look that guests can choose. See the contract in docs/workflow.md.
 * It only reads. Nothing is stored, so there are no more copies of the photos to delete.
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');

checkCsrfOrFail($_POST);
// Other requests of the booth must not wait for it.
session_write_close();

$logger = LoggerService::getInstance()->getLogger('main');

$file = $_POST['file'] ?? null;
$style = $_POST['style'] ?? null;
if (!$config['filters']['page'] || !is_string($file) || !preg_match('/^[A-Za-z0-9_-]+\.jpg$/', $file) || !in_array($style, ['photo', 'custom', 'collage'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request']);
    exit();
}

try {
    $path = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . $file;
    $photos = [$path];
    if ($style === 'collage') {
        // As in applyEffects.php, so the photos look as they will on the strip
        if (is_string($_POST['collageLayout'] ?? null) && ($_POST['stripDesign'] ?? '') === '') {
            $config['collage']['layout'] = $_POST['collageLayout'];
        }
        $limitData = Collage::calculateLimit($config['collage'], $logger);
        $config['collage']['limit'] = $limitData['limit'];
        $config['collage']['placeholder'] = $limitData['placeholderEnabled'];
        $design = StripDesignService::getInstance()->forStrip($file, $_POST['stripDesign'] ?? null);
        if ($design !== null) {
            $config['collage'] = StripDesignService::applyTo($config['collage'], $design);
        }
        [$photos] = Collage::getCollageFiles($config['collage'], $path, $file, []);
    } else {
        [$width, $height] = @getimagesize($path) ?: throw new RuntimeException('The photo is missing.');
        $isOnItsSide = in_array(abs($config['picture']['rotation']), [90, 270], true);
        $slot = ['index' => 1, 'x' => 0, 'y' => 0, 'w' => $isOnItsSide ? $height : $width, 'h' => $isOnItsSide ? $width : $height, 'fit' => 'cover'];
        $config['collage']['strip'] = ['photos' => 1, 'slots' => [$slot + StripDesignService::SLOT_DEFAULTS], 'template' => null, 'template_first' => false, 'layout' => []];
        $config['collage']['placeholder'] = false;
    }

    $looks = (new StripGifService())->createLooks($config, $photos, ImageFilterEnum::forGuests($config['filters']));
    echo json_encode([
        'looks' => array_map(static fn (array $pictures): array => array_map(
            static fn (string $picture): string => 'data:image/jpeg;base64,' . base64_encode($picture),
            $pictures
        ), $looks),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $logger->error('The looks could not be shown: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'The looks could not be shown.']);
}
