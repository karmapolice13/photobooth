<?php

namespace Photobooth\Logger;

use Monolog\Handler\StreamHandler;
use Monolog\LogRecord;

/**
 * Writes logs to a .php file that shows nothing when it is requested in a
 * browser. This works on every web server, even when .htaccess is ignored.
 */
class ProtectedStreamHandler extends StreamHandler
{
    public const GUARD = "<?php __halt_compiler(); ?>\n";

    protected function write(LogRecord $record): void
    {
        self::protect((string) $this->url);
        parent::write($record);
    }

    /**
     * Start an empty or missing log file with the guard.
     */
    public static function protect(string $file): void
    {
        clearstatcache(true, $file);
        if (!is_file($file) || filesize($file) === 0) {
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0755, true);
            }
            file_put_contents($file, self::GUARD, FILE_APPEND | LOCK_EX);
        }
    }

    public static function read(string $file): string
    {
        return str_replace(self::GUARD, '', (string) file_get_contents($file));
    }
}
