# AGENTS.md – Regeln für Beiträge (Menschen und KI)

**klxm/fonts** – selbst gehostete Google Fonts für REDAXO 6, Basis-AddOn für andere AddOns (Composer-Abhängigkeit).
Lädt nur über klxm/proxy (Quelle `fonts`, nur Server).

## Aufbau

- `src/Fonts.php` – öffentliche API: Katalog, Suche, Installieren, Entfernen, Aufräumen, `ensure`, `sync`, `options`.
- `src/CustomFonts.php` – eigene Schriften (Upload, ZIP, CSS lesen); `src/FontFile.php` – Format, Tabellen und
  Web-Prüfung einer Schriftdatei (`@internal`).
- `src/AsFontUsage.php`, `src/FontUsage.php` – Anmeldung der Nutzer; `src/Usages.php` – ClassDiscovery (`@internal`).
- `src/FontsProxySource.php` – Proxy-Quelle `fonts`; `src/Api/PreviewApi.php` – Vorschaudatei (nur Admins).
- `pages/system.fonts.php` + `assets/preview.*` – Unterseite von System; `src/Command/` – Konsole `fonts:*`.
- `tests/` – PHPUnit ohne REDAXO (MockHttpClient hinter dem echten Proxy).

## Regeln

- Stil des Cores (`Redaxo\PhpCsFixerConfig\Config::redaxo6()`), Backend nur mit Komponenten des Cores, keine
  Inline-Styles oder -Skripte (Backend-CSP).
- Nie Dateien vom Browser bei Dritten laden lassen; nur freie Lizenzen; jede Datei prüfen.
- Texte nur über `lang/de_de.lang` und `lang/en_gb.lang`; Konsole englisch.
- Code-Kommentare und Commits englisch, CHANGELOG/README deutsch (README.en.md englisch).
- Tags nie verschieben, Version hochzählen (`1.0.0-beta.N`), Release nur mit Freigabe.

## Prüfen vor dem Commit

- `vendor/bin/phpunit -c phpunit.dist.xml`, `vendor/bin/phpstan analyse -c phpstan.dist.neon` (PHP 8.5).
- In einer Testinstallation: System › Schriften hell und dunkel, Suche mit Vorschau, `fonts:list`.
