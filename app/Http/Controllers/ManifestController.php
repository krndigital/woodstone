<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Branding;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Install manifest (PWA, step 14): the restaurant's name and, when a logo is uploaded,
 * icons made from it; otherwise the WoodStone mountain-and-fire icon.
 */
class ManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            $name = Settings::string('restaurant_name');
        } catch (Throwable) {
            $name = '';
        }
        $icons = Branding::appIcons();

        return response()->json([
            'name' => $name !== '' ? $name : 'WoodStone RMS',
            'short_name' => 'WoodStone',
            'description' => 'Orders, kitchen and billing',
            'start_url' => '/pos',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#ffffff',
            'theme_color' => '#ea580c',
            'icons' => [
                ['src' => $icons['192'], 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $icons['512'], 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $icons['512'], 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
