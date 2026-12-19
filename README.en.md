# Fonts (klxm/fonts)

Fonts from the Google Fonts collection for REDAXO 6 – **self-hosted**, loaded only once they are needed. The server
fetches catalog and files once through the central proxy [klxm/proxy](https://github.com/KLXM/proxy) (source `fonts`,
server only); browsers of editors and visitors never contact Google, Fontsource or jsDelivr. Compatible with fluid:
kits report their fonts, the style editor finds and loads more.

## Features

- **Search the catalog** with filters (kind, variable only, with italic only) and a **live preview** of each font
  with your own sample text. Preview files come from your own domain and load only when the row is visible.
- **Install**: variable fonts as one file for all weights, otherwise regular and bold; latin and latin-ext. Files go
  to `public/assets/fonts/{id}/` with `font.css` and `LICENSE.txt`. Free licenses only (OFL, Apache, UFL); every file
  is checked (woff2 signature, size).
- **Who needs what**: add-ons and kits report their fonts with `#[AsFontUsage]`. Missing ones are installed on
  `console migrate`, with `fonts:sync` or the button "Install needed fonts".
- **Clean up**: "Remove unused" deletes all fonts nobody reports.
- Page views never load anything: a missing font falls back to the stack until the next sync.

Management under **System › Fonts** (admins only).

## Reporting fonts

```php
#[AsFontUsage('theme', label: 'My theme')]
final class ThemeFonts implements FontUsage
{
    public function fonts(): array
    {
        return ['inter' => ['styles' => ['normal', 'italic']], 'lora' => ['variable' => false, 'weights' => [400, 700]], 'caveat' => true];
    }
}
```

`true` only keeps an installed font (e.g. chosen by an editor).

## Console

`fonts:search`, `fonts:install`, `fonts:list`, `fonts:sync`, `fonts:remove` (`--unused`).

## License

MIT. The fonts keep their own license (`LICENSE.txt` per font).
