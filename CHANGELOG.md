# Changelog

## 1.0.0-beta.1 – unveröffentlicht

- An den REDAXO-Core angepasst (#6892, typisierte Extension Points des Backend-Layouts): die Vorschau unter System › Schriften hängt an `BackendPageChecked`. **Verlangt** REDAXO-Core 6.x ab #6892.
- Erste Fassung: Schriften aus der Google-Fonts-Sammlung suchen (Filter, Live-Vorschau), installieren und selbst
  ausliefern; Abruf nur über klxm/proxy (Quelle `fonts`). Verwaltung unter *System › Schriften*.
- AddOns und Kits melden ihre Schriften mit `#[AsFontUsage]`; fehlende werden bei `console migrate` und mit
  `fonts:sync` installiert, nicht verwendete lassen sich entfernen.
- **Eigene Schriften** hochladen (woff2, woff, ttf, otf, auch als ZIP) – CSS nicht nötig, Stärke/Stil/Achse werden aus
  den Dateien gelesen; jede Datei wird auf Web-Tauglichkeit geprüft (Format, Tabellen, Unicode, Einbettungsrechte).
  Eigene Schriften ersetzt weder Abgleich noch Aufräumen.
- Vorschauen der Suche liegen nach dem ersten Abruf als statische Dateien vor (schneller, ohne PHP).
- Konsole: `fonts:search`, `fonts:install`, `fonts:add`, `fonts:list`, `fonts:sync`, `fonts:remove`.
