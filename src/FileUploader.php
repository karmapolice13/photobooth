<?php

namespace Photobooth;

use Photobooth\Utility\FileUtility;
use Photobooth\Utility\FontUtility;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\VideoUtility;

class FileUploader
{
    // The name of the folder where files will be uploaded
    private string $folderName;
    // Array of uploaded files ($_FILES)
    private array $uploadedFiles;
    // Path to the folder on the server
    private string $folderPath;
    /** @var array<string, array<string, string[]>> MIME types for each file extension, by folder */
    private array $typeChecker;
    // Array to store general error messages
    private array $errors = [];
    // Array to store failed files and their errors
    private array $failedFiles = [];
    // Logger instance for debugging
    private Logger\NamedLogger $logger;
    // Hard size limit per file (bytes) to prevent abuse. PHP may allow less.
    private const MAX_FILE_SIZE = 50 * 1024 * 1024; // 50 MB
    // Windows does not allow files with these names.
    private const RESERVED_NAMES = '/^(con|prn|aux|nul|com[0-9]|lpt[0-9])$/i';

    // Predefined error messages for various scenarios
    private array $errorMessages = [
        'upload_wrong_type' => 'The file is not in the correct type list',
        'upload_file_already_exists' => 'The file already exists in the folder',
        'upload_unable_to_write_folder' => 'Unable to upload the file to the folder. Enable write access!',
        'upload_folder_invalid' => 'The folder is not valid',
        'upload_file_too_large' => 'The file is too large',
        'upload_file_empty' => 'The file is empty',
        'upload_wrong_content' => 'The content does not match the type of the file, or the file is damaged',
    ];

    public function __construct(string $folderName, array $uploadedFiles, Logger\NamedLogger $logger)
    {
        $this->folderName = $folderName;
        $this->uploadedFiles = $uploadedFiles;
        $this->logger = $logger;

        $images = array_fill_keys(ImageUtility::supportedFileExtensionsSelect, ImageUtility::supportedMimeTypesSelect);
        $videos = array_fill_keys(VideoUtility::supportedFileExtensionsSelect, VideoUtility::supportedMimeTypesSelect);
        $fonts = array_fill_keys(FontUtility::supportedFileExtensionsSelect, FontUtility::supportedMimeTypesSelect);
        $this->typeChecker = [
            'data/tmp' => $images,
            'private/images/background' => $images,
            'private/images/keyingBackgrounds' => $images,
            'private/images/frames' => $images,
            'private/images/logo' => $images,
            'private/images/placeholder' => $images,
            'private/images/cheese' => $images,
            'private/images/demo' => $images,
            'private/fonts' => $fonts,
            'private/videos/background' => $videos,
            'private/screensavers' => $images + $videos,
        ];
    }

    /**
     * Largest file in bytes that can be uploaded, with the limits of PHP.
     */
    public static function getMaxFileSize(): int
    {
        $limits = [self::MAX_FILE_SIZE];
        foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
            // 0 turns the limit off.
            $limits[] = ini_parse_quantity((string) ini_get($setting)) ?: PHP_INT_MAX;
        }

        return min($limits);
    }

    public function uploadFiles(): array
    {
        $this->logger->debug('Received folderName', [$this->folderName]);

        if (!$this->isFolderValid()) {
            return $this->getResponse(false, $this->errorMessages['upload_folder_invalid'], [], $this->failedFiles);
        }

        if (!$this->prepareFolder()) {
            return $this->getResponse(false, $this->errorMessages['upload_unable_to_write_folder'], [], $this->failedFiles);
        }

        $uploadedFileNames = $this->processFiles();
        $success = empty($this->errors) && empty($this->failedFiles);

        return $this->getResponse(
            $success,
            $success ? 'Files uploaded successfully.' : 'Some files failed to upload.',
            $uploadedFileNames,
            $this->failedFiles
        );
    }

    private function isFolderValid(): bool
    {
        if (!isset($this->typeChecker[$this->folderName])) {
            $this->addError($this->folderName, 'upload_folder_invalid');
            return false;
        }

        $this->folderPath = PathUtility::getAbsolutePath($this->folderName);
        return true;
    }

    private function prepareFolder(): bool
    {
        try {
            FileUtility::createDirectory($this->folderPath);
        } catch (\Exception $exception) {
            $this->logger->error($exception->getMessage());
        }

        if (!is_dir($this->folderPath) || !is_writable($this->folderPath)) {
            $this->addError($this->folderName, 'upload_unable_to_write_folder');
            return false;
        }

        return true;
    }

    private function processFiles(): array
    {
        $uploadedFileNames = [];

        foreach ($this->uploadedFiles['name'] as $index => $fileName) {
            if (!is_string($fileName)) {
                // Skip malformed entries where filename is not a string
                $this->addError((string)$index, 'upload_wrong_type');
                continue;
            }

            $fileError = $this->uploadedFiles['error'][$index];

            if ($fileError !== UPLOAD_ERR_OK) {
                $isTooLarge = in_array($fileError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
                $this->addError($fileName, $isTooLarge ? 'upload_file_too_large' : FileUtility::getErrorMessage((int) $fileError));
                continue;
            }

            $this->logger->debug('Processing file', [$fileName]);
            $fileTmpName = $this->uploadedFiles['tmp_name'][$index] ?? '';
            $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            if (!$this->validateFile($fileName, $extension, $fileTmpName, (int) ($this->uploadedFiles['size'][$index] ?? 0))) {
                continue;
            }

            $savedName = $this->saveFile($fileName, $extension, $fileTmpName);
            if ($savedName !== null) {
                $uploadedFileNames[] = $savedName;
            }
        }

        return $uploadedFileNames;
    }

    private function validateFile(string $fileName, string $extension, string $tmpPath, int $fileSize): bool
    {
        if ($fileSize <= 0) {
            $this->addError($fileName, 'upload_file_empty');

            return false;
        }

        // Enforce size limit early using the provided size field
        if ($fileSize > self::MAX_FILE_SIZE) {
            $this->addError($fileName, 'upload_file_too_large');

            return false;
        }

        $mimeTypes = $this->typeChecker[$this->folderName][$extension] ?? null;
        if ($mimeTypes === null) {
            $this->addError($fileName, 'upload_wrong_type');

            return false;
        }

        // Trusted MIME via finfo
        $detectedMime = null;
        if ($tmpPath && function_exists('finfo_open')) {
            $finfo        = finfo_open(FILEINFO_MIME_TYPE);
            $detectedMime = $finfo ? finfo_file($finfo, $tmpPath) : null;
        }

        if (!$detectedMime || !in_array($detectedMime, $mimeTypes, true) || !$this->isReadable($extension, $tmpPath)) {
            $this->addError($fileName, 'upload_wrong_content');

            return false;
        }

        return true;
    }

    /**
     * Open pictures and fonts, because their first bytes alone do not make them usable.
     */
    private function isReadable(string $extension, string $path): bool
    {
        if (in_array($extension, FontUtility::supportedFileExtensionsSelect, true)) {
            return @imagettfbbox(12, 0, $path, 'A') !== false;
        }

        return $extension === 'svg'
            || !in_array($extension, ImageUtility::supportedFileExtensionsSelect, true)
            || @getimagesize($path) !== false;
    }

    /**
     * Name of letters, digits, "-", and "_" with one extension, for example "photo_1.jpg" for "photo (1).jpg"
     */
    private static function createSafeName(string $fileName): string
    {
        // The browser may send a path.
        $name = basename(str_replace('\\', '/', $fileName));
        $name = pathinfo($name, PATHINFO_FILENAME);
        // Keep the letter of characters such as "\u{00F1}".
        $name = (string) preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($name, \Normalizer::FORM_D) ?: '');
        $name = trim((string) preg_replace('/[^A-Za-z0-9-]+/', '_', $name), '_-');
        $name = rtrim(substr($name, 0, 100), '_-');

        return match (true) {
            $name === '' => 'file',
            preg_match(self::RESERVED_NAMES, $name) === 1 => 'file_' . $name,
            default => $name,
        };
    }

    /**
     * Save the file under a free name. Existing files are never replaced.
     *
     * @return string|null The name in the folder
     */
    private function saveFile(string $fileName, string $extension, string $fileTmpName): ?string
    {
        $safeName = self::createSafeName($fileName);
        $savedName = $safeName . '.' . $extension;
        $filePath = $this->folderPath . DIRECTORY_SEPARATOR . $savedName;
        // Creating the file reserves its name, also when another upload runs at the same time.
        $number = 1;
        while (($handle = @fopen($filePath, 'x')) === false) {
            if (!file_exists($filePath)) {
                $this->addError($fileName, 'upload_unable_to_write_folder');

                return null;
            }
            if (is_file($filePath) && hash_file('sha256', $filePath) === hash_file('sha256', $fileTmpName)) {
                $this->addError($fileName, 'upload_file_already_exists');

                return null;
            }
            $savedName = $safeName . '-' . ++$number . '.' . $extension;
            $filePath = $this->folderPath . DIRECTORY_SEPARATOR . $savedName;
        }
        fclose($handle);

        if (!$this->moveFile($fileTmpName, $filePath)) {
            @unlink($filePath);
            $this->addError($fileName, 'file_upload:error_cant_write');

            return null;
        }
        if (!@chmod($filePath, 0644)) {
            $this->logger->debug('Warning: Failed to change moved file permissions', [$filePath]);
        }
        $this->logger->debug('File uploaded successfully', [$filePath]);

        return $savedName;
    }

    protected function moveFile(string $fileTmpName, string $filePath): bool
    {
        return move_uploaded_file($fileTmpName, $filePath);
    }

    private function addError(string $identifier, string $errorKey): void
    {
        $errorMessage = $this->errorMessages[$errorKey] ?? $errorKey;
        $this->errors[$identifier] = $errorMessage;
        $this->failedFiles[$identifier] = $errorKey;
        $this->logger->debug($errorMessage, [$identifier]);
    }

    private function getResponse(bool $success, string $message, array $uploadedFileNames, array $failedFiles): array
    {
        return [
            'success' => $success,
            'message' => $message,
            'errors' => $this->errors,
            'uploadedFiles' => $uploadedFileNames,
            'failedFiles' => $failedFiles
        ];
    }
}
