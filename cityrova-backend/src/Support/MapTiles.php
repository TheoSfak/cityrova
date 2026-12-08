<?php

declare(strict_types=1);

namespace Cityrova\Support;

/**
 * What a map needs to draw its background, for the app (GET /map/config) and the City Explorer page.
 * The vector style (OpenFreeMap by default) is drawn by MapLibre inside Leaflet; the raster tiles are
 * the fallback for devices without WebGL2, or for everyone when MAP_STYLE_URL=false.
 */
final class MapTiles
{
    /** @return array{tile_url:string, attribution:string, attribution_url:string, max_zoom:int, style_url:string, style_attribution:list<array{text:string, url:string}>} */
    public static function client(): array
    {
        return [
            'tile_url' => (string) config('maps.tile_url'),
            'attribution' => (string) config('maps.tile_attribution'),
            'attribution_url' => (string) config('maps.tile_attribution_url'),
            'max_zoom' => (int) config('maps.max_zoom', 19),
            'style_url' => self::styleUrl(),
            'style_attribution' => self::attribution((string) config('maps.style_attribution')),
        ];
    }

    /** The vector style URL, or '' when the vector map is switched off. */
    public static function styleUrl(): string
    {
        return (string) config('maps.style_url');
    }

    /**
     * "Text|https://url; Text|https://url" as a list of credits. A part without a valid http(s) URL keeps
     * its text and gets no link.
     *
     * @return list<array{text:string, url:string}>
     */
    public static function attribution(string $spec): array
    {
        $out = [];
        foreach (explode(';', $spec) as $part) {
            [$text, $url] = array_map('trim', explode('|', $part, 2)) + [1 => ''];
            if ($text === '') {
                continue;
            }
            $out[] = ['text' => $text, 'url' => preg_match('#^https?://[^\s"<>]+$#i', $url) ? $url : ''];
        }
        return $out;
    }

    /** " https://host" (with "*." for {s} subdomains) for a CSP source list, or '' when the URL is unusable. */
    public static function origin(string $url): string
    {
        $parts = parse_url(str_replace('{s}', 'a', $url));
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || empty($parts['host'])) {
            return '';
        }
        $host = str_contains($url, '{s}.') ? '*.' . substr($parts['host'], 2) : $parts['host'];
        return ' ' . $parts['scheme'] . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
