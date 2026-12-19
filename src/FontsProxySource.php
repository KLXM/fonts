<?php

namespace Klxm\Fonts;

use Klxm\Proxy\AsProxySource;
use Klxm\Proxy\ProxyRequest;
use Klxm\Proxy\ProxySource;
use Klxm\Proxy\ProxySourceBuilder;
use Override;
use Redaxo\Core\Translation\I18n;

use const PHP_URL_PATH;

/**
 * Source "fonts" of the central proxy (klxm/proxy), server only: catalog and files of the Google Fonts collection
 * via Fontsource (API + jsDelivr), fallback Google Fonts CSS2. Neither editors nor visitors ever contact these hosts –
 * {@see Fonts} installs the files into assets/fonts/ and the website serves them itself.
 *
 * @internal
 */
#[AsProxySource(self::NAME, label: 'Google Fonts')]
final class FontsProxySource implements ProxySource
{
    public const string NAME = 'fonts';

    /** Google sends woff2 only to current browsers */
    private const string GOOGLE_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

    #[Override]
    public function configure(ProxySourceBuilder $s): void
    {
        $s->serverOnly()
            ->allow(
                Fonts::API . '/',
                Fonts::CDN . '/fontsource/fonts/',
                Fonts::CDN . '/npm/@fontsource/',
                'https://fonts.googleapis.com/css2',
                'https://fonts.gstatic.com/s/',
            )
            ->label(I18n::msg('fonts_proxy_label'))
            ->description(I18n::msg('fonts_proxy_description'))
            ->types('application/json', 'font/', 'application/font', 'application/x-font', 'text/css', 'text/plain')
            ->maxBytes(8 * 1024 * 1024)
            // font files never change under their address (version in the path or "latest" of a fixed release),
            // catalog and details once a day
            ->ttl(static fn (string $url): int => str_ends_with((string) parse_url($url, PHP_URL_PATH), '.woff2') ? 30 * 86400 : 86400)
            ->maxAge(30)
            ->maxSize(200)
            ->request(static fn (string $url): ProxyRequest => str_starts_with($url, 'https://fonts.googleapis.com/')
                ? new ProxyRequest($url, headers: ['User-Agent' => self::GOOGLE_UA, 'Accept' => 'text/css'], timeout: 15)
                : new ProxyRequest($url, timeout: 20));
    }
}
