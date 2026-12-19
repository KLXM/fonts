# Schriften (klxm/fonts)

Schriften aus der Google-Fonts-Sammlung und eigene Schriften für REDAXO 6 – **selbst gehostet**, geladen erst, wenn sie gebraucht werden.
Der Server holt Katalog und Dateien einmal über den zentralen Proxy [klxm/proxy](https://github.com/KLXM/proxy)
(Quelle `fonts`, nur Server); Browser von Redaktion und Besuchern haben nie Kontakt zu Google, Fontsource oder
jsDelivr. Kompatibel mit fluid: Kits melden ihre Schriften, der Style-Editor findet und lädt weitere.

![System › Schriften](docs/bilder/system-fonts.png)

## Was es kann

- **Katalog durchsuchen** mit Filtern (Art, nur variable Schriften, nur mit Kursiv) und **Live-Vorschau** jeder
  Schrift mit eigenem Probetext. Ohne Suchbegriff wechseln sich die Arten ab (Serifenlos, Serifen, Auffällig,
  Handschrift, Festbreite), damit die Unterschiede sofort sichtbar sind. Vorschaudateien kommen von der eigenen
  Domain und laden erst, wenn die Zeile sichtbar ist; nach dem ersten Abruf liegen sie als statische Datei unter
  `assets/fonts/_preview/` und kommen ohne PHP.
- **Installieren**: variable Schriften als eine Datei für alle Stärken, sonst Normal und Fett; Zeichensätze Latein
  und Latein erweitert. Dateien liegen unter `public/assets/fonts/{id}/` mit `font.css` (`@font-face`,
  `font-display: swap`, `unicode-range`) und `LICENSE.txt`. Nur freie Lizenzen (OFL, Apache, UFL), jede Datei wird
  geprüft (woff2-Signatur, Größe).
- **Wer braucht was**: AddOns und Kits melden ihre Schriften mit `#[AsFontUsage]`. Fehlende werden bei
  `console migrate`, mit `fonts:sync` oder dem Knopf „Benötigte Schriften installieren“ geladen; eine größere
  Anforderung (z. B. Kursiv dazu) erweitert die Installation.
- **Eigene Schriften hochladen** (z. B. eine lizenzierte Hausschrift): woff2, woff, ttf oder otf – einzeln, mehrere
  oder als ZIP (Webfont-Kit). Eine CSS-Datei braucht es nicht: Stärke, Stil, variable Achse, Name und Copyright
  werden aus den Dateien gelesen (bei woff2 aus dem Dateinamen, z. B. `Marke-SemiBoldItalic.woff2`), die
  `@font-face`-Regeln schreibt das AddOn selbst. Liegt eine CSS-Datei bei, gelten ihre Angaben – ausgeliefert wird
  sie nie. Mehrere Formate eines Schnitts landen in einer Regel (woff2 zuerst).
- **Web-Prüfung** jeder hochgeladenen Datei: echtes Schriftformat (Signatur), vollständiger Container, nötige
  Tabellen und Umrisse, Unicode-Zuordnung (Symbolschriften fallen durch), Einbettungsrechte des Herstellers (OS/2
  `fsType` „Restricted“ wird abgelehnt). Hinweise bei unkomprimierten oder sehr großen Dateien. Die Web-Lizenz
  bestätigt, wer hochlädt; der Lizenztext landet als `LICENSE.txt` neben der Schrift.
- **Aufräumen**: „Nicht verwendete entfernen“ löscht alle Katalog-Schriften, die niemand meldet, und die
  zwischengespeicherten Vorschauen. Eigene Schriften bleiben, bis sie einzeln entfernt werden; Abgleich und
  Katalog ersetzen sie nie.
- Seitenaufrufe laden nie etwas nach: Fehlt eine Schrift, gilt bis zum Abgleich die Ersatzschrift.

Verwaltung unter **System › Schriften** (nur Admins).

### In fluid

Im Style-Editor von [fluid](https://github.com/KLXM/fluid) öffnet die Lupe neben jedem Schrift-Feld ein Overlay:
Suche im ganzen Katalog mit denselben Filtern und Live-Vorschau mit eigenem Probetext. Ein Klick lädt die Schrift,
danach ist sie in allen Schrift-Feldern wählbar. Die Schriften der Kits meldet fluid selbst (`#[AsFontUsage('fluid')]`).

![Schriftsuche im Style-Editor von fluid](docs/bilder/fluid-font-search.png)

## Schriften melden

```php
use Klxm\Fonts\AsFontUsage;
use Klxm\Fonts\FontUsage;

#[AsFontUsage('theme', label: 'Mein Theme')]
final class ThemeFonts implements FontUsage
{
    public function fonts(): array
    {
        return [
            // installieren (Standard: variabel, aufrecht, latin + latin-ext)
            'inter' => ['styles' => ['normal', 'italic']],
            'lora' => ['variable' => false, 'weights' => [400, 700]],
            // nur behalten (z. B. von der Redaktion gewählt), nicht selbst installieren
            'caveat' => true,
        ];
    }
}
```

Angaben je Schrift: `styles` (`normal`, `italic`), `variable` (Standard `true`), `weights` (bei statischen
Schriften, Standard 400 und 700), `subsets` (Standard `latin`, `latin-ext`), `axis` (Achsen-Datei variabler
Schriften, z. B. `opsz`; Standard `wght`).

## Im eigenen Code

```php
use Klxm\Fonts\Fonts;

Fonts::ensure(['inter' => ['styles' => ['normal']]]);   // installieren, falls nötig
if ($font = Fonts::get('inter')) {
    echo '<link rel="stylesheet" href="' . Fonts::cssUrl('inter') . '">';
    $stack = Fonts::stack($font);   // "Inter", ui-sans-serif, system-ui, …
}
Fonts::options();   // installierte Schriften für eigene Auswahllisten ("installed:{id}" => label, stack, href)

// eigene Schrift aus Dateien (Pfade), mit Web-Prüfung
$r = \Klxm\Fonts\CustomFonts::add(['Marke-Regular.woff2' => $path1, 'Marke-Bold.woff2' => $path2], 'Marke Sans');
$r['ok'];        // false: $r['message'] nennt den Grund
$r['warnings'];  // Hinweise, z. B. unkomprimiertes TTF
```

## Konsole

```bash
php bin/console fonts:search grotesk [--category=serif]
php bin/console fonts:install "Space Grotesk" [--variable] [--italic] [--weights=400,700]
php bin/console fonts:add --rights [--family="Marke Sans"] [--category=serif] [--license="…"] marke/*.woff2 | kit.zip
php bin/console fonts:list
php bin/console fonts:sync [--dry-run]
php bin/console fonts:remove <id> [--force] | --unused [--dry-run]
```

## Installation

```bash
composer require klxm/fonts
php bin/console migrate
```

Verlangt REDAXO 6 und klxm/proxy.

## Lizenz

MIT. Die Schriften selbst stehen unter ihrer eigenen Lizenz (`LICENSE.txt` je Schrift).
