<?php

namespace Klxm\Fonts;

use Override;
use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Backend\Controller;
use Redaxo\Core\Backend\ExtensionPoint\BackendPageChecked;
use Redaxo\Core\Backend\Page;
use Redaxo\Core\Core;
use Redaxo\Core\ExtensionPoint\Extension;
use Redaxo\Core\Translation\I18n;
use Redaxo\Core\View\Asset;

/**
 * Fonts from the Google Fonts collection, self-hosted: installed on demand through klxm/proxy, users register with
 * #[AsFontUsage]; management as a subpage of System (admins).
 */
final class FontsAddon extends Addon
{
    #[Override]
    public function install(): void
    {
        // fonts the users need (e.g. after a deploy) – never fails, missing fonts fall back to the stack
        Fonts::syncQuietly();
    }

    #[Override]
    public function boot(): void
    {
        if (!Core::isBackend() || null === Core::getUser()) {
            return;
        }
        // live preview of the fonts: only on System › Fonts
        Extension::register(BackendPageChecked::class, function (): void {
            if ('system/fonts' === Controller::getCurrentPage()) {
                Asset::addCssFile($this->getAssetsUrl('preview.css'));
                Asset::addJsFile($this->getAssetsUrl('preview.js'));
            }
        });
    }

    #[Override]
    public function getPages(): iterable
    {
        Controller::getPageObject('system')?->addSubpage(
            new Page('fonts', I18n::msg('fonts_title'))->setSubPath($this->getPath('pages/system.fonts.php')),
        );

        return [];
    }
}
