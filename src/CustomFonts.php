<?php

namespace Klxm\Fonts;

use Redaxo\Core\Filesystem\Dir;
use Redaxo\Core\Filesystem\File;
use Redaxo\Core\Translation\I18n;
use ZipArchive;

use function array_slice;
use function count;
use function in_array;
use function strlen;

use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;
use const PREG_SET_ORDER;

/**
 * Own fonts (e.g. a licensed corporate typeface): files woff2, woff, ttf, otf – single, several or as a ZIP (webfont
 * kit). A CSS file is optional: without one, weight, style and variable axis come from the files (FontFile), with one
 * its @font-face rules decide. Every file must pass the web check (FontFile::inspect). The font.css is always written
 * by this class – uploaded CSS is only read, never delivered.
 *
 * Stored like catalog fonts under assets/fonts/{id}/ with 'source' => 'custom': never replaced by sync/ensure, never
 * removed by clean() – only by remove().
 */
final class CustomFonts
{
    public const string SOURCE = 'custom';

    private const int MAX_FILE = 10 * 1024 * 1024;
    private const int MAX_TOTAL = 40 * 1024 * 1024;
    private const int MAX_FILES = 80;

    /**
     * Add (or replace) an own font.
     *
     * @param array<string, string> $files [original file name => path] (uploads, console)
     * @return array{ok: bool, message: string, warnings: list<string>, font?: array<string, mixed>}
     */
    public static function add(array $files, string $family = '', string $category = 'sans-serif', string $license = '', string $by = ''): array
    {
        /** @param list<string> $warnings */
        $fail = static fn (string $msg, array $warnings = []): array => ['ok' => false, 'message' => $msg, 'warnings' => array_values($warnings)];

        // 1. collect: fonts, CSS, license texts (also from ZIP archives)
        $items = [];
        $total = 0;
        foreach ($files as $name => $path) {
            $size = is_file($path) ? (int) filesize($path) : 0;
            if ($size < 1 || $size > self::MAX_TOTAL) {
                continue;
            }
            if ('zip' === strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
                $zip = self::unzip($path);
                if (null === $zip) {
                    return $fail(I18n::rawMsg('fonts_custom_zip_failed'));
                }
                $items = [...$items, ...$zip];
                continue;
            }
            $items[] = [basename($name), (string) File::get($path)];
        }
        $fonts = [];
        $css = '';
        $licTexts = [];
        $ignored = [];
        $warnings = [];
        foreach ($items as [$name, $bin]) {
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $total += strlen($bin);
            if ($total > self::MAX_TOTAL) {
                return $fail(I18n::rawMsg('fonts_too_large', (string) (self::MAX_TOTAL / 1048576)));
            }
            if ('css' === $ext) {
                $css .= $bin . "\n";
            } elseif (in_array($ext, ['txt', 'md'], true) || preg_match('~^(licen[cs]e|ofl|lizenz|eula)~i', $name)) {
                $licTexts[] = trim((string) mb_convert_encoding($bin, 'UTF-8', 'UTF-8, Windows-1252'));
            } elseif (isset(FontFile::PRIORITY[$ext])) {
                if (strlen($bin) > self::MAX_FILE) {
                    return $fail(I18n::rawMsg('fonts_custom_file_large', $name, (string) (self::MAX_FILE / 1048576)));
                }
                $info = FontFile::inspect($bin, $name);
                if (null === $info) {
                    return $fail(I18n::rawMsg('fonts_custom_bad_file', $name));
                }
                if ([] !== $info['errors']) {
                    return $fail(I18n::rawMsg('fonts_custom_unfit', $name, implode(' ', array_map(static fn (array $e): string => I18n::rawMsg($e[0], ...$e[1]), $info['errors']))));
                }
                foreach ($info['warnings'] as [$key, $params]) {
                    $warnings[$key . implode('|', $params)] ??= I18n::rawMsg($key, ...$params);
                }
                $fonts[] = ['name' => $name, 'bin' => $bin, 'info' => $info];
            } elseif ('' !== $name && !in_array($ext, ['html', 'htm', 'json', 'scss', 'less', 'js'], true)) {
                $ignored[] = $name;
            }
        }
        if ([] === $fonts) {
            return $fail(I18n::rawMsg('fonts_custom_no_files'));
        }
        if (count($fonts) > self::MAX_FILES) {
            return $fail(I18n::rawMsg('fonts_too_many'));
        }
        if ([] !== $ignored) {
            $warnings[] = I18n::rawMsg('fonts_custom_ignored', implode(', ', array_slice($ignored, 0, 10)));
        }
        $warnings = array_values($warnings);

        // 2. faces: CSS first, otherwise from the files
        $rules = self::parseCss($css);
        $family = Fonts::cleanFamily('' !== trim($family) ? $family : (string) ($rules['family'] ?? $fonts[0]['info']['family']));
        if ('' === $family) {
            return $fail(I18n::rawMsg('fonts_custom_no_family'), $warnings);
        }
        $id = Fonts::resolveId($family, true);
        if (null === $id) {
            return $fail(I18n::rawMsg('fonts_invalid'), $warnings);
        }
        $existing = Fonts::meta($id);
        if (null !== $existing && self::SOURCE !== ($existing['source'] ?? '')) {
            return $fail(I18n::rawMsg('fonts_custom_taken', $id), $warnings);
        }
        if (!in_array($category, Fonts::CATEGORIES, true)) {
            $category = 'sans-serif';
        }

        $faces = [];
        $used = [];
        foreach ($fonts as $f) {
            $info = $f['info'];
            $rule = $rules['files'][strtolower($f['name'])] ?? null;
            $style = $rule['style'] ?? $info['style'];
            $weight = $rule['weight'] ?? ($info['variable'] ? $info['min'] . ' ' . $info['max'] : (string) $info['weight']);
            $file = self::fileName($f['name'], $info['format'], $used);
            $faces[$style . '|' . $weight][] = ['file' => $file, 'format' => $info['format'], 'bytes' => strlen($f['bin']), 'bin' => $f['bin']];
        }
        ksort($faces);

        // 3. write: files, LICENSE.txt, font.css – then swap in
        $tmp = Fonts::dir('.tmp-' . $id . '-' . bin2hex(random_bytes(4)));
        Dir::create($tmp);
        $metaFiles = [];
        $pageBytes = 0;
        $weights = [];
        $styles = [];
        $range = null;
        $cssOut = '';
        foreach ($faces as $key => $list) {
            [$style, $weight] = explode('|', $key, 2);
            usort($list, static fn (array $a, array $b): int => FontFile::PRIORITY[$a['format']] <=> FontFile::PRIORITY[$b['format']]);
            $src = [];
            foreach ($list as $x) {
                File::put("$tmp/{$x['file']}", $x['bin']);
                $metaFiles[] = ['file' => $x['file'], 'bytes' => $x['bytes'], 'format' => $x['format'], 'style' => $style, 'weight' => $weight];
                $src[] = 'url(' . $x['file'] . ') format("' . FontFile::FORMATS[$x['format']] . '")';
            }
            $pageBytes += $list[0]['bytes'];
            $styles[$style] = true;
            if (str_contains($weight, ' ')) {
                [$a, $b] = array_map(intval(...), explode(' ', $weight, 2));
                $range = null === $range ? [$a, $b] : [min($range[0], $a), max($range[1], $b)];
            } else {
                $weights[(int) $weight] = true;
            }
            $cssOut .= '@font-face{font-family:"' . $family . '";font-style:' . $style . ';font-weight:' . $weight . ';font-display:swap;src:' . implode(',', $src) . "}\n";
        }
        $copyright = '';
        foreach ($fonts as $f) {
            if ('' !== $f['info']['copyright']) {
                $copyright = $f['info']['copyright'];
                break;
            }
        }
        $license = trim(str_replace("\r\n", "\n", $license));
        $licText = implode("\n\n", array_filter([$license, ...$licTexts]));
        $licName = '' !== $license ? mb_substr(strtok($license, "\n") ?: '', 0, 120) : I18n::rawMsg('fonts_custom_license_name');
        File::put("$tmp/LICENSE.txt", '' !== $licText ? $licText . "\n" : I18n::rawMsg('fonts_custom_no_license', $by ?: '–', date('Y-m-d')) . "\n"
            . ('' !== $copyright ? "\n" . $copyright . "\n" : ''));
        File::put("$tmp/font.css", "/* {$family} – own font, see LICENSE.txt. Self-hosted (klxm/fonts). */\n" . $cssOut);

        ksort($weights);
        $meta = ['id' => $id, 'family' => $family, 'category' => $category, 'license' => self::SOURCE, 'license_name' => $licName,
            'copyright' => $copyright, 'source' => self::SOURCE, 'version' => '',
            'variable' => null !== $range, 'axes' => null !== $range ? ['wght' => ['min' => (float) $range[0], 'max' => (float) $range[1], 'default' => 400.0]] : [],
            'weights' => array_keys($weights), 'styles' => array_values(array_intersect(['normal', 'italic', 'oblique'], array_keys($styles))),
            'subsets' => [], 'files' => $metaFiles, 'bytes' => array_sum(array_column($metaFiles, 'bytes')), 'page_bytes' => $pageBytes,
            'installed_at' => date('c'), 'by' => $by, 'axis' => [], 'requested' => null];
        if (!Fonts::store($id, $tmp, $meta)) {
            return $fail(I18n::rawMsg('fonts_write_failed'), $warnings);
        }

        return ['ok' => true, 'message' => I18n::rawMsg('fonts_custom_added', $family, I18n::rawMsg('fonts_custom_faces', (string) count($faces)), Fonts::size($meta['bytes'])),
            'warnings' => $warnings, 'font' => $meta];
    }

    /** Is the installed font an own one? */
    public static function is(string $id): bool
    {
        return self::SOURCE === (Fonts::meta($id)['source'] ?? '');
    }

    /**
     * Entries of a ZIP archive that may matter (fonts, CSS, license texts) – null: not readable.
     *
     * @return list<array{string, string}>|null
     */
    private static function unzip(string $path): ?array
    {
        if (!class_exists(ZipArchive::class)) {
            return null;
        }
        $zip = new ZipArchive();
        if (true !== $zip->open($path, ZipArchive::RDONLY)) {
            return null;
        }
        $out = [];
        $total = 0;
        for ($i = 0; $i < min($zip->numFiles, 500); ++$i) {
            $st = $zip->statIndex($i);
            $name = basename((string) ($st['name'] ?? ''));
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (false === $st || str_ends_with((string) $st['name'], '/') || str_starts_with($name, '.') || str_contains((string) $st['name'], '__MACOSX')
                || !(isset(FontFile::PRIORITY[$ext]) || in_array($ext, ['css', 'txt', 'md'], true) || preg_match('~^(licen[cs]e|ofl|lizenz|eula)~i', $name))) {
                continue;
            }
            // sizes from the directory first (no zip bombs)
            $total += (int) $st['size'];
            if ((int) $st['size'] > self::MAX_FILE || $total > self::MAX_TOTAL) {
                $zip->close();

                return null;
            }
            $bin = $zip->getFromIndex($i);
            if (false !== $bin) {
                $out[] = [$name, $bin];
            }
        }
        $zip->close();

        return $out;
    }

    /**
     * @font-face rules of an uploaded CSS: family and [file name => [weight, style]].
     *
     * @return array{family?: string, files: array<string, array{weight: string, style: string}>}
     */
    public static function parseCss(string $css): array
    {
        $out = ['files' => []];
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        preg_match_all('~@font-face\s*\{([^}]*)\}~i', $css, $blocks, PREG_SET_ORDER);
        foreach ($blocks as [, $body]) {
            if (!isset($out['family']) && preg_match('~font-family\s*:\s*["\']?([^;"\']+)~i', $body, $m)) {
                $out['family'] = trim($m[1]);
            }
            $weight = '400';
            if (preg_match('~font-weight\s*:\s*([^;]+)~i', $body, $m)) {
                $w = strtolower(trim($m[1]));
                $weight = match (true) {
                    'normal' === $w => '400',
                    'bold' === $w => '700',
                    (bool) preg_match('~^([1-9]\d{0,2}|1000)\s+([1-9]\d{0,2}|1000)$~', $w, $r) => $r[1] . ' ' . $r[2],
                    (bool) preg_match('~^([1-9]\d{0,2}|1000)$~', $w) => $w,
                    default => '400',
                };
            }
            $style = preg_match('~font-style\s*:\s*(italic|oblique)~i', $body) ? 'italic' : 'normal';
            preg_match_all('~url\(\s*["\']?([^"\')]+)["\']?\s*\)~i', $body, $urls);
            foreach ($urls[1] as $u) {
                $out['files'][strtolower(basename((string) preg_replace('~[?#].*$~', '', $u)))] = ['weight' => $weight, 'style' => $style];
            }
        }

        return $out;
    }

    /**
     * Safe, unique file name: lower case, letters, digits, dot, hyphen; extension of the real format.
     *
     * @param array<string, true> $used
     */
    private static function fileName(string $name, string $ext, array &$used): string
    {
        // extension from the detected format (magic bytes), not from the uploaded name
        $base = trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower(pathinfo($name, PATHINFO_FILENAME))), '-') ?: 'font';
        $base = substr($base, 0, 80);
        $file = "$base.$ext";
        for ($i = 2; isset($used[$file]) || in_array($file, ['font.css', 'license.txt'], true); ++$i) {
            $file = "$base-$i.$ext";
        }
        $used[$file] = true;

        return $file;
    }
}
