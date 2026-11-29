<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Throwable;

/** Uploaded ringtones per alert (Settings → Alerts & ringtones). Missing = built-in tone. */
final class Ringtones
{
    /** @var array<string, string> */
    public const EVENTS = [
        'table' => 'Table: call waiter, water, help',
        'cabin' => 'Cabin: call waiter, water, help',
        'order' => 'New QR order',
        'bill' => 'Request bill',
        'ping' => 'Kitchen: food ready',
    ];

    /**
     * @return array<string, string>
     */
    public static function paths(): array
    {
        try {
            $value = Settings::get('ringtones');
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $path) {
            if (is_string($key) && isset(self::EVENTS[$key]) && is_string($path) && $path !== '') {
                $out[$key] = $path;
            }
        }

        return $out;
    }

    /**
     * @return array{urls: array<string, string>, volume: int}
     */
    public static function forClient(): array
    {
        $disk = Storage::disk('public');

        return [
            'urls' => array_map(fn (string $p): string => $disk->url($p), self::paths()),
            'volume' => max(10, min(100, (int) Settings::get('ring_volume'))),
        ];
    }
}
