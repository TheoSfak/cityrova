<?php

declare(strict_types=1);

namespace Cityrova\Support;

/**
 * A pure PHP port of the parts of Uber's H3 library (https://github.com/uber/h3, Apache License 2.0,
 * Copyright Uber Technologies, Inc.) that CITYROVA needs: point → cell, cell → centre, cell →
 * boundary, parent cell and the hex string form. Cell ids are 64-bit integers stored as
 * BIGINT UNSIGNED (the top bit of an H3 cell is always 0, so they fit PHP's int).
 *
 * The algorithms follow H3's C sources (faceijk.c, h3Index.c, coordijk.c, latLng.c); the lookup
 * tables come from the library itself (H3Tables). tests/Unit/H3Test.php checks the output against
 * values produced by the official h3-js build.
 */
final class H3
{
    public const MAX_RES = 15;

    private const EPSILON = 0.0000000000000001;
    private const FLT_EPSILON = 1.1920928955078125e-7;
    private const SQRT3_2 = 0.8660254037844386467637231707529361834714;
    private const RSIN60 = 1.1547005383792515290182975610039149112953;
    private const SQRT7 = 2.6457513110645905905016157536392604257102;
    private const AP7_ROT_RADS = 0.333473172251832115336090755351601070065900389;
    private const RES0_U_GNOMONIC = 0.38196601125010500003;

    private const CENTER_DIGIT = 0;
    private const K_AXES_DIGIT = 1;
    private const I_AXES_DIGIT = 4;
    private const IK_AXES_DIGIT = 5;
    private const INVALID_DIGIT = 7;

    private const NO_OVERAGE = 0;
    private const FACE_EDGE = 1;
    private const NEW_FACE = 2;

    private const IJ = 1;
    private const KI = 2;
    private const JK = 3;

    private const UNIT_VECS = [[0, 0, 0], [0, 0, 1], [0, 1, 0], [0, 1, 1], [1, 0, 0], [1, 0, 1], [1, 1, 0]];
    private const MAX_DIM_BY_CII_RES = [2, -1, 14, -1, 98, -1, 686, -1, 4802, -1, 33614, -1, 235298, -1, 1647086, -1, 11529602];
    private const UNIT_SCALE_BY_CII_RES = [1, -1, 7, -1, 49, -1, 343, -1, 2401, -1, 16807, -1, 117649, -1, 823543, -1, 5764801];

    /** H3_INIT: mode 0, res 0, base cell 0, every digit 7. */
    private const H3_INIT = 35184372088831;

    /** @var list<array{0:float,1:float}>|null face centres as [lat, lng] radians */
    private static ?array $faceCenterGeo = null;
    /** @var array<int,array<int,int>>|null */
    private static ?array $adjacentFaceDir = null;

    // ------------------------------------------------------------------ public API

    /** The cell containing a point (degrees) at a resolution 0–15. */
    public static function latLngToCell(float $lat, float $lng, int $res): int
    {
        if ($res < 0 || $res > self::MAX_RES || !is_finite($lat) || !is_finite($lng)) {
            throw new \InvalidArgumentException('Invalid H3 input');
        }
        [$face, $x, $y] = self::geoToHex2d(deg2rad($lat), deg2rad($lng), $res);
        $h = self::faceIjkToH3($face, self::hex2dToCoordIjk($x, $y), $res);
        if ($h === 0) {
            throw new \RuntimeException('H3 index out of range');
        }
        return $h;
    }

    /** @return array{0:float,1:float} the cell centre as [lat, lng] degrees */
    public static function cellToLatLng(int $h): array
    {
        $res = self::getResolution($h);
        [$face, $ijk] = self::h3ToFaceIjk($h);
        [$x, $y] = self::ijkToHex2d($ijk);
        [$lat, $lng] = self::hex2dToGeo($x, $y, $face, $res, false);
        return [rad2deg($lat), rad2deg($lng)];
    }

    /** @return list<array{0:float,1:float}> the cell's vertices, counter-clockwise, as [lat, lng] degrees */
    public static function cellToBoundary(int $h): array
    {
        $res = self::getResolution($h);
        [$face, $ijk] = self::h3ToFaceIjk($h);
        $verts = self::isPentagon($h)
            ? self::faceIjkPentToCellBoundary($face, $ijk, $res)
            : self::faceIjkToCellBoundary($face, $ijk, $res);
        return array_map(static fn (array $g): array => [rad2deg($g[0]), rad2deg($g[1])], $verts);
    }

    public static function cellToParent(int $h, int $parentRes): int
    {
        $res = self::getResolution($h);
        if ($parentRes < 0 || $parentRes > $res) {
            throw new \InvalidArgumentException('Invalid parent resolution');
        }
        $p = ($h & ~(0xF << 52)) | ($parentRes << 52);
        for ($r = $parentRes + 1; $r <= $res; $r++) {
            $p = self::setDigit($p, $r, self::INVALID_DIGIT);
        }
        return $p;
    }

    public static function getResolution(int $h): int
    {
        return ($h >> 52) & 0xF;
    }

    public static function getBaseCell(int $h): int
    {
        return ($h >> 45) & 0x7F;
    }

    public static function isPentagon(int $h): bool
    {
        return H3Tables::BASE_CELL_DATA[self::getBaseCell($h)][4] === 1 && self::leadingNonZeroDigit($h) === 0;
    }

    /** A structurally valid cell id (mode 1, digits in range, no deleted pentagon sub-sequence). */
    public static function isValidCell(int $h): bool
    {
        if ($h <= 0 || (($h >> 59) & 0xF) !== 1 || (($h >> 56) & 0x7) !== 0) {
            return false;
        }
        $base = self::getBaseCell($h);
        if ($base >= 122) {
            return false;
        }
        $res = self::getResolution($h);
        $leading = 0;
        for ($r = 1; $r <= 15; $r++) {
            $d = self::getDigit($h, $r);
            if ($r <= $res) {
                if ($d === self::INVALID_DIGIT) {
                    return false;
                }
                if ($leading === 0 && $d !== 0) {
                    $leading = $d;
                }
            } elseif ($d !== self::INVALID_DIGIT) {
                return false;
            }
        }
        return !(H3Tables::BASE_CELL_DATA[$base][4] === 1 && $leading === self::K_AXES_DIGIT);
    }

    public static function toString(int $h): string
    {
        return dechex($h);
    }

    public static function fromString(string $s): int
    {
        if (!preg_match('/^[0-9a-f]{15,16}$/i', $s)) {
            throw new \InvalidArgumentException('Invalid H3 string');
        }
        return self::hexToInt($s);
    }

    // ------------------------------------------------------------------ point → index

    /** @return array{0:int,1:float,2:float} [face, x, y] */
    private static function geoToHex2d(float $lat, float $lng, int $res): array
    {
        $cosLat = cos($lat);
        $v = [cos($lng) * $cosLat, sin($lng) * $cosLat, sin($lat)];
        $face = 0;
        $sqd = 5.0;
        foreach (H3Tables::FACE_CENTER_POINT as $f => $c) {
            $d = ($c[0] - $v[0]) ** 2 + ($c[1] - $v[1]) ** 2 + ($c[2] - $v[2]) ** 2;
            if ($d < $sqd) {
                $face = $f;
                $sqd = $d;
            }
        }
        $r = acos(1 - $sqd / 2);
        if ($r < self::EPSILON) {
            return [$face, 0.0, 0.0];
        }
        $center = self::faceCenterGeo()[$face];
        $theta = self::posAngle(H3Tables::FACE_AXES_AZ_RADS_CII[$face][0] - self::posAngle(self::azimuth($center[0], $center[1], $lat, $lng)));
        if ($res % 2 === 1) {
            $theta = self::posAngle($theta - self::AP7_ROT_RADS);
        }
        $r = tan($r) / self::RES0_U_GNOMONIC;
        for ($i = 0; $i < $res; $i++) {
            $r *= self::SQRT7;
        }
        return [$face, $r * cos($theta), $r * sin($theta)];
    }

    /** @return array{0:int,1:int,2:int} */
    private static function hex2dToCoordIjk(float $x, float $y): array
    {
        $a1 = abs($x);
        $a2 = abs($y);
        $x2 = $a2 * self::RSIN60;
        $x1 = $a1 + $x2 / 2.0;
        $m1 = (int) $x1;
        $m2 = (int) $x2;
        $r1 = $x1 - $m1;
        $r2 = $x2 - $m2;
        if ($r1 < 0.5) {
            if ($r1 < 1.0 / 3.0) {
                $i = $m1;
                $j = $r2 < (1.0 + $r1) / 2.0 ? $m2 : $m2 + 1;
            } else {
                $j = $r2 < (1.0 - $r1) ? $m2 : $m2 + 1;
                $i = ((1.0 - $r1) <= $r2 && $r2 < (2.0 * $r1)) ? $m1 + 1 : $m1;
            }
        } else {
            if ($r1 < 2.0 / 3.0) {
                $j = $r2 < (1.0 - $r1) ? $m2 : $m2 + 1;
                $i = ((2.0 * $r1 - 1.0) < $r2 && $r2 < (1.0 - $r1)) ? $m1 : $m1 + 1;
            } else {
                $i = $m1 + 1;
                $j = $r2 < ($r1 / 2.0) ? $m2 : $m2 + 1;
            }
        }
        if ($x < 0.0) {
            if ($j % 2 === 0) {
                $axis = intdiv($j, 2);
                $i -= 2 * ($i - $axis);
            } else {
                $axis = intdiv($j + 1, 2);
                $i -= 2 * ($i - $axis) + 1;
            }
        }
        if ($y < 0.0) {
            $i -= intdiv(2 * $j + 1, 2);
            $j = -$j;
        }
        return self::normalize([$i, $j, 0]);
    }

    /** @param array{0:int,1:int,2:int} $ijk */
    private static function faceIjkToH3(int $face, array $ijk, int $res): int
    {
        $h = self::H3_INIT | (1 << 59) | ($res << 52);
        if ($res === 0) {
            if ($ijk[0] > 2 || $ijk[1] > 2 || $ijk[2] > 2) {
                return 0;
            }
            return $h | (H3Tables::FACE_IJK_BASE_CELLS[$face][$ijk[0] * 9 + $ijk[1] * 3 + $ijk[2]][0] << 45);
        }
        for ($r = $res - 1; $r >= 0; $r--) {
            $last = $ijk;
            if (($r + 1) % 2 === 1) {
                $ijk = self::upAp7($ijk);
                $center = self::downAp7($ijk);
            } else {
                $ijk = self::upAp7r($ijk);
                $center = self::downAp7r($ijk);
            }
            $diff = self::normalize([$last[0] - $center[0], $last[1] - $center[1], $last[2] - $center[2]]);
            $h = self::setDigit($h, $r + 1, self::unitIjkToDigit($diff));
        }
        if ($ijk[0] > 2 || $ijk[1] > 2 || $ijk[2] > 2) {
            return 0;
        }
        [$baseCell, $numRots] = H3Tables::FACE_IJK_BASE_CELLS[$face][$ijk[0] * 9 + $ijk[1] * 3 + $ijk[2]];
        $h |= $baseCell << 45;
        if (H3Tables::BASE_CELL_DATA[$baseCell][4] === 1) {
            if (self::leadingNonZeroDigit($h) === self::K_AXES_DIGIT) {
                $cw = H3Tables::BASE_CELL_DATA[$baseCell][5] === $face || H3Tables::BASE_CELL_DATA[$baseCell][6] === $face;
                $h = $cw ? self::rotate60cw($h) : self::rotate60ccw($h);
            }
            for ($i = 0; $i < $numRots; $i++) {
                $h = self::rotatePent60ccw($h);
            }
        } else {
            for ($i = 0; $i < $numRots; $i++) {
                $h = self::rotate60ccw($h);
            }
        }
        return $h;
    }

    // ------------------------------------------------------------------ index → face ijk

    /** @return array{0:int,1:array{0:int,1:int,2:int}} [face, ijk] */
    private static function h3ToFaceIjk(int $h): array
    {
        $baseCell = self::getBaseCell($h);
        if ($baseCell >= 122) {
            throw new \InvalidArgumentException('Invalid H3 cell');
        }
        $data = H3Tables::BASE_CELL_DATA[$baseCell];
        $isPent = $data[4] === 1;
        if ($isPent && self::leadingNonZeroDigit($h) === self::IK_AXES_DIGIT) {
            $h = self::rotate60cw($h);
        }
        $face = $data[0];
        $ijk = [$data[1], $data[2], $data[3]];
        $res = self::getResolution($h);

        $possibleOverage = !(!$isPent && ($res === 0 || ($ijk[0] === 0 && $ijk[1] === 0 && $ijk[2] === 0)));
        for ($r = 1; $r <= $res; $r++) {
            $ijk = $r % 2 === 1 ? self::downAp7($ijk) : self::downAp7r($ijk);
            $ijk = self::neighbor($ijk, self::getDigit($h, $r));
        }
        if (!$possibleOverage) {
            return [$face, $ijk];
        }
        $orig = $ijk;
        $adjRes = $res;
        if ($res % 2 === 1) {
            $ijk = self::downAp7r($ijk);
            $adjRes++;
        }
        $pentLeading4 = $isPent && self::leadingNonZeroDigit($h) === self::I_AXES_DIGIT;
        [$overage, $face, $ijk] = self::adjustOverageClassII($face, $ijk, $adjRes, $pentLeading4, false);
        if ($overage !== self::NO_OVERAGE) {
            if ($isPent) {
                do {
                    [$overage, $face, $ijk] = self::adjustOverageClassII($face, $ijk, $adjRes, false, false);
                } while ($overage !== self::NO_OVERAGE);
            }
            if ($adjRes !== $res) {
                $ijk = self::upAp7r($ijk);
            }
        } elseif ($adjRes !== $res) {
            $ijk = $orig;
        }
        return [$face, $ijk];
    }

    /**
     * @param array{0:int,1:int,2:int} $ijk
     * @return array{0:int,1:int,2:array{0:int,1:int,2:int}} [overage, face, ijk]
     */
    private static function adjustOverageClassII(int $face, array $ijk, int $res, bool $pentLeading4, bool $substrate): array
    {
        $overage = self::NO_OVERAGE;
        $maxDim = self::MAX_DIM_BY_CII_RES[$res];
        if ($substrate) {
            $maxDim *= 3;
        }
        $sum = $ijk[0] + $ijk[1] + $ijk[2];
        if ($substrate && $sum === $maxDim) {
            $overage = self::FACE_EDGE;
        } elseif ($sum > $maxDim) {
            $overage = self::NEW_FACE;
            if ($ijk[2] > 0) {
                if ($ijk[1] > 0) {
                    $orient = H3Tables::FACE_NEIGHBORS[$face][self::JK];
                } else {
                    $orient = H3Tables::FACE_NEIGHBORS[$face][self::KI];
                    if ($pentLeading4) {
                        $tmp = self::rotate60cwIjk([$ijk[0] - $maxDim, $ijk[1], $ijk[2]]);
                        $ijk = [$tmp[0] + $maxDim, $tmp[1], $tmp[2]];
                    }
                }
            } else {
                $orient = H3Tables::FACE_NEIGHBORS[$face][self::IJ];
            }
            $face = $orient[0];
            for ($i = 0; $i < $orient[4]; $i++) {
                $ijk = self::rotate60ccwIjk($ijk);
            }
            $scale = self::UNIT_SCALE_BY_CII_RES[$res] * ($substrate ? 3 : 1);
            $ijk = self::normalize([$ijk[0] + $orient[1] * $scale, $ijk[1] + $orient[2] * $scale, $ijk[2] + $orient[3] * $scale]);
            if ($substrate && $ijk[0] + $ijk[1] + $ijk[2] === $maxDim) {
                $overage = self::FACE_EDGE;
            }
        }
        return [$overage, $face, $ijk];
    }

    // ------------------------------------------------------------------ boundaries

    /** @return list<array{0:float,1:float}> radians */
    private static function faceIjkToCellBoundary(int $centerFace, array $centerIjk, int $res): array
    {
        static $vertsCII = [[2, 1, 0], [1, 2, 0], [0, 2, 1], [0, 1, 2], [1, 0, 2], [2, 0, 1]];
        static $vertsCIII = [[5, 4, 0], [1, 5, 0], [0, 5, 4], [0, 1, 5], [4, 0, 5], [5, 0, 1]];
        [$adjRes, $verts] = self::cellVerts($centerIjk, $res, $res % 2 === 1 ? $vertsCIII : $vertsCII);
        $out = [];
        $lastFace = -1;
        $lastOverage = self::NO_OVERAGE;
        for ($vert = 0; $vert < 7; $vert++) {
            $v = $vert % 6;
            [$overage, $face, $ijk] = self::adjustOverageClassII($centerFace, $verts[$v], $adjRes, false, true);
            if ($res % 2 === 1 && $vert > 0 && $face !== $lastFace && $lastOverage !== self::FACE_EDGE) {
                $orig0 = self::ijkToHex2d($verts[($v + 5) % 6]);
                $orig1 = self::ijkToHex2d($verts[$v]);
                $face2 = $lastFace === $centerFace ? $face : $lastFace;
                [$edge0, $edge1] = self::faceEdge(self::adjacentFaceDir()[$centerFace][$face2] ?? -1, $adjRes);
                $inter = self::intersect($orig0, $orig1, $edge0, $edge1);
                $atVertex = self::almostEquals($orig0, $inter) || self::almostEquals($orig1, $inter);
                if (!$atVertex) {
                    $out[] = self::hex2dToGeo($inter[0], $inter[1], $centerFace, $adjRes, true);
                }
            }
            if ($vert < 6) {
                [$x, $y] = self::ijkToHex2d($ijk);
                $out[] = self::hex2dToGeo($x, $y, $face, $adjRes, true);
            }
            $lastFace = $face;
            $lastOverage = $overage;
        }
        return $out;
    }

    /** @return list<array{0:float,1:float}> radians */
    private static function faceIjkPentToCellBoundary(int $centerFace, array $centerIjk, int $res): array
    {
        static $vertsCII = [[2, 1, 0], [1, 2, 0], [0, 2, 1], [0, 1, 2], [1, 0, 2]];
        static $vertsCIII = [[5, 4, 0], [1, 5, 0], [0, 5, 4], [0, 1, 5], [4, 0, 5]];
        [$adjRes, $verts] = self::cellVerts($centerIjk, $res, $res % 2 === 1 ? $vertsCIII : $vertsCII);
        $out = [];
        $last = null;
        for ($vert = 0; $vert < 6; $vert++) {
            $v = $vert % 5;
            $face = $centerFace;
            $ijk = $verts[$v];
            do {
                [$overage, $face, $ijk] = self::adjustOverageClassII($face, $ijk, $adjRes, false, true);
            } while ($overage === self::NEW_FACE);
            if ($res % 2 === 1 && $vert > 0) {
                $orig0 = self::ijkToHex2d($last[1]);
                $dir = self::adjacentFaceDir()[$face][$last[0]];
                $orient = H3Tables::FACE_NEIGHBORS[$face][$dir];
                $tmpFace = $orient[0];
                $tmp = $ijk;
                for ($i = 0; $i < $orient[4]; $i++) {
                    $tmp = self::rotate60ccwIjk($tmp);
                }
                $scale = self::UNIT_SCALE_BY_CII_RES[$adjRes] * 3;
                $tmp = self::normalize([$tmp[0] + $orient[1] * $scale, $tmp[1] + $orient[2] * $scale, $tmp[2] + $orient[3] * $scale]);
                $orig1 = self::ijkToHex2d($tmp);
                [$edge0, $edge1] = self::faceEdge(self::adjacentFaceDir()[$tmpFace][$face], $adjRes);
                $inter = self::intersect($orig0, $orig1, $edge0, $edge1);
                $out[] = self::hex2dToGeo($inter[0], $inter[1], $tmpFace, $adjRes, true);
            }
            if ($vert < 5) {
                [$x, $y] = self::ijkToHex2d($ijk);
                $out[] = self::hex2dToGeo($x, $y, $face, $adjRes, true);
            }
            $last = [$face, $ijk];
        }
        return $out;
    }

    /** The cell's vertices on the aperture 3·3r(·7r) substrate grid. @return array{0:int,1:list<array{0:int,1:int,2:int}>} */
    private static function cellVerts(array $ijk, int $res, array $offsets): array
    {
        $ijk = self::downAp3r(self::downAp3($ijk));
        if ($res % 2 === 1) {
            $ijk = self::downAp7r($ijk);
            $res++;
        }
        $verts = [];
        foreach ($offsets as $o) {
            $verts[] = self::normalize([$ijk[0] + $o[0], $ijk[1] + $o[1], $ijk[2] + $o[2]]);
        }
        return [$res, $verts];
    }

    /** @return array{0:array{0:float,1:float},1:array{0:float,1:float}} */
    private static function faceEdge(int $dir, int $adjRes): array
    {
        $maxDim = (float) self::MAX_DIM_BY_CII_RES[$adjRes];
        $v0 = [3.0 * $maxDim, 0.0];
        $v1 = [-1.5 * $maxDim, 3.0 * self::SQRT3_2 * $maxDim];
        $v2 = [-1.5 * $maxDim, -3.0 * self::SQRT3_2 * $maxDim];
        return match ($dir) {
            self::IJ => [$v0, $v1],
            self::JK => [$v1, $v2],
            default => [$v2, $v0],
        };
    }

    private static function intersect(array $p0, array $p1, array $p2, array $p3): array
    {
        $s1 = [$p1[0] - $p0[0], $p1[1] - $p0[1]];
        $s2 = [$p3[0] - $p2[0], $p3[1] - $p2[1]];
        $t = ($s2[0] * ($p0[1] - $p2[1]) - $s2[1] * ($p0[0] - $p2[0])) / (-$s2[0] * $s1[1] + $s1[0] * $s2[1]);
        return [$p0[0] + $t * $s1[0], $p0[1] + $t * $s1[1]];
    }

    private static function almostEquals(array $a, array $b): bool
    {
        return abs($a[0] - $b[0]) < self::FLT_EPSILON && abs($a[1] - $b[1]) < self::FLT_EPSILON;
    }

    // ------------------------------------------------------------------ geometry

    /** @return array{0:float,1:float} [lat, lng] radians */
    private static function hex2dToGeo(float $x, float $y, int $face, int $res, bool $substrate): array
    {
        $r = sqrt($x * $x + $y * $y);
        $center = self::faceCenterGeo()[$face];
        if ($r < self::EPSILON) {
            return $center;
        }
        $theta = atan2($y, $x);
        for ($i = 0; $i < $res; $i++) {
            $r /= self::SQRT7;
        }
        if ($substrate) {
            $r /= 3.0;
            if ($res % 2 === 1) {
                $r /= self::SQRT7;
            }
        }
        $r = atan($r * self::RES0_U_GNOMONIC);
        if (!$substrate && $res % 2 === 1) {
            $theta = self::posAngle($theta + self::AP7_ROT_RADS);
        }
        $theta = self::posAngle(H3Tables::FACE_AXES_AZ_RADS_CII[$face][0] - $theta);
        return self::azDistance($center[0], $center[1], $theta, $r);
    }

    /** @return array{0:float,1:float} */
    private static function ijkToHex2d(array $ijk): array
    {
        $i = $ijk[0] - $ijk[2];
        $j = $ijk[1] - $ijk[2];
        return [$i - 0.5 * $j, $j * self::SQRT3_2];
    }

    private static function azimuth(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return atan2(
            cos($lat2) * sin($lng2 - $lng1),
            cos($lat1) * sin($lat2) - sin($lat1) * cos($lat2) * cos($lng2 - $lng1)
        );
    }

    /** @return array{0:float,1:float} */
    private static function azDistance(float $lat1, float $lng1, float $az, float $distance): array
    {
        if ($distance < self::EPSILON) {
            return [$lat1, $lng1];
        }
        $az = self::posAngle($az);
        if ($az < self::EPSILON || abs($az - M_PI) < self::EPSILON) {
            $lat = $az < self::EPSILON ? $lat1 + $distance : $lat1 - $distance;
            if (abs($lat - M_PI_2) < self::EPSILON) {
                return [M_PI_2, 0.0];
            }
            if (abs($lat + M_PI_2) < self::EPSILON) {
                return [-M_PI_2, 0.0];
            }
            return [$lat, self::constrainLng($lng1)];
        }
        $sinLat = max(-1.0, min(1.0, sin($lat1) * cos($distance) + cos($lat1) * sin($distance) * cos($az)));
        $lat = asin($sinLat);
        if (abs($lat - M_PI_2) < self::EPSILON) {
            return [M_PI_2, 0.0];
        }
        if (abs($lat + M_PI_2) < self::EPSILON) {
            return [-M_PI_2, 0.0];
        }
        $inv = 1.0 / cos($lat);
        $sinLng = max(-1.0, min(1.0, sin($az) * sin($distance) * $inv));
        $cosLng = max(-1.0, min(1.0, (cos($distance) - sin($lat1) * sin($lat)) / cos($lat1) * $inv));
        return [$lat, self::constrainLng($lng1 + atan2($sinLng, $cosLng))];
    }

    private static function posAngle(float $rads): float
    {
        $tmp = $rads < 0.0 ? $rads + 2 * M_PI : $rads;
        if ($rads >= 2 * M_PI) {
            $tmp -= 2 * M_PI;
        }
        return $tmp;
    }

    private static function constrainLng(float $lng): float
    {
        while ($lng > M_PI) {
            $lng -= 2 * M_PI;
        }
        while ($lng < -M_PI) {
            $lng += 2 * M_PI;
        }
        return $lng;
    }

    /** @return list<array{0:float,1:float}> */
    private static function faceCenterGeo(): array
    {
        if (self::$faceCenterGeo === null) {
            self::$faceCenterGeo = array_map(
                static fn (array $p): array => [asin($p[2]), atan2($p[1], $p[0])],
                H3Tables::FACE_CENTER_POINT
            );
        }
        return self::$faceCenterGeo;
    }

    /** @return array<int,array<int,int>> */
    private static function adjacentFaceDir(): array
    {
        if (self::$adjacentFaceDir === null) {
            $dir = [];
            foreach (H3Tables::FACE_NEIGHBORS as $f => $row) {
                foreach ($row as $q => $n) {
                    $dir[$f][$n[0]] = $q;
                }
            }
            self::$adjacentFaceDir = $dir;
        }
        return self::$adjacentFaceDir;
    }

    // ------------------------------------------------------------------ ijk arithmetic

    private static function normalize(array $c): array
    {
        [$i, $j, $k] = $c;
        if ($i < 0) {
            $j -= $i;
            $k -= $i;
            $i = 0;
        }
        if ($j < 0) {
            $i -= $j;
            $k -= $j;
            $j = 0;
        }
        if ($k < 0) {
            $i -= $k;
            $j -= $k;
            $k = 0;
        }
        $min = min($i, $j, $k);
        return $min > 0 ? [$i - $min, $j - $min, $k - $min] : [$i, $j, $k];
    }

    private static function upAp7(array $c): array
    {
        $i = $c[0] - $c[2];
        $j = $c[1] - $c[2];
        return self::normalize([(int) round((3 * $i - $j) / 7.0), (int) round(($i + 2 * $j) / 7.0), 0]);
    }

    private static function upAp7r(array $c): array
    {
        $i = $c[0] - $c[2];
        $j = $c[1] - $c[2];
        return self::normalize([(int) round((2 * $i + $j) / 7.0), (int) round((3 * $j - $i) / 7.0), 0]);
    }

    private static function combine(array $c, array $iv, array $jv, array $kv): array
    {
        return self::normalize([
            $iv[0] * $c[0] + $jv[0] * $c[1] + $kv[0] * $c[2],
            $iv[1] * $c[0] + $jv[1] * $c[1] + $kv[1] * $c[2],
            $iv[2] * $c[0] + $jv[2] * $c[1] + $kv[2] * $c[2],
        ]);
    }

    private static function downAp7(array $c): array
    {
        return self::combine($c, [3, 0, 1], [1, 3, 0], [0, 1, 3]);
    }

    private static function downAp7r(array $c): array
    {
        return self::combine($c, [3, 1, 0], [0, 3, 1], [1, 0, 3]);
    }

    private static function downAp3(array $c): array
    {
        return self::combine($c, [2, 0, 1], [1, 2, 0], [0, 1, 2]);
    }

    private static function downAp3r(array $c): array
    {
        return self::combine($c, [2, 1, 0], [0, 2, 1], [1, 0, 2]);
    }

    private static function rotate60ccwIjk(array $c): array
    {
        return self::combine($c, [1, 1, 0], [0, 1, 1], [1, 0, 1]);
    }

    private static function rotate60cwIjk(array $c): array
    {
        return self::combine($c, [1, 0, 1], [1, 1, 0], [0, 1, 1]);
    }

    private static function neighbor(array $c, int $digit): array
    {
        if ($digit > self::CENTER_DIGIT && $digit < self::INVALID_DIGIT) {
            $u = self::UNIT_VECS[$digit];
            return self::normalize([$c[0] + $u[0], $c[1] + $u[1], $c[2] + $u[2]]);
        }
        return $c;
    }

    private static function unitIjkToDigit(array $c): int
    {
        $c = self::normalize($c);
        foreach (self::UNIT_VECS as $digit => $u) {
            if ($u === $c) {
                return $digit;
            }
        }
        return self::INVALID_DIGIT;
    }

    // ------------------------------------------------------------------ index digits

    private static function getDigit(int $h, int $r): int
    {
        return ($h >> ((15 - $r) * 3)) & 7;
    }

    private static function setDigit(int $h, int $r, int $digit): int
    {
        $shift = (15 - $r) * 3;
        return ($h & ~(7 << $shift)) | ($digit << $shift);
    }

    private static function leadingNonZeroDigit(int $h): int
    {
        $res = self::getResolution($h);
        for ($r = 1; $r <= $res; $r++) {
            $d = self::getDigit($h, $r);
            if ($d !== 0) {
                return $d;
            }
        }
        return 0;
    }

    private static function rotateDigitCcw(int $d): int
    {
        return [0, 5, 3, 1, 6, 4, 2, 7][$d];
    }

    private static function rotateDigitCw(int $d): int
    {
        return [0, 3, 6, 2, 5, 1, 4, 7][$d];
    }

    private static function rotate60ccw(int $h): int
    {
        $res = self::getResolution($h);
        for ($r = 1; $r <= $res; $r++) {
            $h = self::setDigit($h, $r, self::rotateDigitCcw(self::getDigit($h, $r)));
        }
        return $h;
    }

    private static function rotate60cw(int $h): int
    {
        $res = self::getResolution($h);
        for ($r = 1; $r <= $res; $r++) {
            $h = self::setDigit($h, $r, self::rotateDigitCw(self::getDigit($h, $r)));
        }
        return $h;
    }

    private static function rotatePent60ccw(int $h): int
    {
        $found = false;
        $res = self::getResolution($h);
        for ($r = 1; $r <= $res; $r++) {
            $h = self::setDigit($h, $r, self::rotateDigitCcw(self::getDigit($h, $r)));
            if (!$found && self::getDigit($h, $r) !== 0) {
                $found = true;
                if (self::leadingNonZeroDigit($h) === self::K_AXES_DIGIT) {
                    $h = self::rotate60ccw($h);
                }
            }
        }
        return $h;
    }

    private static function hexToInt(string $s): int
    {
        $v = 0;
        foreach (str_split(strtolower($s)) as $ch) {
            $v = ($v << 4) | (int) hexdec($ch);
        }
        return $v;
    }
}
