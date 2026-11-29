<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Throwable;

/** Uploaded logo and favicon (Settings). Falls back to the built-in ones. */
final class Branding
{
    public static function url(string $kind): ?string
    {
        try {
            $path = Settings::get($kind.'_path');
        } catch (Throwable) {
            return null;
        }

        return is_string($path) && $path !== '' ? Storage::disk('public')->url($path) : null;
    }

    /**
     * Square PNG app icons (install icon, home screen) made from the uploaded logo with GD:
     * the logo centred on white with a margin. Returns [] when GD is missing or the image can't be read.
     *
     * @return array<string, string> size => public-disk path
     */
    public static function makeIcons(string $logoPath): array
    {
        $disk = Storage::disk('public');
        if (! function_exists('imagecreatefromstring') || ! $disk->exists($logoPath)) {
            return [];
        }
        $src = @imagecreatefromstring((string) $disk->get($logoPath));
        if ($src === false) {
            return [];
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $out = [];
        foreach ([180, 192, 512] as $size) {
            $img = imagecreatetruecolor($size, $size);
            if ($img === false) {
                continue;
            }
            imagefill($img, 0, 0, (int) imagecolorallocate($img, 255, 255, 255));
            $box = (int) round($size * 0.8);
            $scale = min($box / max(1, $w), $box / max(1, $h));
            $dw = max(1, (int) round($w * $scale));
            $dh = max(1, (int) round($h * $scale));
            imagecopyresampled($img, $src, intdiv($size - $dw, 2), intdiv($size - $dh, 2), 0, 0, $dw, $dh, $w, $h);
            ob_start();
            imagepng($img);
            $png = (string) ob_get_clean();
            $path = "branding/app-icon-{$size}-".substr(sha1($logoPath), 0, 8).'.png';
            $disk->put($path, $png);
            $out[(string) $size] = $path;
        }

        return $out;
    }

    /**
     * Icon URLs for the install manifest and the home-screen icon: from the logo when uploaded.
     *
     * @return array{180: string, 192: string, 512: string}
     */
    public static function appIcons(): array
    {
        $fallback = ['180' => '/apple-touch-icon.png', '192' => '/icons/icon-192.png', '512' => '/icons/icon-512.png'];
        try {
            $icons = Settings::get('app_icons');
        } catch (Throwable) {
            return $fallback;
        }
        if (! is_array($icons)) {
            return $fallback;
        }
        $disk = Storage::disk('public');
        foreach (['180', '192', '512'] as $s) {
            if (isset($icons[$s]) && is_string($icons[$s]) && $icons[$s] !== '') {
                $fallback[$s] = $disk->url($icons[$s]);
            }
        }

        return $fallback;
    }
}
