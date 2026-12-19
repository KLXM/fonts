<?php

namespace Klxm\Fonts;

use FilesystemIterator;
use Klxm\Proxy\Proxy;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Redaxo\Core\Filesystem\Dir;
use Redaxo\Core\Filesystem\File;
use Redaxo\Core\Filesystem\Path;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Translation\I18n;
use SplFileInfo;
use Throwable;

use function array_slice;
use function count;
use function dirname;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

use const ARRAY_FILTER_USE_BOTH;
use const DIRECTORY_SEPARATOR;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PREG_SET_ORDER;

/**
 * Fonts from the Google Fonts collection, installed on demand and served by the website itself (from KLXM Studio,
 * Core\Fonts).
 *
 * Source: Fontsource API (api.fontsource.org, mirror of the Google Fonts catalog with metadata and license), files from
 * cdn.jsdelivr.net/fontsource; fallback Google Fonts CSS2 (fonts.googleapis.com → fonts.gstatic.com, woff2). Everything
 * runs on the server through the central proxy (klxm/proxy, server-only source {@see FontsProxySource}) – browsers of
 * editors and visitors never contact Google, Fontsource or jsDelivr.
 *
 * Installed fonts: assets/fonts/{id}/ – *.woff2 (checked: signature, size), font.css (@font-face per style and subset,
 * font-display: swap, unicode-range), LICENSE.txt (OFL-1.1, Apache-2.0 or UFL-1.0; other licenses are refused).
 * Metadata in the data folder of the addon (fonts.json).
 *
 * Who uses which font is reported by classes with #[AsFontUsage] ({@see FontUsage}); sync() installs what they need,
 * clean() removes what none of them uses. A requirement is the font id with options:
 *   ['fontsource' => 'inter', 'styles' => ['normal', 'italic'], 'variable' => true, 'weights' => [400, 700],
 *    'axis' => 'wght', 'subsets' => ['latin', 'latin-ext']]
 * Page views never load anything: a missing font falls back to the stack of the caller until the next sync.
 */
final class Fonts
{
    public const string API = 'https://api.fontsource.org/v1';
    public const string CDN = 'https://cdn.jsdelivr.net';
    public const array LICENSES = ['OFL-1.1' => 'SIL Open Font License 1.1', 'Apache-2.0' => 'Apache License 2.0', 'UFL-1.0' => 'Ubuntu Font Licence 1.0'];
    public const array DEFAULT_SUBSETS = ['latin', 'latin-ext'];
    public const array CATEGORIES = ['sans-serif', 'serif', 'display', 'handwriting', 'monospace'];
    /** ApiFunction with a sample file for the live preview ({@see Api\PreviewApi}) */
    public const string PREVIEW_API = 'fonts_preview';
    /** Value prefix of an installed font in a font token (fonts that the kit doesn't declare) */
    public const string PREFIX = 'installed:';

    private const int MAX_FILE = 2 * 1024 * 1024;
    private const int MAX_TOTAL = 24 * 1024 * 1024;
    private const int MAX_FILES = 120;
    /**
     * Start view (no search term): well-known families per category, clearly different from each other – the view
     * alternates the categories, so it doesn't show ten similar sans serifs in a row.
     */
    private const array POPULAR = [
        'sans-serif' => ['inter', 'montserrat', 'poppins', 'dm-sans', 'space-grotesk', 'nunito', 'raleway', 'work-sans', 'figtree', 'outfit',
            'bricolage-grotesque', 'manrope', 'ibm-plex-sans', 'fira-sans', 'source-sans-3', 'roboto', 'open-sans', 'lato', 'noto-sans', 'barlow-condensed'],
        'serif' => ['playfair-display', 'fraunces', 'lora', 'merriweather', 'eb-garamond', 'dm-serif-display', 'cormorant-garamond', 'bitter',
            'libre-baskerville', 'source-serif-4', 'crimson-pro', 'roboto-slab', 'newsreader', 'instrument-serif'],
        'display' => ['bebas-neue', 'abril-fatface', 'righteous', 'unbounded', 'syne', 'archivo-black', 'lobster', 'bungee', 'alfa-slab-one', 'monoton'],
        'handwriting' => ['caveat', 'dancing-script', 'pacifico', 'satisfy', 'kalam', 'shadows-into-light', 'great-vibes', 'permanent-marker'],
        'monospace' => ['jetbrains-mono', 'ibm-plex-mono', 'fira-code', 'space-mono', 'dm-mono', 'source-code-pro'],
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $manifest = null;

    // ------------------------------------------------------------------ Storage

    /** assets/fonts/… (public) */
    public static function dir(string $sub = ''): string
    {
        return Path::assets('fonts/' . $sub);
    }

    public static function url(string $path): string
    {
        return Url::assets('fonts/' . ltrim($path, '/'));
    }

    private static function manifestFile(): string
    {
        return Path::addonData('fonts', 'fonts.json');
    }

    public static function validId(string $id): bool
    {
        return (bool) preg_match('~^[a-z0-9][a-z0-9-]{0,63}$~', $id);
    }

    /** Family name for CSS and display: letters, digits, space, hyphen, dot */
    public static function cleanFamily(string $family): string
    {
        return trim((string) preg_replace('~\s+~u', ' ', (string) preg_replace('~[^\p{L}\p{N} .\-]~u', '', $family)));
    }

    /** @return array<string, array<string, mixed>> */
    private static function manifest(): array
    {
        if (null !== self::$manifest) {
            return self::$manifest;
        }
        $m = is_file(self::manifestFile()) ? json_decode((string) File::get(self::manifestFile()), true) : null;

        /** @var array<string, array<string, mixed>> */
        return self::$manifest = is_array($m) ? array_filter($m, is_array(...)) : [];
    }

    /** @param array<string, array<string, mixed>> $m */
    private static function saveManifest(array $m): void
    {
        ksort($m);
        File::put(self::manifestFile(), (string) json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        self::$manifest = $m;
    }

    /** @internal tests */
    public static function reset(): void
    {
        self::$manifest = null;
    }

    /** @return array<string, array<string, mixed>> installed fonts [id => metadata] */
    public static function installed(): array
    {
        return array_filter(self::manifest(), static fn (array $f, string $id): bool => self::validId($id) && is_file(self::dir($id . '/font.css')), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Manifest entry, also when the files are missing.
     *
     * @return array<string, mixed>|null
     */
    public static function meta(string $id): ?array
    {
        return self::manifest()[$id] ?? null;
    }

    /** @return array<string, mixed>|null */
    public static function get(string $id): ?array
    {
        return self::installed()[$id] ?? null;
    }

    /**
     * CSS font stack: "Family", matching fallbacks.
     *
     * @param array<string, mixed> $f
     */
    public static function stack(array $f): string
    {
        $fallback = match ((string) ($f['category'] ?? '')) {
            'serif' => 'ui-serif, Georgia, Cambria, serif',
            'monospace' => 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
            'handwriting' => 'cursive',
            default => 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif',
        };

        return '"' . self::cleanFamily((string) ($f['family'] ?? '')) . '", ' . $fallback;
    }

    /** URL of font.css with version parameter */
    public static function cssUrl(string $id): string
    {
        $file = self::dir($id . '/font.css');

        return self::url($id . '/font.css') . '?v=' . (is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : '0');
    }

    /**
     * Bytes a page loads at most (latin subsets of all styles).
     *
     * @param array<string, mixed> $f
     */
    public static function pageBytes(array $f): int
    {
        if (isset($f['page_bytes'])) {
            return (int) $f['page_bytes'];
        }
        $n = 0;
        foreach ((array) ($f['files'] ?? []) as $file) {
            if (preg_match('~^latin(-ext)?-~', (string) ($file['file'] ?? ''))) {
                $n += (int) ($file['bytes'] ?? 0);
            }
        }

        return $n ?: (int) ($f['bytes'] ?? 0);
    }

    /** "Space Grotesk" or "space-grotesk" → id ($installed: only the form, no catalog lookup) */
    public static function resolveId(string $in, bool $installed = false): ?string
    {
        $id = trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower(trim($in))), '-');
        if ('' === $id || !self::validId($id)) {
            return null;
        }
        if ($installed) {
            return $id;
        }
        $cat = self::catalog();
        if (isset($cat[$id])) {
            return $id;
        }
        foreach ($cat as $k => $f) {
            if (0 === strcasecmp($f['family'], trim($in))) {
                return $k;
            }
        }

        return null;
    }

    /**
     * Short description of an installation: "variable 100–900 + italic" or "400, 700".
     *
     * @param array<string, mixed> $f
     */
    public static function describe(array $f): string
    {
        $wght = $f['axes']['wght'] ?? null;
        $out = !empty($f['variable']) && is_array($wght)
            ? I18n::rawMsg('fonts_variable', (string) (int) $wght['min'], (string) (int) $wght['max'])
            : implode(', ', array_map(strval(...), (array) ($f['weights'] ?? [])));

        return $out . (in_array('italic', (array) ($f['styles'] ?? []), true) ? ' + ' . I18n::rawMsg('fonts_italic') : '');
    }

    // ------------------------------------------------------------------ Options for style editors

    /**
     * Installed fonts as options for font choices (e.g. a style editor): [installed:{id} => label, stack, href,
     * installed]. Fonts the caller declares itself ($kitIds) are left out.
     *
     * @param list<string> $kitIds
     * @return array<string, array<string, mixed>>
     */
    public static function options(array $kitIds = []): array
    {
        $out = [];
        foreach (self::installed() as $id => $f) {
            if (in_array($id, $kitIds, true)) {
                continue;
            }
            $out[self::PREFIX . $id] = ['label' => I18n::rawMsg('fonts_option', self::cleanFamily((string) $f['family'])), 'stack' => self::stack($f),
                'href' => self::cssUrl($id), 'installed' => true];
        }

        return $out;
    }

    // ------------------------------------------------------------------ Catalog (Fontsource)

    /** @return array<mixed>|null */
    private static function json(string $url): ?array
    {
        return Proxy::get($url, FontsProxySource::NAME)?->json();
    }

    /**
     * Families of the Google Fonts catalog with an allowed license (cached for a day by the proxy).
     *
     * @return array<string, array{id: string, family: string, category: string, subsets: list<string>, weights: list<int>, styles: list<string>, variable: bool, license: string, defSubset: string}>
     */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::json(self::API . '/fonts') ?? [] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $id = (string) ($f['id'] ?? '');
            if (!self::validId($id) || 'google' !== ($f['type'] ?? '') || !isset(self::LICENSES[(string) ($f['license'] ?? '')]) || 'icons' === ($f['category'] ?? '')) {
                continue;
            }
            $out[$id] = ['id' => $id, 'family' => self::cleanFamily((string) ($f['family'] ?? $id)), 'category' => (string) ($f['category'] ?? ''),
                'subsets' => array_values(array_filter(array_map(strval(...), (array) ($f['subsets'] ?? [])), static fn (string $s): bool => (bool) preg_match('~^[a-z0-9-]{1,40}$~', $s))),
                'weights' => array_values(array_map(intval(...), (array) ($f['weights'] ?? []))),
                'styles' => array_values(array_intersect(['normal', 'italic'], array_map(strval(...), (array) ($f['styles'] ?? [])))),
                'variable' => !empty($f['variable']), 'license' => (string) $f['license'], 'defSubset' => (string) ($f['defSubset'] ?? 'latin')];
        }

        return $out;
    }

    /**
     * Search the catalog (name, optional category and filters); without a term: popular families, then the rest.
     *
     * @param array{variable?: bool, italic?: bool} $filter variable: only variable fonts, italic: only fonts with italic
     * @return list<array{id: string, family: string, category: string, subsets: list<string>, weights: list<int>, styles: list<string>, variable: bool, license: string, defSubset: string}>
     */
    public static function search(string $q, string $category = '', int $limit = 48, array $filter = []): array
    {
        $cat = self::catalog();
        $q = mb_strtolower(trim($q));
        if ('' === $q) {
            // categories in turn (sans, serif, display, handwriting, mono, sans …), then the rest of the catalog
            $lists = array_map(static fn (array $ids): array => array_values(array_filter($ids, static fn (string $id): bool => isset($cat[$id]))), self::POPULAR);
            $popular = [];
            for ($i = 0, $max = max(array_map(count(...), $lists)); $i < $max; ++$i) {
                foreach ($lists as $ids) {
                    if (isset($ids[$i])) {
                        $popular[$ids[$i]] = $cat[$ids[$i]];
                    }
                }
            }
            $hits = [...array_values($popular), ...array_values(array_diff_key($cat, $popular))];
        } else {
            $hits = array_values(array_filter($cat, static fn (array $f): bool => str_contains(mb_strtolower($f['family']), $q) || str_contains($f['id'], str_replace(' ', '-', $q))));
            usort($hits, static fn (array $a, array $b): int => [!str_starts_with(mb_strtolower($a['family']), $q), $a['family']] <=> [!str_starts_with(mb_strtolower($b['family']), $q), $b['family']]);
        }
        $hits = array_values(array_filter($hits, static fn (array $f): bool => ('' === $category || $f['category'] === $category)
            && (empty($filter['variable']) || $f['variable'])
            && (empty($filter['italic']) || in_array('italic', $f['styles'], true))));

        return array_slice($hits, 0, $limit);
    }

    // ------------------------------------------------------------------ Live preview (from the own server)

    /**
     * URL of the sample file of a font ($backend: for backend pages, otherwise for the website). Once fetched, the
     * sample is a static file (assets/fonts/_preview/{id}.woff2) – the web server delivers it without PHP. Own fonts:
     * their installed file.
     */
    public static function previewUrl(string $id, bool $backend = true): string
    {
        $own = self::ownPreview($id);
        if (null !== $own) {
            return self::url($id . '/' . $own);
        }
        if (self::validId($id) && is_file(self::dir('_preview/' . $id . '.woff2'))) {
            return self::url('_preview/' . $id . '.woff2');
        }
        $params = ['rex-api-call' => self::PREVIEW_API, 'font' => $id];

        return $backend ? Url::backendController($params) : Url::frontendController($params);
    }

    /** File of an installed own font for the preview (upright, weight closest to 400, best format) */
    private static function ownPreview(string $id): ?string
    {
        $f = self::get($id);
        if (null === $f || CustomFonts::SOURCE !== ($f['source'] ?? '')) {
            return null;
        }
        $files = array_values(array_filter((array) ($f['files'] ?? []), is_array(...)));
        usort($files, static fn (array $a, array $b): int => [
            'normal' !== ($a['style'] ?? ''), abs((int) ($a['weight'] ?? 400) - 400), FontFile::PRIORITY[$a['format'] ?? 'otf'] ?? 9,
        ] <=> [
            'normal' !== ($b['style'] ?? ''), abs((int) ($b['weight'] ?? 400) - 400), FontFile::PRIORITY[$b['format'] ?? 'otf'] ?? 9,
        ]);

        return isset($files[0]['file']) ? (string) $files[0]['file'] : null;
    }

    /** Sample file (latin, regular weight closest to 400): static copy, otherwise via the proxy – or null */
    public static function previewFile(string $id): ?string
    {
        if (!self::validId($id)) {
            return null;
        }
        $static = self::dir('_preview/' . $id . '.woff2');
        if (is_file($static)) {
            return $static;
        }
        if (null === ($f = self::catalog()[$id] ?? null)) {
            return null;
        }
        $sub = in_array('latin', $f['subsets'], true) ? 'latin' : ($f['defSubset'] ?: ($f['subsets'][0] ?? 'latin'));
        $weights = $f['weights'] ?: [400];
        usort($weights, static fn (int $a, int $b): int => abs($a - 400) <=> abs($b - 400));
        $style = in_array('normal', $f['styles'], true) ? 'normal' : ($f['styles'][0] ?? 'normal');
        $r = Proxy::get(self::CDN . "/fontsource/fonts/$id@latest/$sub-{$weights[0]}-$style.woff2", FontsProxySource::NAME);

        if (null === $r || !is_file($r->file) || 'wOF2' !== file_get_contents($r->file, length: 4)) {
            return null;
        }
        Dir::create(dirname($static));

        return @copy($r->file, $static) ? $static : $r->file;
    }

    /**
     * Catalog entry + details (unicode-range per subset, axes of the variable version).
     *
     * @return array<string, mixed>|null
     */
    public static function detail(string $id): ?array
    {
        if (!self::validId($id) || null === ($base = self::catalog()[$id] ?? null)) {
            return null;
        }
        $d = self::json(self::API . '/fonts/' . $id);
        if (null === $d) {
            return $base + ['unicodeRange' => [], 'axes' => [], 'version' => '', 'npmVersion' => 'latest'];
        }
        $axes = [];
        if ($base['variable'] && null !== ($v = self::json(self::API . '/variable/' . $id))) {
            foreach ((array) ($v['axes'] ?? []) as $ax => $a) {
                if (preg_match('~^[a-zA-Z]{4}$~', (string) $ax) && is_array($a)) {
                    $axes[(string) $ax] = ['min' => (float) ($a['min'] ?? 0), 'max' => (float) ($a['max'] ?? 0), 'default' => (float) ($a['default'] ?? 0)];
                }
            }
        }
        $ranges = [];
        foreach ((array) ($d['unicodeRange'] ?? []) as $sub => $r) {
            if (preg_match('~^[a-z0-9-]{1,40}$~', (string) $sub) && is_string($r) && preg_match('~^[U+0-9A-Fa-f?,\- ]{1,4000}$~', $r)) {
                $ranges[(string) $sub] = $r;
            }
        }

        return $base + ['unicodeRange' => $ranges, 'axes' => $axes, 'version' => (string) preg_replace('~[^\w.\-]~', '', (string) ($d['version'] ?? '')),
            'npmVersion' => preg_match('~^\d+\.\d+\.\d+$~', (string) ($d['npmVersion'] ?? '')) ? (string) $d['npmVersion'] : 'latest'];
    }

    // ------------------------------------------------------------------ Install / remove

    /** Load a woff2 file and check it (signature, size) */
    private static function download(string $url): ?string
    {
        $bin = Proxy::get($url, FontsProxySource::NAME)?->body();

        return null !== $bin && self::isWoff2($bin) && strlen($bin) <= self::MAX_FILE ? $bin : null;
    }

    public static function isWoff2(string $bin): bool
    {
        return strlen($bin) > 48 && str_starts_with($bin, 'wOF2');
    }

    /**
     * Install a font (replaces an installation of the same family).
     * 'axis' (variable only): axis file of the Fontsource packages per style, e.g. 'opsz' (Fraunces with optical sizes),
     * 'soft', 'full' (all axes) – string or [normal => …, italic => …]; default 'wght'. Missing file: 'wght'.
     *
     * @param array{weights?: list<int|string>, styles?: list<string>, subsets?: list<string>, variable?: bool, axis?: string|array<string, string>} $opt
     * @return array{ok: bool, message: string, font?: array<string, mixed>}
     */
    public static function install(string $id, array $opt = [], string $by = ''): array
    {
        $id = strtolower(trim($id));
        if (!self::validId($id)) {
            return ['ok' => false, 'message' => I18n::rawMsg('fonts_invalid')];
        }
        if (CustomFonts::is($id)) {
            return ['ok' => false, 'message' => I18n::rawMsg('fonts_custom_protected', $id)];
        }
        $d = self::detail($id);
        if (null === $d) {
            return ['ok' => false, 'message' => I18n::rawMsg('fonts_not_found', $id)];
        }
        /** @var list<string> $dSubsets */
        $dSubsets = $d['subsets'];
        /** @var list<string> $dStyles */
        $dStyles = $d['styles'];
        /** @var list<int> $dWeights */
        $dWeights = $d['weights'];
        /** @var array<string, array{min: float, max: float, default: float}> $axes */
        $axes = $d['axes'];

        $subsets = array_values(array_intersect(array_map(strval(...), $opt['subsets'] ?? self::DEFAULT_SUBSETS), $dSubsets));
        if (!$subsets) {
            $subsets = array_values(array_intersect(self::DEFAULT_SUBSETS, $dSubsets)) ?: [(string) ($d['defSubset'] ?: ($dSubsets[0] ?? 'latin'))];
        }
        $styles = array_values(array_intersect(array_map(strval(...), $opt['styles'] ?? ['normal']), $dStyles)) ?: [$dStyles[0] ?? 'normal'];
        $variable = !empty($opt['variable']) && $d['variable'] && isset($axes['wght']);
        $weights = array_values(array_intersect(array_map(intval(...), $opt['weights'] ?? [400, 700]), $dWeights));
        if (!$weights && !$variable) {
            $weights = in_array(400, $dWeights, true) ? [400] : [$dWeights[0] ?? 400];
        }
        sort($weights);
        if (!$variable && count($weights) * count($styles) * count($subsets) > self::MAX_FILES) {
            return ['ok' => false, 'message' => I18n::rawMsg('fonts_too_many')];
        }

        $axisOf = static function (string $st) use ($opt): string {
            $a = $opt['axis'] ?? 'wght';
            $k = strtolower(is_array($a) ? ($a[$st] ?? 'wght') : $a);

            return self::validAxis($k) ? $k : 'wght';
        };
        // files: Fontsource (jsDelivr), otherwise Google Fonts CSS2
        $plan = [];
        foreach ($styles as $st) {
            foreach ($subsets as $sub) {
                if ($variable) {
                    $ax = $axisOf($st);
                    $plan[] = ["$sub-$ax-$st.woff2", self::CDN . "/fontsource/fonts/$id:vf@latest/$sub-$ax-$st.woff2", $st, $axes['wght']['min'] . ' ' . $axes['wght']['max'], $sub, $ax];
                } else {
                    foreach ($weights as $w) {
                        $plan[] = ["$sub-$w-$st.woff2", self::CDN . "/fontsource/fonts/$id@latest/$sub-$w-$st.woff2", $st, (string) $w, $sub, ''];
                    }
                }
            }
        }
        @set_time_limit(180);
        $axisUsed = [];
        $tmp = self::dir('.tmp-' . $id . '-' . bin2hex(random_bytes(4)));
        Dir::create($tmp);
        $source = 'fontsource';
        $files = [];
        $total = 0;
        $google = null;
        $fail = static function (string $msg) use ($tmp): array {
            self::rmdir($tmp);

            return ['ok' => false, 'message' => $msg];
        };
        foreach ($plan as [$name, $url, $st, $w, $sub, $ax]) {
            $bin = self::download($url);
            if (null === $bin && '' !== $ax && 'wght' !== $ax) {
                // the font has no such axis: the normal variable file
                $name = "$sub-wght-$st.woff2";
                $bin = self::download(self::CDN . "/fontsource/fonts/$id:vf@latest/$name");
                $ax = 'wght';
            }
            if ('' !== $ax) {
                $axisUsed[$st] = ($axisUsed[$st] ?? $ax) === $ax ? $ax : 'wght';
            }
            if (null === $bin) {
                $google ??= self::googleFaces((string) $d['family'], $variable ? [] : $weights, $styles, $variable ? $axes['wght'] : null);
                $gurl = $google[$st . '|' . ($variable ? 'var' : $w) . '|' . $sub] ?? null;
                $bin = null !== $gurl ? self::download($gurl) : null;
                if (null !== $bin) {
                    $source = 'google';
                }
            }
            if (null === $bin) {
                return $fail(I18n::rawMsg('fonts_file_failed', $name));
            }
            $total += strlen($bin);
            if ($total > self::MAX_TOTAL) {
                return $fail(I18n::rawMsg('fonts_too_large', (string) (self::MAX_TOTAL / 1048576)));
            }
            File::put("$tmp/$name", $bin);
            $files[] = ['file' => $name, 'bytes' => strlen($bin), 'style' => $st, 'weight' => $w, 'subset' => $sub];
        }

        // license and copyright from the npm package (@fontsource/{id}) – required for OFL/Apache/UFL
        $lic = Proxy::get(self::CDN . '/npm/@fontsource/' . $id . '@' . $d['npmVersion'] . '/LICENSE', FontsProxySource::NAME)?->body() ?? '';
        $licText = strlen($lic) < 200000 ? str_replace("\r\n", "\n", $lic) : '';
        if ('' === $licText || !preg_match('~(Open Font License|Apache License|Ubuntu Font Licen[cs]e)~i', $licText)) {
            return $fail(I18n::rawMsg('fonts_license_failed'));
        }
        File::put("$tmp/LICENSE.txt", $licText);
        $copyright = '';
        foreach (explode("\n", $licText) as $line) {
            if (preg_match('~^\s*Copyright\b~i', $line)) {
                // the first notice only (further lines per file, e.g. "Lora-Italic[wght].ttf: Copyright …", are dropped)
                $line = (string) preg_replace('~\s+\S+\.(ttf|otf)\s*:.*$~i', '', strip_tags($line));
                $copyright = trim(mb_substr($line, 0, 300));
                break;
            }
        }

        $wght = $axes['wght'] ?? null;
        $meta = ['id' => $id, 'family' => (string) $d['family'], 'category' => (string) $d['category'], 'license' => (string) $d['license'],
            'license_name' => self::LICENSES[(string) $d['license']], 'copyright' => $copyright, 'source' => $source, 'version' => (string) $d['version'],
            'variable' => $variable, 'axes' => $variable && null !== $wght ? ['wght' => $wght] : [],
            'weights' => $variable && null !== $wght ? array_values(array_filter($dWeights, static fn (int $w): bool => $w >= $wght['min'] && $w <= $wght['max'])) : $weights,
            'styles' => $styles, 'subsets' => $subsets, 'files' => array_map(static fn (array $f): array => ['file' => $f['file'], 'bytes' => $f['bytes']], $files),
            'bytes' => $total, 'installed_at' => date('c'), 'by' => $by,
            'axis' => $variable ? $axisUsed : [],
            // the requested selection (for ensure(): covered / merge)
            'requested' => self::spec(['fontsource' => $id, 'variable' => !empty($opt['variable']), 'weights' => $opt['weights'] ?? [400, 700],
                'styles' => $opt['styles'] ?? ['normal'], 'subsets' => $opt['subsets'] ?? self::DEFAULT_SUBSETS, 'axis' => $opt['axis'] ?? 'wght'])];
        File::put("$tmp/font.css", self::css($meta, $files, (array) $d['unicodeRange']));

        if (!self::store($id, $tmp, $meta)) {
            return ['ok' => false, 'message' => I18n::rawMsg('fonts_write_failed')];
        }

        return ['ok' => true, 'message' => I18n::rawMsg('fonts_installed', (string) $d['family'], self::size($total)), 'font' => $meta];
    }

    /**
     * Swap a prepared folder in as assets/fonts/{id}/ (atomically) and record it in the manifest. The folder is removed
     * when that fails.
     *
     * @internal
     * @param array<string, mixed> $meta
     */
    public static function store(string $id, string $tmp, array $meta): bool
    {
        $dst = self::dir($id);
        $old = is_dir($dst) ? self::dir('.old-' . $id . '-' . bin2hex(random_bytes(4))) : null;
        if (null !== $old) {
            rename($dst, $old);
        }
        if (!rename($tmp, $dst)) {
            if (null !== $old) {
                rename($old, $dst);
            }
            self::rmdir($tmp);

            return false;
        }
        if (null !== $old) {
            self::rmdir($old);
        }
        $m = self::manifest();
        $m[$id] = $meta;
        self::saveManifest($m);

        return true;
    }

    /**
     * @font-face rules (relative addresses – independent of the base path)
     *
     * @param array<string, mixed> $meta
     * @param list<array{file: string, bytes: int, style: string, weight: string, subset: string}> $files
     * @param array<mixed> $ranges
     */
    private static function css(array $meta, array $files, array $ranges): string
    {
        $fam = self::cleanFamily((string) $meta['family']);
        $out = "/* {$fam} – {$meta['license_name']} ({$meta['license']}), see LICENSE.txt. Self-hosted (klxm/fonts). */\n";
        foreach ($files as $f) {
            $range = (string) ($ranges[$f['subset']] ?? '');
            $out .= '@font-face{font-family:"' . $fam . '";font-style:' . $f['style'] . ';font-weight:' . $f['weight'] . ';font-display:swap;'
                . 'src:url(' . $f['file'] . ') format("woff2")' . ('' !== $range ? ';unicode-range:' . $range : '') . "}\n";
        }

        return $out;
    }

    /**
     * Google Fonts CSS2 (fallback): [style|weight|subset => woff2 URL] – "var" instead of the weight for variable fonts.
     *
     * @param list<int> $weights
     * @param list<string> $styles
     * @param array{min: float, max: float, default: float}|null $wght
     * @return array<string, string>
     */
    private static function googleFaces(string $family, array $weights, array $styles, ?array $wght): array
    {
        $ital = in_array('italic', $styles, true);
        $tuples = [];
        foreach ($styles as $st) {
            $i = 'italic' === $st ? 1 : 0;
            if (null !== $wght) {
                $tuples[] = ($ital ? "$i," : '') . (int) $wght['min'] . '..' . (int) $wght['max'];
            } else {
                foreach ($weights as $w) {
                    $tuples[] = ($ital ? "$i," : '') . $w;
                }
            }
        }
        sort($tuples);
        $url = 'https://fonts.googleapis.com/css2?family=' . str_replace('%20', '+', rawurlencode($family)) . ':' . ($ital ? 'ital,' : '') . 'wght@' . implode(';', array_unique($tuples)) . '&display=swap';
        $css = Proxy::get($url, FontsProxySource::NAME)?->body() ?? '';
        $out = [];
        preg_match_all('~/\*\s*([a-z0-9-]+)\s*\*/\s*@font-face\s*\{([^}]*)\}~', $css, $m, PREG_SET_ORDER);
        foreach ($m as [, $sub, $body]) {
            if (!preg_match('~font-style:\s*(normal|italic)~', $body, $st) || !preg_match('~src:\s*url\((https://fonts\.gstatic\.com/[^)\s]+\.woff2)\)~', $body, $u)) {
                continue;
            }
            preg_match('~font-weight:\s*(\d+)~', $body, $w);
            $out[$st[1] . '|' . (null !== $wght ? 'var' : ($w[1] ?? '400')) . '|' . $sub] = $u[1];
        }

        return $out;
    }

    /**
     * Remove a font; one in use only with $force.
     *
     * @return array{ok: bool, message: string}
     */
    public static function remove(string $id, bool $force = false): array
    {
        if (!self::validId($id) || (!is_dir(self::dir($id)) && !isset(self::manifest()[$id]))) {
            return ['ok' => false, 'message' => I18n::rawMsg('fonts_not_installed', $id)];
        }
        if (!$force && in_array($id, self::used(), true)) {
            return ['ok' => false, 'message' => I18n::rawMsg('fonts_in_use', $id)];
        }
        self::rmdir(self::dir($id));
        $m = self::manifest();
        unset($m[$id]);
        self::saveManifest($m);

        return ['ok' => true, 'message' => I18n::rawMsg('fonts_removed', $id)];
    }

    /**
     * Remove all installed fonts the website doesn't use (no value, no kit default, not 'always') and the cached
     * samples of the search. Own fonts stay (remove() only).
     *
     * @return list<string> removed ids
     */
    public static function clean(bool $dryRun = false): array
    {
        $unused = self::unused();
        if (!$dryRun) {
            foreach ($unused as $id) {
                self::remove($id, true);
            }
            // samples of the search (fetched again when needed)
            self::rmdir(self::dir('_preview'));
        }

        return $unused;
    }

    private static function rmdir(string $dir): void
    {
        // only inside assets/fonts
        $real = realpath($dir);
        $root = realpath(self::dir());
        if (false === $real || false === $root || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return;
        }
        /** @var SplFileInfo $f */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($real);
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.') . ' MB' : max(1, (int) ceil($bytes / 1024)) . ' KB';
    }

    // ------------------------------------------------------------------ Kit fonts: declare, ensure, sync

    private static function validAxis(string $a): bool
    {
        return (bool) preg_match('~^[a-z]{3,10}$~', $a);
    }

    /**
     * Requirement from a font of a kit (design.php → fonts → ['fontsource' => id, 'styles', 'variable', 'weights', 'axis',
     * 'subsets']) – default: variable (otherwise weights 400/700), upright, latin + latin-ext, axis wght.
     *
     * @param array<mixed> $f
     * @return array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>}|null
     */
    public static function spec(array $f): ?array
    {
        $id = strtolower(trim((string) ($f['fontsource'] ?? '')));
        if (!self::validId($id)) {
            return null;
        }
        $styles = array_values(array_intersect(['normal', 'italic'], array_map(strval(...), (array) ($f['styles'] ?? ['normal'])))) ?: ['normal'];
        $ax = $f['axis'] ?? 'wght';
        $axis = [];
        foreach ($styles as $st) {
            $k = strtolower((string) (is_array($ax) ? ($ax[$st] ?? 'wght') : $ax));
            $axis[$st] = self::validAxis($k) ? $k : 'wght';
        }
        $weights = array_values(array_unique(array_filter(array_map(intval(...), (array) ($f['weights'] ?? [400, 700])), static fn (int $w): bool => $w >= 1 && $w <= 1000)));
        sort($weights);
        $subsets = array_values(array_unique(array_filter(array_map(strval(...), (array) ($f['subsets'] ?? self::DEFAULT_SUBSETS)), static fn (string $s): bool => (bool) preg_match('~^[a-z0-9-]{1,40}$~', $s))));
        sort($subsets);

        return ['id' => $id, 'variable' => (bool) ($f['variable'] ?? true), 'weights' => $weights ?: [400], 'styles' => $styles,
            'subsets' => $subsets ?: self::DEFAULT_SUBSETS, 'axis' => $axis];
    }

    /**
     * Merge two requirements of the same font (italics, weights, subsets; different axes → 'full').
     *
     * @param array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>} $a
     * @param array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>} $b
     * @return array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>}
     */
    public static function mergeSpec(array $a, array $b): array
    {
        $styles = array_values(array_intersect(['normal', 'italic'], [...$a['styles'], ...$b['styles']]));
        $axis = [];
        foreach ($styles as $st) {
            $x = $a['axis'][$st] ?? null;
            $y = $b['axis'][$st] ?? null;
            $axis[$st] = match (true) {
                null === $x => $y ?? 'wght',
                null === $y, $x === $y, 'wght' === $y => $x,
                'wght' === $x => $y,
                default => 'full',
            };
        }
        $weights = array_values(array_unique([...$a['weights'], ...$b['weights']]));
        sort($weights);
        $subsets = array_values(array_unique([...$a['subsets'], ...$b['subsets']]));
        sort($subsets);

        return ['id' => $a['id'], 'variable' => $a['variable'] || $b['variable'], 'weights' => $weights, 'styles' => $styles, 'subsets' => $subsets, 'axis' => $axis];
    }

    /**
     * Does the installation ($have) cover the requirement ($need)?
     *
     * @param array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>} $have
     * @param array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>} $need
     */
    public static function covers(array $have, array $need): bool
    {
        if (array_diff($need['subsets'], $have['subsets']) || array_diff($need['styles'], $have['styles'])) {
            return false;
        }
        if ($need['variable'] && !$have['variable']) {
            return false;
        }
        if (!$have['variable'] && array_diff($need['weights'], $have['weights'])) {
            return false;
        }
        foreach ($need['styles'] as $st) {
            $n = $need['axis'][$st] ?? 'wght';
            $h = $have['axis'][$st] ?? 'wght';
            if ('wght' !== $n && $n !== $h && 'full' !== $h) {
                return false;
            }
        }

        return true;
    }

    /**
     * What an installation covers (requested selection).
     *
     * @param array<string, mixed> $meta
     * @return array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>}
     */
    private static function haveOf(string $id, array $meta): array
    {
        if (is_array($meta['requested'] ?? null) && isset($meta['requested']['styles'])) {
            /** @var array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>} */
            return $meta['requested'];
        }

        return self::spec(['fontsource' => $id, 'variable' => !empty($meta['variable']), 'weights' => (array) ($meta['weights'] ?? []),
            'styles' => (array) ($meta['styles'] ?? ['normal']), 'subsets' => (array) ($meta['subsets'] ?? []), 'axis' => (array) ($meta['axis'] ?? [])])
            ?? ['id' => $id, 'variable' => false, 'weights' => [], 'styles' => [], 'subsets' => [], 'axis' => []];
    }

    /**
     * Ensure fonts: install missing ones, extend incomplete ones (merged with the installation – never shrunk).
     * Loads only when something is missing. No permission check (system task) – callers check.
     *
     * @param array<int|string, string|array<mixed>> $fonts list of ids or [id => requirement (spec() or kit entry)]
     * @return array<string, array{ok: bool, action: string, message: string}> action: present | install | update (dry) | installed | updated | failed
     */
    public static function ensure(array $fonts, bool $dryRun = false, string $by = 'system'): array
    {
        $want = [];
        foreach ($fonts as $k => $v) {
            $s = is_array($v) ? self::spec(['fontsource' => $v['fontsource'] ?? $v['id'] ?? (is_string($k) ? $k : '')] + $v) : self::spec(['fontsource' => $v]);
            if (null !== $s) {
                $want[$s['id']] = isset($want[$s['id']]) ? self::mergeSpec($want[$s['id']], $s) : $s;
            }
        }
        $out = [];
        foreach ($want as $id => $s) {
            $meta = self::get($id);
            if (null !== $meta && CustomFonts::SOURCE === ($meta['source'] ?? '')) {
                // an own font with this id wins over the catalog
                $out[$id] = ['ok' => true, 'action' => 'present', 'message' => ''];
                continue;
            }
            $have = null !== $meta ? self::haveOf($id, $meta) : null;
            if (null !== $have && self::covers($have, $s)) {
                $out[$id] = ['ok' => true, 'action' => 'present', 'message' => ''];
                continue;
            }
            $opt = null !== $have ? self::mergeSpec($have, $s) : $s;
            if ($dryRun) {
                $out[$id] = ['ok' => true, 'action' => null !== $meta ? 'update' : 'install', 'message' => ''];
                continue;
            }
            try {
                $r = self::install($id, $opt, $by);
            } catch (Throwable $e) {
                $r = ['ok' => false, 'message' => $e->getMessage()];
            }
            $out[$id] = ['ok' => $r['ok'], 'action' => $r['ok'] ? (null !== $meta ? 'updated' : 'installed') : 'failed', 'message' => $r['message']];
        }

        return $out;
    }

    /**
     * Requirements of all users (#[AsFontUsage]): ids with options are installed by sync(), ids with true only keep an
     * installed font from being cleaned up.
     *
     * @return array{need: array<string, array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>}>, keep: list<string>}
     */
    public static function usage(): array
    {
        $need = [];
        $keep = [];
        foreach (Usages::all() as $usage) {
            foreach ($usage->fonts() as $id => $req) {
                if (true === $req) {
                    $keep[(string) $id] = true;
                    continue;
                }
                $s = self::spec(['fontsource' => $req['fontsource'] ?? $id] + $req);
                if (null !== $s) {
                    $need[$s['id']] = isset($need[$s['id']]) ? self::mergeSpec($need[$s['id']], $s) : $s;
                }
            }
        }
        ksort($need);

        return ['need' => $need, 'keep' => array_keys($keep)];
    }

    /** @return array<string, array{id: string, variable: bool, weights: list<int>, styles: list<string>, subsets: list<string>, axis: array<string, string>}> fonts to install */
    public static function needed(): array
    {
        return self::usage()['need'];
    }

    /** @return list<string> ids of fonts in use */
    public static function used(): array
    {
        $u = self::usage();

        return array_values(array_unique([...array_keys($u['need']), ...$u['keep']]));
    }

    /** @return list<string> installed catalog fonts nobody uses (own fonts are never listed – remove() only) */
    public static function unused(): array
    {
        $catalogFonts = array_keys(array_filter(self::manifest(), static fn (array $f): bool => CustomFonts::SOURCE !== ($f['source'] ?? '')));

        return array_values(array_diff($catalogFonts, self::used()));
    }

    /** @return list<string> needed fonts that are not (completely) installed */
    public static function missing(): array
    {
        $out = [];
        foreach (self::needed() as $id => $s) {
            $meta = self::get($id);
            if (null === $meta || (CustomFonts::SOURCE !== ($meta['source'] ?? '') && !self::covers(self::haveOf($id, $meta), $s))) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** @return array<string, array{ok: bool, action: string, message: string}> install/extend all needed fonts */
    public static function sync(bool $dryRun = false, string $by = 'system'): array
    {
        return self::ensure(self::needed(), $dryRun, $by);
    }

    /** sync() that never fails (migrate, settings) */
    public static function syncQuietly(): void
    {
        try {
            self::sync();
        } catch (Throwable) {
        }
    }
}
