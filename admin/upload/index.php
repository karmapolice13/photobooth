<?php

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\FileUploader;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;
use Photobooth\Service\LoggerService;

// CSRF token helper
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

$languageService = LanguageService::getInstance();
$pageTitle = 'File uploader - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

$errors = [];
$failedFiles = [];
$success = false;
$folderName = null;
$labelClass = 'w-full flex flex-col mb-1';
$inputClass = 'w-full h-10 border border-solid border-gray-300 focus:border-brand-1 rounded-md px-3 mb-3 mt-auto';
$btnClass = 'w-full h-12 rounded-full bg-brand-1 text-white flex items-center justify-center relative ml-auto border-2 border-solid border-brand-1 hover:bg-white hover:text-brand-1 transition font-bold px-4';
$max_file_size = round(FileUploader::getMaxFileSize() / 1024 / 1024, 1) . ' MB';
$postLimit = ini_parse_quantity((string) ini_get('post_max_size'));
$requestTooLarge = sprintf($languageService->translate('upload_request_too_large'), round($postLimit / 1024 / 1024, 1) . ' MB');
$maxFiles = max(1, (int) ini_get('max_file_uploads'));
// The browser checks these before it sends anything. PHP leaves out files above its number without a message.
$limits = [
    'fileSize' => FileUploader::getMaxFileSize(),
    'totalSize' => $postLimit,
    'files' => $maxFiles,
    'fileTooLarge' => $languageService->translate('upload_file_too_large'),
    'requestTooLarge' => $requestTooLarge,
    'tooManyFiles' => sprintf($languageService->translate('upload_too_many_files'), $maxFiles),
    'uploading' => $languageService->translate('uploading'),
];
$errorClass = 'p-2 rounded-sm bg-red-100 text-red-900 border-2 border-red-800 break-words';
$savedFiles = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    // PHP drops the whole form when all files together are above "post_max_size".
    $errors['size'] = 'upload_request_too_large';
}

if (isset($_POST['submit'])) {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $errors['csrf'] = 'csrf';
    }

    $folderName = $_POST['folder_name'];
    $uploadedFiles = $_FILES['files'] ?? ['name' => []];

    if (!isset($errors['csrf'])) {
        $uploader = new FileUploader($folderName, $uploadedFiles, $logger);
        $response = $uploader->uploadFiles();

        list($success, $message, $errors, $savedFiles, $failedFiles) = [
            $response['success'],
            $response['message'],
            $response['errors'],
            $response['uploadedFiles'],
            $response['failedFiles']
        ];
    }
}
?>

<div class="w-full h-screen grid place-items-center absolute bg-brand-2 px-6 py-12 overflow-x-hidden overflow-y-auto">
    <div class="w-full flex items-center justify-center flex-col">
        <div class="w-full max-w-xl rounded-lg p-8 bg-white flex flex-col shadow-xl">
            <form id="upload-form" action="<?php echo $_SERVER['PHP_SELF']; ?>" method="POST" enctype="multipart/form-data" data-limits="<?= htmlspecialchars((string) json_encode($limits), ENT_QUOTES) ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                <div class="w-full flex flex-col items-center justify-center text-2xl font-bold text-brand-1 mb-2">
                    File uploader
                </div>

                <div class="relative">
                    <label class="<?= $labelClass ?>" for="folder_name"><?=$languageService->translate('upload_folder')?></label>
                    <select class="<?= $inputClass ?>" name="folder_name">
                        <option value="private/images/background" <?= $folderName === 'private/images/background' ? 'selected' : '' ?>>images/background</option>
                        <option value="private/images/keyingBackgrounds" <?= $folderName === 'private/images/keyingBackgrounds' ? 'selected' : '' ?>>images/keyingBackgrounds</option>
                        <option value="private/images/frames" <?= $folderName === 'private/images/frames' ? 'selected' : '' ?>>images/frames</option>
                        <option value="private/images/logo" <?= $folderName === 'private/images/logo' ? 'selected' : '' ?>>images/logo</option>
                        <option value="private/images/placeholder" <?= $folderName === 'private/images/placeholder' ? 'selected' : '' ?>>images/placeholder</option>
                        <option value="private/images/cheese" <?= $folderName === 'private/images/cheese' ? 'selected' : '' ?>>images/cheese</option>
                        <option value="private/images/demo" <?= $folderName === 'private/images/demo' ? 'selected' : '' ?>>images/demo</option>
                        <option value="private/videos/background" <?= $folderName === 'private/videos/background' ? 'selected' : '' ?>>videos/background</option>
                        <option value="private/screensavers" <?= $folderName === 'private/screensavers' ? 'selected' : '' ?>>screensavers</option>
                        <option value="private/fonts" <?= $folderName === 'private/fonts' ? 'selected' : '' ?>>fonts</option>
                    </select>
                    <label class="<?= $labelClass ?>" for="files"><?=$languageService->translate('upload_selection')?></label>
                    <input class="<?= $labelClass ?>" type="file" name="files[]" id="files" multiple accept="image/*, video/*, .ttf" required>
                    <div class="my-2"><?= $languageService->translate('file_upload_max_size') ?> <?= $max_file_size ?></div>
                    <div id="upload-problems" class="<?= $errorClass ?> mb-2 whitespace-pre-line" role="alert" hidden></div>
                    <?php
                        if (isset($errors['size'])) {
                            echo '<div class="' . $errorClass . '">' . $requestTooLarge . '</div>';
                        }
if (isset($errors['csrf'])) {
    echo '<div class="' . $errorClass . '">' . $languageService->translate('invalid_session') . '</div>';
}
?>
                </div>

                <?php
if (count($savedFiles) > 0) {
    echo '<div class="uploadedFiles p-2 mb-2 rounded-sm bg-green-100 text-green-900 border-2 border-green-800 break-words"><strong>' . $languageService->translate('upload_saved_as') . '</strong><ul><li>' . implode('</li><li>', $savedFiles) . '</li></ul></div>';
}
if (count($failedFiles) > 0) {
    echo '<div class="flex flex-col gap-2">';
    foreach ($failedFiles as $fileName => $reason) {
        echo '<div class="' . $errorClass . '"><strong>' . htmlspecialchars((string) $fileName, ENT_QUOTES | ENT_SUBSTITUTE) . '</strong><div>' . $languageService->translate($reason) . '</div></div>';
    }
    echo '</div>';
}
?>

                <div class="mt-6">
                    <input class="<?= $btnClass ?>" type="submit" name="submit" value="Upload">
                </div>
            </form>
        </div>

        <div class="w-full max-w-xl my-12 border-b border-solid border-white border-opacity-20">
        </div>

        <div class="w-full max-w-xl rounded-lg py-8 bg-white flex flex-col shadow-xl relative">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 px-4 ">
            <?php
echo getMenuBtn(PathUtility::getPublicPath('admin'), 'admin_panel', $config['icons']['admin']);

if (isset($_SESSION['auth']) && $_SESSION['auth'] === true) {
    echo getMenuBtn(PathUtility::getPublicPath('login/logout.php'), 'logout', $config['icons']['logout']);
}
?>
            </div>
        </div>
    </div>
</div>
<?php

include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . AssetService::getInstance()->getUrl('resources/js/admin/upload.js') . '"></script>';

if ($success) {
    echo '<script>setTimeout(function(){openToast(' . json_encode($languageService->translate('upload_success')) . ')},500);</script>';
}
if (count($errors) > 0) {
    echo '<script>setTimeout(function(){openToast(' . json_encode($languageService->translate($savedFiles === [] ? 'upload_error' : 'upload_partly')) . ', "isError", 5000)},500);</script>';
}

include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
