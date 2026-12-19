<?php

namespace Klxm\Fonts\Tests;

use Closure;
use Klxm\Fonts\Fonts;
use Klxm\Fonts\FontsProxySource;
use Klxm\Fonts\FontUsage;
use Klxm\Fonts\Usages;
use Klxm\Proxy\Fetcher;
use Klxm\Proxy\Sources;
use Override;
use PHPUnit\Framework\TestCase;
use Redaxo\Core\Filesystem\Dir;
use Redaxo\Core\Filesystem\Path;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function is_file;

/**
 * Fonts with a mock of Fontsource/jsDelivr behind the real proxy.
 * @internal
 */
final class FontsTest extends TestCase
{
    /** @var list<string> */
    private array $requests = [];

    /** @var array<string, array<string, mixed>|true> */
    private static array $uses = [];

    #[Override]
    protected function setUp(): void
    {
        Sources::reset();
        Usages::reset();
        Fonts::reset();
        Dir::delete(Path::addonCache('proxy'));
        Dir::delete(Path::addonData('proxy'));
        Dir::delete(Path::addonData('fonts'));
        Dir::delete(Fonts::dir());
        $this->requests = [];
        self::$uses = [];
        Sources::register(FontsProxySource::NAME, new FontsProxySource());
        Usages::register('test', new class implements FontUsage {
            #[Override]
            public function fonts(): array
            {
                return FontsTest::uses();
            }
        });
        Fetcher::setClient(new MockHttpClient(Closure::fromCallable([$this, 'respond'])));
    }

    #[Override]
    protected function tearDown(): void
    {
        Fetcher::setClient(null);
        Sources::reset();
        Usages::reset();
    }

    /** @return array<string, array<string, mixed>|true> */
    public static function uses(): array
    {
        return self::$uses;
    }

    /** @param array<string, mixed> $options */
    private function respond(string $method, string $url, array $options): MockResponse
    {
        $this->requests[] = $url;
        $json = static fn (mixed $d): MockResponse => new MockResponse((string) json_encode($d), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
        $font = static fn (): MockResponse => new MockResponse('wOF2' . str_repeat("\0", 200), ['http_code' => 200, 'response_headers' => ['content-type' => 'font/woff2']]);

        return match (true) {
            Fonts::API . '/fonts' === $url => $json([
                ['id' => 'inter', 'family' => 'Inter', 'type' => 'google', 'license' => 'OFL-1.1', 'category' => 'sans-serif', 'subsets' => ['latin', 'latin-ext', 'cyrillic'], 'weights' => [100, 400, 700, 900], 'styles' => ['normal', 'italic'], 'variable' => true, 'defSubset' => 'latin'],
                ['id' => 'lora', 'family' => 'Lora', 'type' => 'google', 'license' => 'OFL-1.1', 'category' => 'serif', 'subsets' => ['latin'], 'weights' => [400, 700], 'styles' => ['normal', 'italic'], 'variable' => false, 'defSubset' => 'latin'],
                ['id' => 'closed', 'family' => 'Closed', 'type' => 'google', 'license' => 'Proprietary', 'category' => 'serif', 'subsets' => ['latin'], 'weights' => [400], 'styles' => ['normal']],
                ['id' => 'icons', 'family' => 'Icons', 'type' => 'google', 'license' => 'Apache-2.0', 'category' => 'icons', 'subsets' => ['latin'], 'weights' => [400], 'styles' => ['normal']],
            ]),
            Fonts::API . '/fonts/inter' === $url => $json(['unicodeRange' => ['latin' => 'U+0000-00FF', 'latin-ext' => 'U+0100-024F', 'bad' => '<script>'], 'version' => 'v4', 'npmVersion' => '5.2.1']),
            Fonts::API . '/fonts/lora' === $url => $json(['unicodeRange' => ['latin' => 'U+0000-00FF'], 'version' => 'v1', 'npmVersion' => '5.0.0']),
            Fonts::API . '/variable/inter' === $url => $json(['axes' => ['wght' => ['min' => 100, 'max' => 900, 'default' => 400], 'opsz' => ['min' => 14, 'max' => 32, 'default' => 14]]]),
            str_ends_with($url, '/LICENSE') => new MockResponse("Copyright 2020 The Authors\n\nSIL Open Font License, Version 1.1", ['http_code' => 200, 'response_headers' => ['content-type' => 'text/plain']]),
            str_ends_with($url, '.woff2') => $font(),
            default => new MockResponse('', ['http_code' => 404]),
        };
    }

    public function testCatalogKeepsFreeLicensesOnly(): void
    {
        self::assertSame(['inter', 'lora'], array_keys(Fonts::catalog()));
        self::assertSame('lora', Fonts::search('lo')[0]['id']);
        self::assertSame([], Fonts::search('', 'monospace'));
        self::assertSame(['inter'], array_column(Fonts::search('', '', 10, ['variable' => true]), 'id'));
        self::assertSame(['inter', 'lora'], array_column(Fonts::search('', '', 10, ['italic' => true]), 'id'));
        self::assertSame(['lora'], array_column(Fonts::search('', 'serif', 10, ['italic' => true]), 'id'));
        self::assertSame('inter', Fonts::resolveId('Inter'));
        self::assertNull(Fonts::resolveId('closed'));
    }

    public function testInstallVariable(): void
    {
        $r = Fonts::install('inter', ['variable' => true, 'styles' => ['normal', 'italic']]);
        self::assertTrue($r['ok'], $r['message']);
        self::assertTrue(is_file(Fonts::dir('inter/latin-wght-italic.woff2')));
        self::assertTrue(is_file(Fonts::dir('inter/LICENSE.txt')));
        $css = (string) file_get_contents(Fonts::dir('inter/font.css'));
        self::assertStringContainsString('font-family:"Inter";font-style:italic;font-weight:100 900', $css);
        self::assertStringContainsString('unicode-range:U+0000-00FF', $css);
        self::assertStringNotContainsString('script', $css);
        $f = Fonts::get('inter');
        self::assertNotNull($f);
        self::assertSame('Copyright 2020 The Authors', $f['copyright']);
        self::assertContains(Fonts::CDN . '/fontsource/fonts/inter:vf@latest/latin-ext-wght-normal.woff2', $this->requests);
    }

    public function testInstallStaticWeights(): void
    {
        $r = Fonts::install('lora', ['weights' => [400, 700, 300]]);
        self::assertTrue($r['ok'], $r['message']);
        self::assertSame([400, 700], Fonts::get('lora')['weights'] ?? null);
        self::assertTrue(is_file(Fonts::dir('lora/latin-700-normal.woff2')));
    }

    public function testRejectsNoWoff2AndUnknown(): void
    {
        self::assertFalse(Fonts::install('closed')['ok']);
        self::assertFalse(Fonts::install('../etc')['ok']);
        self::assertFalse(Fonts::isWoff2('<html>' . str_repeat('x', 100)));
    }

    public function testSyncInstallsNeededAndKeepsInstallation(): void
    {
        self::$uses = ['inter' => ['styles' => ['normal']], 'lora' => ['variable' => false, 'weights' => [400]]];
        self::assertSame(['inter', 'lora'], Fonts::missing());
        $res = Fonts::sync();
        self::assertSame('installed', $res['inter']['action']);
        self::assertSame([], Fonts::missing());
        self::assertSame('present', Fonts::sync()['inter']['action']);

        // a larger requirement extends the installation (merged, never shrunk)
        self::$uses['inter'] = ['styles' => ['italic']];
        self::assertSame(['inter'], Fonts::missing());
        self::assertSame('updated', Fonts::sync()['inter']['action']);
        self::assertSame(['normal', 'italic'], Fonts::get('inter')['styles'] ?? null);
    }

    public function testUnusedAndClean(): void
    {
        self::$uses = ['inter' => ['styles' => ['normal']]];
        Fonts::sync();
        Fonts::install('lora');
        self::assertSame(['lora'], Fonts::unused());
        self::assertFalse(Fonts::remove('inter')['ok'], 'in use');

        // "keep" (chosen by an editor) protects an installed font from the cleanup
        self::$uses['lora'] = true;
        self::assertSame([], Fonts::unused());
        self::assertSame([], Fonts::clean());

        unset(self::$uses['lora']);
        self::assertSame(['lora'], Fonts::clean(true));
        self::assertNotNull(Fonts::get('lora'), 'dry run');
        self::assertSame(['lora'], Fonts::clean());
        self::assertNull(Fonts::get('lora'));
        self::assertDirectoryDoesNotExist(Fonts::dir('lora'));
        self::assertNotNull(Fonts::get('inter'));
    }

    public function testOptionsLeaveOutDeclaredFonts(): void
    {
        Fonts::install('inter');
        Fonts::install('lora');
        $o = Fonts::options(['inter']);
        self::assertSame([Fonts::PREFIX . 'lora'], array_keys($o));
        self::assertStringStartsWith('"Lora", ui-serif', (string) $o[Fonts::PREFIX . 'lora']['stack']);
    }

    public function testPreviewFileFromProxyCache(): void
    {
        $file = Fonts::previewFile('lora');
        self::assertNotNull($file);
        self::assertStringStartsWith('wOF2', (string) file_get_contents($file));
        self::assertContains(Fonts::CDN . '/fontsource/fonts/lora@latest/latin-400-normal.woff2', $this->requests);
        // static copy: served without PHP from now on
        self::assertSame(Fonts::dir('_preview/lora.woff2'), $file);
        self::assertStringEndsWith('fonts/_preview/lora.woff2', Fonts::previewUrl('lora'));
        Fonts::clean();
        self::assertFileDoesNotExist(Fonts::dir('_preview/lora.woff2'), 'clean() drops the samples');
        self::assertNull(Fonts::previewFile('closed'));
        self::assertNull(Fonts::previewFile('../x'));
    }

    public function testSpecMergeCovers(): void
    {
        $a = Fonts::spec(['fontsource' => 'inter', 'axis' => 'opsz']);
        $b = Fonts::spec(['fontsource' => 'inter', 'styles' => ['normal', 'italic'], 'axis' => 'soft', 'weights' => [300]]);
        self::assertNotNull($a);
        self::assertNotNull($b);
        $m = Fonts::mergeSpec($a, $b);
        self::assertSame(['normal' => 'full', 'italic' => 'soft'], $m['axis']);
        self::assertSame([300, 400, 700], $m['weights']);
        self::assertTrue(Fonts::covers($m, $a));
        self::assertTrue(Fonts::covers($m, $b));
        self::assertFalse(Fonts::covers($a, $b));
        self::assertNull(Fonts::spec(['fontsource' => 'Bad Id']));
    }
}
