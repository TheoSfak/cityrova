<?php

declare(strict_types=1);

namespace Cityrova\Support;

use InvalidArgumentException;

/**
 * Dependency-free QR Code generator (ISO/IEC 18004): byte mode, error correction level M,
 * versions 1–10 (up to 213 bytes – plenty for URLs). Renders to SVG.
 */
final class QrCode
{
    /** version => [ec codewords per block, [blocks, data codewords per block], ...] for level M */
    private const BLOCKS_M = [
        1 => [10, [[1, 16]]],
        2 => [16, [[1, 28]]],
        3 => [26, [[1, 44]]],
        4 => [18, [[2, 32]]],
        5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]],
        7 => [18, [[4, 31]]],
        8 => [22, [[2, 38], [2, 39]]],
        9 => [22, [[3, 36], [2, 37]]],
        10 => [26, [[4, 43], [1, 44]]],
    ];

    private const ALIGNMENT = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    private int $size;
    /** @var list<list<bool>> */
    private array $modules = [];
    /** @var list<list<bool>> */
    private array $isFunction = [];

    private function __construct(private readonly int $version)
    {
        $this->size = $version * 4 + 17;
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->isFunction = array_fill(0, $this->size, $row);
    }

    /** @return list<list<bool>> matrix [y][x], true = dark */
    public static function matrix(string $data, ?int $forceMask = null): array
    {
        $length = strlen($data);
        $version = null;
        foreach (self::BLOCKS_M as $v => [, $groups]) {
            $capacityBits = self::dataCodewords($groups) * 8;
            $needed = 4 + ($v < 10 ? 8 : 16) + $length * 8;
            if ($needed <= $capacityBits) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            throw new InvalidArgumentException('Data too long for QR versions 1-10');
        }
        $qr = new self($version);
        $qr->drawFunctionPatterns();
        $codewords = $qr->addEcAndInterleave($qr->encodeData($data));
        $qr->drawCodewords($codewords);

        $bestMask = $forceMask;
        if ($bestMask === null) {
            $bestPenalty = PHP_INT_MAX;
            for ($mask = 0; $mask < 8; $mask++) {
                $qr->applyMask($mask);
                $qr->drawFormatBits($mask);
                $penalty = $qr->penalty();
                if ($penalty < $bestPenalty) {
                    $bestPenalty = $penalty;
                    $bestMask = $mask;
                }
                $qr->applyMask($mask); // XOR again to undo
            }
        }
        $qr->applyMask($bestMask);
        $qr->drawFormatBits($bestMask);
        return $qr->modules;
    }

    public static function svg(string $data, string $dark = '#14324A', int $quietZone = 4, string $title = 'QR code'): string
    {
        $matrix = self::matrix($data);
        $size = count($matrix);
        $total = $size + 2 * $quietZone;
        $path = '';
        foreach ($matrix as $y => $row) {
            $x = 0;
            while ($x < $size) {
                if (!$row[$x]) {
                    $x++;
                    continue;
                }
                $start = $x;
                while ($x < $size && $row[$x]) {
                    $x++;
                }
                $path .= 'M' . ($start + $quietZone) . ' ' . ($y + $quietZone) . 'h' . ($x - $start) . 'v1h-' . ($x - $start) . 'z';
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" shape-rendering="crispEdges" role="img">'
            . '<title>' . htmlspecialchars($title, ENT_QUOTES) . '</title>'
            . '<rect width="' . $total . '" height="' . $total . '" fill="#fff"/>'
            . '<path d="' . $path . '" fill="' . htmlspecialchars($dark, ENT_QUOTES) . '"/></svg>';
    }

    private static function dataCodewords(array $groups): int
    {
        $n = 0;
        foreach ($groups as [$blocks, $count]) {
            $n += $blocks * $count;
        }
        return $n;
    }

    // ------------------------------------------------------------------ encoding

    /** @return list<int> data codewords (with mode, count, terminator, padding) */
    private function encodeData(string $data): array
    {
        [, $groups] = self::BLOCKS_M[$this->version];
        $capacity = self::dataCodewords($groups);
        $bits = [];
        $append = static function (int $value, int $length) use (&$bits): void {
            for ($i = $length - 1; $i >= 0; $i--) {
                $bits[] = ($value >> $i) & 1;
            }
        };
        $append(0b0100, 4);
        $append(strlen($data), $this->version < 10 ? 8 : 16);
        foreach (str_split($data) as $char) {
            $append(ord($char), 8);
        }
        $append(0, min(4, $capacity * 8 - count($bits)));
        $append(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $capacity * 8; $pad ^= 0xEC ^ 0x11) {
            $append($pad, 8);
        }
        $bytes = [];
        foreach (array_chunk($bits, 8) as $chunk) {
            $bytes[] = (int) bindec(implode('', $chunk));
        }
        return $bytes;
    }

    /** @param list<int> $data @return list<int> */
    private function addEcAndInterleave(array $data): array
    {
        [$ecLen, $groups] = self::BLOCKS_M[$this->version];
        $divisor = self::rsDivisor($ecLen);
        $blocks = [];
        $offset = 0;
        foreach ($groups as [$count, $len]) {
            for ($b = 0; $b < $count; $b++) {
                $chunk = array_slice($data, $offset, $len);
                $offset += $len;
                $blocks[] = ['data' => $chunk, 'ec' => self::rsRemainder($chunk, $divisor)];
            }
        }
        $result = [];
        $maxLen = max(array_map(static fn (array $b): int => count($b['data']), $blocks));
        for ($i = 0; $i < $maxLen; $i++) {
            foreach ($blocks as $block) {
                if ($i < count($block['data'])) {
                    $result[] = $block['data'][$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($blocks as $block) {
                $result[] = $block['ec'][$i];
            }
        }
        return $result;
    }

    private static function gfMultiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z & 0xFF;
    }

    /** @return list<int> */
    private static function rsDivisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::gfMultiply($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::gfMultiply($root, 0x02);
        }
        return $result;
    }

    /** @return list<int> */
    private static function rsRemainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coef) {
                $result[$i] ^= self::gfMultiply($coef, $factor);
            }
        }
        return $result;
    }

    // ------------------------------------------------------------------ drawing

    private function setFunction(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->setFunction(6, $i, $i % 2 === 0);
            $this->setFunction($i, 6, $i % 2 === 0);
        }
        $this->drawFinder(3, 3);
        $this->drawFinder($this->size - 4, 3);
        $this->drawFinder(3, $this->size - 4);

        $positions = self::ALIGNMENT[$this->version];
        $n = count($positions);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->setFunction($positions[$i] + $dx, $positions[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormatBits(0); // reserve format areas; redrawn after masking
        $this->drawVersion();
    }

    private function drawFinder(int $cx, int $cy): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx;
                $y = $cy + $dy;
                if ($x < 0 || $y < 0 || $x >= $this->size || $y >= $this->size) {
                    continue;
                }
                $dist = max(abs($dx), abs($dy));
                $this->setFunction($x, $y, $dist !== 2 && $dist !== 4);
            }
        }
    }

    private function drawFormatBits(int $mask): void
    {
        $data = (0b00 << 3) | $mask; // level M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $this->setFunction(8, $i, $bit($i));
        }
        $this->setFunction(8, 7, $bit(6));
        $this->setFunction(8, 8, $bit(7));
        $this->setFunction(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFunction(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->setFunction($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFunction(8, $this->size - 15 + $i, $bit($i));
        }
        $this->setFunction(8, $this->size - 8, true); // dark module
    }

    private function drawVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = ($this->version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            $a = $this->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->setFunction($a, $b, $dark);
            $this->setFunction($b, $a, $dark);
        }
    }

    /** @param list<int> $codewords */
    private function drawCodewords(array $codewords): void
    {
        $i = 0;
        $totalBits = count($codewords) * 8;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $this->size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vert : $vert;
                    if (!$this->isFunction[$y][$x] && $i < $totalBits) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->isFunction[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => ((($x * $y) % 2) + (($x * $y) % 3)) % 2 === 0,
                    7 => ((($x + $y) % 2) + (($x * $y) % 3)) % 2 === 0,
                };
                if ($invert) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /** Simplified penalty (rules 1, 2 and 4 of the spec); any mask decodes, this just picks a clean one. */
    private function penalty(): int
    {
        $penalty = 0;
        $size = $this->size;
        $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            $runRow = 1;
            $runCol = 1;
            for ($x = 0; $x < $size; $x++) {
                $dark += $this->modules[$y][$x] ? 1 : 0;
                if ($x > 0) {
                    if ($this->modules[$y][$x] === $this->modules[$y][$x - 1]) {
                        $runRow++;
                        if ($runRow === 5) {
                            $penalty += 3;
                        } elseif ($runRow > 5) {
                            $penalty++;
                        }
                    } else {
                        $runRow = 1;
                    }
                    if ($this->modules[$x][$y] === $this->modules[$x - 1][$y]) {
                        $runCol++;
                        if ($runCol === 5) {
                            $penalty += 3;
                        } elseif ($runCol > 5) {
                            $penalty++;
                        }
                    } else {
                        $runCol = 1;
                    }
                }
                if ($x < $size - 1 && $y < $size - 1) {
                    $c = $this->modules[$y][$x];
                    if ($c === $this->modules[$y][$x + 1] && $c === $this->modules[$y + 1][$x] && $c === $this->modules[$y + 1][$x + 1]) {
                        $penalty += 3;
                    }
                }
            }
        }
        $total = $size * $size;
        $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        return $penalty + max(0, $k) * 10;
    }
}
