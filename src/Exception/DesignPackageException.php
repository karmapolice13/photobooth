<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * A design file (ZIP) cannot be used. The message is for the log, in English.
 */
class DesignPackageException extends \InvalidArgumentException
{
    /** Not a ZIP file. */
    public const TYPE = 'package_type';
    /** Cut off, broken, or packed in an unusual way. */
    public const DAMAGED = 'package_damaged';
    public const ENCRYPTED = 'package_encrypted';
    /** Too many bytes, packed or unpacked. */
    public const TOO_LARGE = 'package_too_large';
    public const TOO_MANY_FILES = 'package_too_many_files';
    /** A small file that would unpack to a huge one. */
    public const COMPRESSION = 'package_compression';
    /** A name with other characters than a-z, 0-9, "-", "_", and ".". */
    public const NAME = 'package_name';
    public const FOLDER = 'package_folder';
    public const LINK = 'package_link';
    public const DOUBLE_NAME = 'package_double_name';
    /** A ZIP inside the ZIP. */
    public const NESTED = 'package_nested';
    /** A file that does not belong to a design. */
    public const EXTRA_FILE = 'package_extra_file';
    public const MISSING_FILE = 'package_missing_file';
    /** The JSON file cannot be read. */
    public const JSON = 'package_json';
    /** A picture that is no PNG or JPG, or has the ending of the other one. */
    public const PICTURE_TYPE = 'package_picture_type';
    /** Made for a newer version of the app. */
    public const NEWER = 'package_newer';

    /**
     * @param string $detail Name of the file in the ZIP that is the problem, safe to show, or empty
     */
    public function __construct(public readonly string $reason, string $message, public readonly string $detail = '')
    {
        parent::__construct($message);
    }
}
