# Fonts (klxm/fonts)

Fonts from the Google Fonts collection for REDAXO 6 – **self-hosted**, loaded only once they are needed. The server
fetches catalog and files once through the central proxy [klxm/proxy](https://github.com/KLXM/proxy) (source `fonts`,
server only); browsers of editors and visitors never contact Google, Fontsource or jsDelivr. Compatible with fluid:
kits report their fonts, the style editor finds and loads more.

![System › Fonts](docs/bilder/system-fonts.png)

## Features

- **Search the catalog** with filters (kind, variable only, with italic only) and a **live preview** of each font
  with your own sample text. Preview files come from your own domain and load only when the row is visible; after
  the first fetch they are static files under `assets/fonts/_preview/`, served without PHP.
- **Install**: variable fonts as one file for all weights, otherwise regular and bold; latin and latin-ext. Files go
  to `public/assets/fonts/{id}/` with `font.css` and `LICENSE.txt`. Free licenses only (OFL, Apache, UFL); every file
  is checked (woff2 signature, size).
- **Who needs what**: add-ons and kits report their fonts with `#[AsFontUsage]`. Missing ones are installed on
  `console migrate`, with `fonts:sync` or the button "Install needed fonts".
- **Upload own fonts** (e.g. a licensed corporate typeface): woff2, woff, ttf or otf – single, several or as a ZIP
  (webfont kit). No CSS file needed: weight, style, variable axis, name and copyright are read from the files (for
  woff2 from the file name, e.g. `Brand-SemiBoldItalic.woff2`), the add-on writes the `@font-face` rules itself. If a
  CSS file is included, its rules apply – it is never delivered.
- **Web check** of every uploaded file: real font format, intact container, required tables and outlines, Unicode
  mapping (symbol fonts fail), the vendor's embedding rights (OS/2 `fsType` "Restricted" is rejected). Notes for
  uncompressed or very large files. The uploader confirms the web license; the license text is stored as
  `LICENSE.txt`.
- **Clean up**: "Remove unused" deletes all catalog fonts nobody reports and the cached previews. Own fonts stay
  until removed one by one; sync and catalog never replace them.
- Page views never load anything: a missing font falls back to the stack until the next sync.

Management under **System › Fonts** (admins only).

### In fluid

The style editor of [fluid](https://github.com/KLXM/fluid) opens an overlay from the magnifier next to every font field:
search the whole catalog with the same filters and a live preview with your own sample text. One click loads the font, then
it can be chosen in all font fields. fluid reports the fonts of its kits itself (`#[AsFontUsage('fluid')]`).

![Font search in the style editor of fluid](docs/bilder/fluid-font-search.png)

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

`fonts:search`, `fonts:install`, `fonts:add` (own font from files or a ZIP, `--rights`), `fonts:list`, `fonts:sync`,
`fonts:remove` (`--unused`).

## License

MIT. The fonts keep their own license (`LICENSE.txt` per font).
