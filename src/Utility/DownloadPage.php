<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * The small page that guests open with the QR code. One file without scripts, tracking, or other files than the strip and its GIF.
 */
final class DownloadPage
{
    private const LOGO_WIDTH = 480;
    private const LOGO_HEIGHT = 240;

    /**
     * @param string $pictureLink Signed link. The storage sends the picture as a download, and pages can still show it.
     * @param string $logo Data URI, or empty to show the title instead
     * @param string $gifLink Signed link, or empty without a GIF. It has to be online before the page.
     */
    public static function create(string $title, string $pictureLink, int $end, string $logo = '', string $color = '', string $gifLink = ''): string
    {
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $escape($title);
        $link = $escape($pictureLink);
        $head = $logo === '' ? '<h1>' . $title . '</h1>' : '<h1><img class="logo" src="' . $escape($logo) . '" alt="' . $title . '"></h1>';
        $until = $escape(date('F j, Y, g:i A', $end));
        $color = preg_match('/^#[0-9a-f]{6}$/iD', $color) === 1 ? $color : '#3b2a1e';
        $gifLink = $escape($gifLink);
        $gif = $gifLink === '' ? '' : <<<HTML
            <h2>Your photos as a moving picture</h2>
            <img class="gif" src="{$gifLink}" alt="Your photos, one after the other">
            <a class="button" href="{$gifLink}" aria-label="Download the moving picture">Download</a>
            <p>On an iPhone, press and hold the moving picture to save it to your photos. On other phones, use Download.</p>

            HTML;

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
            <meta name="robots" content="noindex, nofollow, noarchive, noimageindex">
            <meta name="referrer" content="no-referrer">
            <meta name="format-detection" content="telephone=no, date=no">
            <title>{$title}</title>
            <style>
            body { margin: 0; padding: 1.5rem 1rem 3rem; background: #efe8d3; color: #2b2119; font: 1.125rem/1.5 system-ui, sans-serif; text-align: center; }
            h1 { margin: 0 0 1rem; font-size: 1.75rem; }
            h2 { margin: 2.5rem 0 1rem; font-size: 1.375rem; }
            img { max-width: 100%; height: auto; }
            .logo { width: 12rem; mix-blend-mode: multiply; }
            .strip { display: block; margin: 0 auto 1.5rem; max-height: 75vh; width: auto; box-shadow: 0 0.25rem 1rem rgba(0, 0, 0, 0.25); }
            .gif { display: block; margin: 0 auto 1.5rem; max-height: 75vh; box-shadow: 0 0.25rem 1rem rgba(0, 0, 0, 0.25); }
            .button { display: inline-block; padding: 1rem 2.5rem; border-radius: 2rem; background: {$color}; color: #fff; font-size: 1.25rem; font-weight: 700; text-decoration: none; }
            .button:focus-visible { outline: 0.25rem solid #2b2119; outline-offset: 0.25rem; }
            </style>
            </head>
            <body>
            {$head}
            <img class="strip" src="{$link}" alt="Your photo strip">
            <a class="button" href="{$link}">Download</a>
            <p>On an iPhone, you can also press and hold the picture to save it to your photos.</p>
            {$gif}<p>Available until <strong>{$until}</strong>.</p>
            </body>
            </html>

            HTML;
    }

    /**
     * A small copy of the logo inside of the page. Empty when the file is missing or no PNG or JPG.
     */
    public static function createLogo(string $file): string
    {
        $size = is_file($file) ? @getimagesize($file) : false;
        $image = match ($size === false ? null : $size[2]) {
            IMAGETYPE_PNG => @imagecreatefrompng($file),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            default => false,
        };
        if ($image === false) {
            return '';
        }
        $scale = min(1, self::LOGO_WIDTH / imagesx($image), self::LOGO_HEIGHT / imagesy($image));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $copy = imagecreatetruecolor($width, $height);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        ob_start();
        imagepng($copy, null, 9);

        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }
}
