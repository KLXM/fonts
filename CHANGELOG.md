# Changelog

## 1.0.0-beta.1 – unveröffentlicht

- Erste Fassung: Schriften aus der Google-Fonts-Sammlung suchen (Filter, Live-Vorschau), installieren und selbst
  ausliefern; Abruf nur über klxm/proxy (Quelle `fonts`). Verwaltung unter *System › Schriften*.
- AddOns und Kits melden ihre Schriften mit `#[AsFontUsage]`; fehlende werden bei `console migrate` und mit
  `fonts:sync` installiert, nicht verwendete lassen sich entfernen.
- Konsole: `fonts:search`, `fonts:install`, `fonts:list`, `fonts:sync`, `fonts:remove`.
