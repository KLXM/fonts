<?php

namespace Klxm\Fonts\Tests;

use Klxm\Fonts\CustomFonts;
use Klxm\Fonts\FontFile;
use Klxm\Fonts\Fonts;
use Klxm\Fonts\FontsProxySource;
use Klxm\Fonts\FontUsage;
use Klxm\Fonts\Usages;
use Klxm\Proxy\Sources;
use Override;
use PHPUnit\Framework\TestCase;
use Redaxo\Core\Filesystem\Dir;
use Redaxo\Core\Filesystem\Path;
use ZipArchive;

use function count;
use function strlen;

/**
 * Own fonts: web check of the files (FontFile), CSS from the files or from an uploaded CSS, ZIP, protection against
 * sync and cleanup. The font files are built here (minimal sfnt/woff with the tables the check reads).
 * @internal
 */
final class CustomFontsTest extends TestCase
{
    private string $dir = '';

    #[Override]
    protected function setUp(): void
    {
        Sources::reset();
        Usages::reset();
        Fonts::reset();
        Dir::delete(Path::addonData('fonts'));
        Dir::delete(Fonts::dir());
        Sources::register(FontsProxySource::NAME, new FontsProxySource());
        Usages::register('test', new class implements FontUsage {
            #[Override]
            public function fonts(): array
            {
                return ['brand-sans' => ['styles' => ['normal']]];
            }
        });
        $this->dir = sys_get_temp_dir() . '/klxm-fonts-upload-' . getmypid();
        Dir::delete($this->dir);
        Dir::create($this->dir);
    }

    #[Override]
    protected function tearDown(): void
    {
        Dir::delete($this->dir);
        Sources::reset();
        Usages::reset();
    }

    // ------------------------------------------------------------------ font builder

    /**
     * @param array{family?: string, weight?: int, italic?: bool, fsType?: int, cmap?: array{int, int}, wght?: array{int, int}|null, skip?: list<string>} $o
     * @return array<string, string> tables
     */
    private static function tables(array $o = []): array
    {
        $name = static function (array $records): string {
            $data = '';
            $recs = '';
            foreach ($records as $id => $text) {
                $u = mb_convert_encoding((string) $text, 'UTF-16BE', 'UTF-8');
                $recs .= pack('nnnnnn', 3, 1, 0x409, $id, strlen($u), strlen($data));
                $data .= $u;
            }

            return pack('nnn', 0, count($records), 6 + 12 * count($records)) . $recs . $data;
        };
        $os2 = str_repeat("\0", 96);
        $os2 = substr_replace($os2, pack('n', $o['weight'] ?? 400), 4, 2);
        $os2 = substr_replace($os2, pack('n', $o['fsType'] ?? 0), 8, 2);
        $os2 = substr_replace($os2, pack('n', !empty($o['italic']) ? 1 : 0x40), 62, 2);
        $head = substr_replace(str_repeat("\0", 54), pack('N', 0x5F0F3CF5), 12, 4);
        [$pl, $enc] = $o['cmap'] ?? [3, 1];
        $t = [
            'OS/2' => $os2,
            'cmap' => pack('nn', 0, 1) . pack('nnN', $pl, $enc, 12) . pack('nnn', 4, 14, 0) . str_repeat("\0", 8),
            'glyf' => str_repeat("\0", 64),
            'head' => $head,
            'hhea' => str_repeat("\0", 36),
            'hmtx' => str_repeat("\0", 8),
            'maxp' => str_repeat("\0", 6),
            'name' => $name([0 => 'Copyright 2026 Example Type', 1 => $o['family'] ?? 'Brand Sans']),
        ];
        if (null !== ($o['wght'] ?? null)) {
            [$min, $max] = $o['wght'];
            $t['fvar'] = pack('nnnnnnnn', 1, 0, 16, 2, 1, 20, 0, 0) . 'wght' . pack('NNNnn', $min << 16, 400 << 16, $max << 16, 0, 256);
        }
        foreach ($o['skip'] ?? [] as $skip) {
            unset($t[$skip]);
        }
        ksort($t);

        return $t;
    }

    /** @param array<string, string> $t */
    private static function ttf(array $t): string
    {
        $n = count($t);
        $dir = pack('Nnnnn', 0x00010000, $n, 0, 0, 0);
        $offset = 12 + 16 * $n;
        $data = '';
        foreach ($t as $tag => $bin) {
            $dir .= $tag . pack('NNN', 0, $offset + strlen($data), strlen($bin));
            $data .= str_pad($bin, (int) (ceil(strlen($bin) / 4) * 4), "\0");
        }

        return $dir . $data;
    }

    /** @param array<string, string> $t */
    private static function woff(array $t): string
    {
        $n = count($t);
        $offset = 44 + 20 * $n;
        $dir = '';
        $data = '';
        foreach ($t as $tag => $bin) {
            $z = (string) gzcompress($bin);
            $stored = strlen($z) < strlen($bin) ? $z : $bin;
            $dir .= $tag . pack('NNNN', $offset + strlen($data), strlen($stored), strlen($bin), 0);
            $data .= str_pad($stored, (int) (ceil(strlen($stored) / 4) * 4), "\0");
        }
        $len = 44 + strlen($dir) + strlen($data);

        return 'wOFF' . pack('NNnnNnnNNNNN', 0x00010000, $len, $n, 0, 0, 1, 0, 0, 0, 0, 0, 0) . $dir . $data;
    }

    private function file(string $name, string $bin): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $bin);

        return $path;
    }

    // ------------------------------------------------------------------ FontFile

    public function testInspectReadsTables(): void
    {
        $i = FontFile::inspect(self::ttf(self::tables(['weight' => 700, 'italic' => true])), 'whatever.ttf');
        self::assertNotNull($i);
        self::assertSame(['ttf', 'Brand Sans', 'Copyright 2026 Example Type', 700, 'italic', false], [$i['format'], $i['family'], $i['copyright'], $i['weight'], $i['style'], $i['variable']]);
        self::assertSame([], $i['errors']);
        self::assertSame('fonts_check_uncompressed', $i['warnings'][0][0]);

        $w = FontFile::inspect(self::woff(self::tables(['wght' => [200, 800]])), 'brand.woff');
        self::assertNotNull($w);
        self::assertSame(['woff', true, 200, 800, 'normal'], [$w['format'], $w['variable'], $w['min'], $w['max'], $w['style']]);
        self::assertSame([], $w['errors']);
        self::assertSame([], $w['warnings'], 'woff: compressed, no notes');
    }

    public function testWebCheck(): void
    {
        $errors = static fn (array $o): array => array_column(FontFile::inspect(self::ttf(self::tables($o)), 'x.ttf')['errors'] ?? [], 0);
        self::assertSame(['fonts_check_restricted'], $errors(['fsType' => 0x0002]));
        self::assertSame([], $errors(['fsType' => 0x0008]), 'editable embedding is fine');
        self::assertSame(['fonts_check_cmap'], $errors(['cmap' => [3, 0]]), 'symbol font');
        self::assertSame(['fonts_check_tables'], $errors(['skip' => ['glyf']]));
        self::assertNull(FontFile::inspect('<svg></svg>', 'x.svg'));

        // woff with a wrong length in the header: broken
        $woff = self::woff(self::tables());
        self::assertSame('fonts_check_broken', FontFile::inspect(substr($woff, 0, -8), 'x.woff')['errors'][0][0] ?? '');
        self::assertSame('fonts_check_broken', FontFile::inspect('wOF2' . str_repeat("\0", 60), 'x.woff2')['errors'][0][0] ?? '');
    }

    public function testFromName(): void
    {
        self::assertSame(['weight' => 600, 'style' => 'italic', 'variable' => false], FontFile::fromName('Brand-SemiBoldItalic.woff2'));
        self::assertSame(['weight' => 200, 'style' => 'normal', 'variable' => false], FontFile::fromName('brand_extra-light.woff2'));
        self::assertSame(['weight' => 700, 'style' => 'italic', 'variable' => false], FontFile::fromName('brand-700i.woff2'));
        self::assertSame(['weight' => 400, 'style' => 'normal', 'variable' => true], FontFile::fromName('Brand[wght].woff2'));
        self::assertSame(400, FontFile::fromName('Brand-Regular.woff2')['weight']);
    }

    // ------------------------------------------------------------------ CustomFonts

    public function testAddWithoutCss(): void
    {
        $r = CustomFonts::add([
            'BrandSans-Regular.ttf' => $this->file('a.ttf', self::ttf(self::tables())),
            'BrandSans-Regular.woff' => $this->file('b.woff', self::woff(self::tables())),
            'BrandSans-BoldItalic.woff' => $this->file('c.woff', self::woff(self::tables(['weight' => 700, 'italic' => true]))),
        ], category: 'serif', by: 'test');
        self::assertTrue($r['ok'], $r['message']);
        $f = Fonts::get('brand-sans');
        self::assertNotNull($f);
        self::assertSame(['Brand Sans', 'custom', [400, 700], ['normal', 'italic']], [$f['family'], $f['source'], $f['weights'], $f['styles']]);

        $css = (string) file_get_contents(Fonts::dir('brand-sans/font.css'));
        // one rule per face, woff before ttf
        self::assertSame(2, substr_count($css, '@font-face'));
        self::assertStringContainsString('font-style:normal;font-weight:400;font-display:swap;src:url(brandsans-regular.woff) format("woff"),url(brandsans-regular.ttf) format("truetype")', $css);
        self::assertStringContainsString('font-style:italic;font-weight:700', $css);
        self::assertFileExists(Fonts::dir('brand-sans/LICENSE.txt'));

        // in the options, protected from sync, cleanup and catalog installs
        self::assertArrayHasKey(Fonts::PREFIX . 'brand-sans', Fonts::options());
        self::assertStringStartsWith('"Brand Sans", ui-serif', (string) Fonts::options()[Fonts::PREFIX . 'brand-sans']['stack']);
        self::assertSame('present', Fonts::ensure(['brand-sans'], true)['brand-sans']['action']);
        self::assertSame([], Fonts::missing());
        self::assertFalse(Fonts::install('brand-sans')['ok']);
        Usages::reset();
        self::assertSame([], Fonts::unused());
        self::assertSame([], Fonts::clean());
        self::assertNotNull(Fonts::get('brand-sans'));
        self::assertStringEndsWith('/fonts/brand-sans/brandsans-regular.woff', Fonts::previewUrl('brand-sans'));
        self::assertTrue(Fonts::remove('brand-sans')['ok']);
    }

    public function testCssAndZip(): void
    {
        // a webfont kit: woff2 files (no tables readable), CSS with the weights, license, junk
        $zipFile = $this->dir . '/kit.zip';
        $zip = new ZipArchive();
        $zip->open($zipFile, ZipArchive::CREATE);
        $woff2 = static fn (): string => 'wOF2' . pack('NNn', 0x00010000, 64, 1) . str_repeat("\0", 50);
        $zip->addFromString('kit/fonts/corp-a.woff2', $woff2());
        $zip->addFromString('kit/fonts/corp-b.woff2', $woff2());
        $zip->addFromString('kit/stylesheet.css', "/* kit */\n@font-face{font-family:'Corp Text';src:url('fonts/corp-a.woff2?v=1') format('woff2');font-weight:300;font-style:normal}\n"
            . "@font-face{font-family:'Corp Text';src:url(fonts/corp-b.woff2) format('woff2');font-weight:bold;font-style:italic}");
        $zip->addFromString('kit/LICENSE.txt', 'Webfont license for example.org');
        $zip->addFromString('kit/demo.html', '<p>demo</p>');
        $zip->addFromString('__MACOSX/kit/._corp-a.woff2', 'x');
        $zip->close();

        $r = CustomFonts::add(['kit.zip' => $zipFile]);
        self::assertTrue($r['ok'], $r['message']);
        $f = Fonts::get('corp-text');
        self::assertNotNull($f);
        self::assertSame([300, 700], $f['weights']);
        $css = (string) file_get_contents(Fonts::dir('corp-text/font.css'));
        self::assertStringContainsString('font-style:normal;font-weight:300;font-display:swap;src:url(corp-a.woff2) format("woff2")', $css);
        self::assertStringContainsString('font-style:italic;font-weight:700;font-display:swap;src:url(corp-b.woff2) format("woff2")', $css);
        self::assertStringNotContainsString('kit', $css, 'uploaded CSS is never delivered');
        self::assertSame('Webfont license for example.org', trim((string) file_get_contents(Fonts::dir('corp-text/LICENSE.txt'))));
        self::assertNotEmpty($r['warnings'], 'woff2: embedding rights not readable');
        self::assertFileDoesNotExist(Fonts::dir('corp-text/demo.html'));
    }

    public function testVariableAndRejects(): void
    {
        $r = CustomFonts::add(['Brand[wght].woff' => $this->file('v.woff', self::woff(self::tables(['wght' => [100, 900]])))], family: 'Brand Variable');
        self::assertTrue($r['ok'], $r['message']);
        self::assertStringContainsString('font-weight:100 900', (string) file_get_contents(Fonts::dir('brand-variable/font.css')));
        self::assertTrue((bool) (Fonts::get('brand-variable')['variable'] ?? false));

        // a woff named .ttf is stored as .woff
        $r = CustomFonts::add(['Renamed-Bold.ttf' => $this->file('n.ttf', self::woff(self::tables(['weight' => 700, 'family' => 'Renamed'])))]);
        self::assertTrue($r['ok'], $r['message']);
        self::assertStringContainsString('src:url(renamed-bold.woff) format("woff")', (string) file_get_contents(Fonts::dir('renamed/font.css')));

        // restricted embedding: nothing stored
        $r = CustomFonts::add(['x.ttf' => $this->file('x.ttf', self::ttf(self::tables(['fsType' => 2, 'family' => 'Closed Sans'])))]);
        self::assertFalse($r['ok']);
        self::assertNull(Fonts::get('closed-sans'));

        self::assertFalse(CustomFonts::add(['evil.ttf' => $this->file('evil.ttf', '<?php echo 1;')])['ok']);
        self::assertFalse(CustomFonts::add(['readme.txt' => $this->file('r.txt', 'hi')])['ok'], 'no font file');
        self::assertSame([], glob(Fonts::dir('.tmp-*')) ?: []);
    }
}
