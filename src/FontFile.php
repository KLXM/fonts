<?php

namespace Klxm\Fonts;

use function in_array;
use function strlen;

/**
 * Reads what a font file is: format (magic bytes), family, weight, style, variable weight axis and copyright from the
 * tables OS/2, name and fvar (ttf, otf, woff). woff2 is compressed with Brotli – there the file name decides
 * ("Corporate-BoldItalic.woff2", "Brand[wght].woff2").
 *
 * check() decides whether a file is fit for the web: intact container, required tables and outlines, Unicode cmap,
 * embedding allowed (OS/2 fsType), sensible size.
 *
 * @internal
 */
final class FontFile
{
    public const array FORMATS = ['woff2' => 'woff2', 'woff' => 'woff', 'ttf' => 'truetype', 'otf' => 'opentype'];

    /** woff2 first: the browser takes the first format it knows */
    public const array PRIORITY = ['woff2' => 0, 'woff' => 1, 'ttf' => 2, 'otf' => 3];

    private const int MAX_TABLE = 4 * 1024 * 1024;

    /** Format by magic bytes – null: no font */
    public static function format(string $bin): ?string
    {
        return match (substr($bin, 0, 4)) {
            'wOF2' => 'woff2',
            'wOFF' => 'woff',
            "\x00\x01\x00\x00", 'true' => 'ttf',
            'OTTO' => 'otf',
            default => null,
        };
    }

    /**
     * errors: not fit for the web (rejected), warnings: usable, but worth a look. Messages are lang keys with params.
     *
     * @return array{format: string, family: string, copyright: string, weight: int, style: string, variable: bool, min: int, max: int, errors: list<array{string, list<string>}>, warnings: list<array{string, list<string>}>}|null
     */
    public static function inspect(string $bin, string $name): ?array
    {
        $format = self::format($bin);
        if (null === $format) {
            return null;
        }
        $tables = 'woff2' === $format ? [] : self::tables($bin, 'woff' === $format);
        $out = ['format' => $format, 'family' => '', 'copyright' => '', 'weight' => 0, 'style' => '', 'variable' => false, 'min' => 0, 'max' => 0,
            'errors' => [], 'warnings' => []];
        self::check($bin, $format, $tables, $out['errors'], $out['warnings']);

        $os2 = self::table($bin, $tables, 'OS/2');
        if (null !== $os2 && strlen($os2) >= 64) {
            $w = self::u16($os2, 4);
            $out['weight'] = $w >= 1 && $w <= 1000 ? $w : 0;
            $sel = self::u16($os2, 62);
            $out['style'] = ($sel & 0x1) || ($sel & 0x200) ? 'italic' : 'normal';
            // fsType: bits 0–3 embedding licence (2 = restricted: no embedding at all), bit 9 bitmap only
            $fsType = self::u16($os2, 8);
            if (0x2 === ($fsType & 0xF)) {
                $out['errors'][] = ['fonts_check_restricted', []];
            }
            if ($fsType & 0x200) {
                $out['errors'][] = ['fonts_check_bitmap', []];
            }
        } elseif ('woff2' !== $format) {
            $out['warnings'][] = ['fonts_check_no_os2', []];
        }
        $nameTable = self::table($bin, $tables, 'name');
        if (null !== $nameTable) {
            $names = self::names($nameTable);
            $out['family'] = $names[16] ?? $names[1] ?? '';
            $out['copyright'] = $names[0] ?? '';
        }
        $fvar = self::table($bin, $tables, 'fvar');
        if (null !== $fvar && null !== ($wght = self::wghtAxis($fvar))) {
            $out['variable'] = true;
            [$out['min'], $out['max']] = $wght;
        }

        // file name: for woff2 and when the tables don't say
        $hint = self::fromName($name);
        if (0 === $out['weight'] || $out['variable']) {
            $out['weight'] = $out['variable'] ? 400 : $hint['weight'];
        }
        if ('' === $out['style'] || ('normal' === $out['style'] && 'italic' === $hint['style'])) {
            $out['style'] = $hint['style'];
        }
        if (!$out['variable'] && $hint['variable']) {
            $out['variable'] = true;
            [$out['min'], $out['max']] = [100, 900];
        }

        return $out;
    }

    /**
     * Container, tables and size.
     *
     * @param array<string, array{int, int, int}> $tables
     * @param list<array{string, list<string>}> $errors
     * @param list<array{string, list<string>}> $warnings
     */
    private static function check(string $bin, string $format, array $tables, array &$errors, array &$warnings): void
    {
        $len = strlen($bin);
        if ('woff2' === $format || 'woff' === $format) {
            // header: total length at offset 8, number of tables at 12
            if ($len < 48 || self::u32($bin, 8) !== $len || 0 === self::u16($bin, 12)) {
                $errors[] = ['fonts_check_broken', []];

                return;
            }
        }
        if ('woff2' === $format) {
            // tables are Brotli-compressed: embedding bits can't be read here
            $warnings[] = ['fonts_check_woff2', []];
        } else {
            $missing = array_values(array_diff(['cmap', 'head', 'hhea', 'hmtx', 'maxp', 'name'], array_keys($tables)));
            if (!isset($tables['glyf']) && !isset($tables['CFF ']) && !isset($tables['CFF2'])) {
                $missing[] = 'glyf/CFF';
            }
            if ([] !== $missing) {
                $errors[] = ['fonts_check_tables', [implode(', ', $missing)]];

                return;
            }
            $head = self::table($bin, $tables, 'head');
            if (null === $head || 0x5F0F3CF5 !== self::u32($head, 12)) {
                $errors[] = ['fonts_check_broken', []];

                return;
            }
            $cmap = self::table($bin, $tables, 'cmap');
            if (null === $cmap || !self::unicodeCmap($cmap)) {
                $errors[] = ['fonts_check_cmap', []];
            }
            if ('woff' !== $format) {
                $warnings[] = ['fonts_check_uncompressed', [strtoupper($format)]];
            }
        }
        if ($len > 1024 * 1024) {
            $warnings[] = ['fonts_check_large', [(string) round($len / 1048576, 1)]];
        }
    }

    /** cmap with a Unicode subtable (platform 0, or Windows 3/1 resp. 3/10) – symbol fonts (3/0) have none */
    private static function unicodeCmap(string $t): bool
    {
        $n = self::u16($t, 2);
        for ($i = 0, $p = 4; $i < min($n, 64) && $p + 8 <= strlen($t); ++$i, $p += 8) {
            $platform = self::u16($t, $p);
            $enc = self::u16($t, $p + 2);
            if (0 === $platform || (3 === $platform && in_array($enc, [1, 10], true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Weight, style and variable from a file name: "Brand-SemiBoldItalic", "brand_700i", "Brand[wght]", "Brand-VF".
     *
     * @return array{weight: int, style: string, variable: bool}
     */
    public static function fromName(string $name): array
    {
        $base = strtolower((string) preg_replace('~\.[a-z0-9]+$~i', '', basename($name)));
        $flat = (string) preg_replace('~[^a-z0-9\[\]]+~', '', $base);
        $weight = match (true) {
            (bool) preg_match('~(extra|ultra)light~', $flat) => 200,
            (bool) preg_match('~(semi|demi)bold~', $flat) => 600,
            (bool) preg_match('~(extra|ultra)bold~', $flat) => 800,
            (bool) preg_match('~(thin|hairline)~', $flat) => 100,
            (bool) preg_match('~light~', $flat) => 300,
            (bool) preg_match('~medium~', $flat) => 500,
            (bool) preg_match('~(black|heavy)~', $flat) => 900,
            (bool) preg_match('~bold~', $flat) => 700,
            (bool) preg_match('~(?:^|[^0-9])([1-9]00)(?:i|italic)?(?:[^0-9]|$)~', $base, $m) => (int) $m[1],
            default => 400,
        };

        return [
            'weight' => $weight,
            'style' => preg_match('~(italic|oblique|kursiv)~', $flat) || preg_match('~[1-9]00i(?:[^a-z]|$)~', $base) ? 'italic' : 'normal',
            'variable' => (bool) preg_match('~(\[wght|variable|(?:^|[^a-z])vf(?:[^a-z]|$))~', $base),
        ];
    }

    /**
     * Table directory: [tag => [offset, length, compressed length]].
     *
     * @return array<string, array{int, int, int}>
     */
    private static function tables(string $bin, bool $woff): array
    {
        $len = strlen($bin);
        $n = $woff ? ($len >= 44 ? self::u16($bin, 12) : 0) : ($len >= 12 ? self::u16($bin, 4) : 0);
        $pos = $woff ? 44 : 12;
        $size = $woff ? 20 : 16;
        $out = [];
        for ($i = 0; $i < min($n, 100) && $pos + $size <= $len; ++$i, $pos += $size) {
            $tag = substr($bin, $pos, 4);
            if ($woff) {
                $out[$tag] = [self::u32($bin, $pos + 4), self::u32($bin, $pos + 12), self::u32($bin, $pos + 8)];
            } else {
                $len32 = self::u32($bin, $pos + 12);
                $out[$tag] = [self::u32($bin, $pos + 8), $len32, $len32];
            }
        }

        return $out;
    }

    /** @param array<string, array{int, int, int}> $tables */
    private static function table(string $bin, array $tables, string $tag): ?string
    {
        if (!isset($tables[$tag])) {
            return null;
        }
        [$off, $len, $comp] = $tables[$tag];
        if ($len > self::MAX_TABLE || $comp > self::MAX_TABLE || $off + $comp > strlen($bin)) {
            return null;
        }
        $data = substr($bin, $off, $comp);
        if ($comp < $len) {
            // woff: zlib stream
            $data = @gzuncompress($data, $len);
            if (false === $data) {
                return null;
            }
        }

        return $data;
    }

    /** @return array<int, string> [nameID => text] (Windows Unicode first, then Mac Roman) */
    private static function names(string $t): array
    {
        if (strlen($t) < 6) {
            return [];
        }
        $count = self::u16($t, 2);
        $base = self::u16($t, 4);
        $win = [];
        $mac = [];
        for ($i = 0, $pos = 6; $i < min($count, 500) && $pos + 12 <= strlen($t); ++$i, $pos += 12) {
            $platform = self::u16($t, $pos);
            $id = self::u16($t, $pos + 6);
            if (!in_array($id, [0, 1, 16], true)) {
                continue;
            }
            $raw = substr($t, $base + self::u16($t, $pos + 10), self::u16($t, $pos + 8));
            if (3 === $platform || 0 === $platform) {
                $win[$id] ??= (string) mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE');
            } elseif (1 === $platform) {
                $mac[$id] ??= (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
            }
        }
        $out = [];
        foreach ($win + $mac as $id => $text) {
            $text = trim((string) preg_replace('~[\x00-\x1F\x7F]+~u', ' ', $text));
            if ('' !== $text && mb_check_encoding($text, 'UTF-8')) {
                $out[$id] = mb_substr($text, 0, 300);
            }
        }

        return $out;
    }

    /** @return array{int, int}|null [min, max] of the axis wght */
    private static function wghtAxis(string $t): ?array
    {
        if (strlen($t) < 16) {
            return null;
        }
        $off = self::u16($t, 4);
        $count = self::u16($t, 8);
        $size = self::u16($t, 10);
        for ($i = 0; $i < min($count, 64); ++$i) {
            $p = $off + $i * $size;
            if ($p + 16 > strlen($t)) {
                break;
            }
            if ('wght' === substr($t, $p, 4)) {
                $min = (int) round(self::fixed($t, $p + 4));
                $max = (int) round(self::fixed($t, $p + 12));

                return $min >= 1 && $max <= 1000 && $min < $max ? [$min, $max] : null;
            }
        }

        return null;
    }

    private static function u16(string $s, int $o): int
    {
        return $o + 2 <= strlen($s) ? (int) (unpack('n', $s, $o) ?: [1 => 0])[1] : 0;
    }

    private static function u32(string $s, int $o): int
    {
        return $o + 4 <= strlen($s) ? (int) (unpack('N', $s, $o) ?: [1 => 0])[1] : 0;
    }

    /** 16.16 fixed (signed) */
    private static function fixed(string $s, int $o): float
    {
        $v = self::u32($s, $o);

        return ($v >= 0x80000000 ? $v - 0x100000000 : $v) / 65536;
    }
}
