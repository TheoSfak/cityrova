<?php

declare(strict_types=1);

namespace Cityrova\Support;

use Cityrova\Core\Http\ValidationException;

/**
 * Reads the geometry of a GPX file (track segments, or routes) for curated routes drawn by admins.
 * Hardened: no DOCTYPE at all (no external entities, no entity expansion), no network access while
 * parsing, a size and point cap, coordinates range-checked.
 */
final class Gpx
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_POINTS = 50000;

    /** @return list<list<array{0:float,1:float}>> one piece per track segment or route */
    public static function parse(string $xml): array
    {
        $fail = static fn (): ValidationException => new ValidationException(['gpx' => __('curated.gpx_invalid')]);
        if ($xml === '' || strlen($xml) > self::MAX_BYTES) {
            throw $fail();
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw $fail();
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($doc === false || strtolower($doc->getName()) !== 'gpx') {
            throw $fail();
        }
        $pieces = [];
        $total = 0;
        $groups = $doc->xpath("//*[local-name()='trkseg']") ?: [];
        $pointName = 'trkpt';
        if (!$groups) {
            $groups = $doc->xpath("//*[local-name()='rte']") ?: [];
            $pointName = 'rtept';
        }
        foreach ($groups as $group) {
            $piece = [];
            foreach ($group->xpath("./*[local-name()='{$pointName}']") ?: [] as $pt) {
                $lat = filter_var((string) $pt['lat'], FILTER_VALIDATE_FLOAT);
                $lng = filter_var((string) $pt['lon'], FILTER_VALIDATE_FLOAT);
                if ($lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
                    throw $fail();
                }
                if (++$total > self::MAX_POINTS) {
                    throw new ValidationException(['gpx' => __('curated.gpx_too_big')]);
                }
                $piece[] = [round((float) $lat, 6), round((float) $lng, 6)];
            }
            if (count($piece) >= 2) {
                $pieces[] = $piece;
            }
        }
        if (!$pieces) {
            throw new ValidationException(['gpx' => __('curated.gpx_empty')]);
        }
        return $pieces;
    }
}
