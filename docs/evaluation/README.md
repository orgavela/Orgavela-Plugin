# Evaluation UOP Core / OrgaVela – Ablage

Hier liegen die Ergebnisse der Evaluation nach dem [Evaluationsplan](../project/EVALUATION_PLAN_1.0.0.md). Die Evaluation bewertet den vorhandenen Stand neu und bereitet die Roadmap bis 1.0.0 vor. Maßgebliche Plan- und Statusquellen bleiben bis zur Freigabe der neuen Roadmap [V1_ACCEPTANCE_PLAN.md](../operations/V1_ACCEPTANCE_PLAN.md) und [V1_PROGRESS.json](../operations/V1_PROGRESS.json).

## Stand der Stränge

| Strang | Dokument | Stand |
|---|---|---|
| E0 Vorbereitung | [E0_VORBEREITUNG.md](E0_VORBEREITUNG.md) | teilweise erledigt; E0-02, E0-04, E0-05 und E0-07 warten auf die Testseite |
| E1 Repository-Organisation | folgt | in Arbeit |
| E2 Spezifikation und Scope | folgt | in Arbeit |
| E3 `main` (M0–M2) | folgt | in Arbeit |
| E4 PRs und Branches (M3–M6, P4, Ops) | – | offen |
| E5 Betrieb (O01–O12) | – | offen |
| E6 Live auf orgavela.com | – | wartet auf Zugang |
| E7 Synthese und Roadmap | – | offen |

Die maschinenlesbare Urteilstabelle `verdicts.json` entsteht mit E3.

## Regeln für Befunde

- **Jeder Befund nennt den geprüften Commit** und die erreichte Belegstufe:
  - L0 nur behauptet
  - L1 Code gelesen und gegen die Spezifikation geprüft
  - L2 CI grün auf dem exakten Commit
  - L3 eigene Positiv- und Negativtests reproduziert
  - L4 auf orgavela.com mit synthetischen Daten geprüft
- **Urteile:** ÜBERNEHMEN, ÜBERARBEITEN, NEU, STREICHEN, OFFEN.
- **Schwere:** kritisch, hoch, mittel, niedrig.
- **Aufwand:** S (bis etwa eine halbe Arbeitssitzung), M (etwa eine), L (zwei bis drei), XL (mehr).
- **Öffentliches Repository:** Befunde beschreiben die Schwachstelle und die Korrektur. Sie enthalten keine Zugangsdaten, keine Rohdaten aus WordPress und keine echten Personendaten. Alle Tests laufen mit synthetischen Daten.

### Aufbau eines Paketbefunds

```
### <ID> <Titel>
Urteil: … | Beleg: L… auf <SHA> | Restaufwand: …
Erfüllt: …
Befunde: [Schwere] Beschreibung (Datei:Zeile) → Korrektur
Fehlt zur Definition of Done: …
```

### Aufbau eines PR- oder Branch-Befunds

```
### #<Nr> <Titel> (<Branch> @ <SHA>)
Inhalt: … | Basis und Abstand zu main: … | CI: …
Regressionen gegenüber main: … | Fremdartefakte: …
Empfehlung: weiterführen / neu aufsetzen / schließen / archivieren
```

## Werkzeuge

Die Skripte liegen in [`scripts/evaluation/`](../../scripts/evaluation). Sie gehören nicht zum Plugin-Paket.

| Skript | Zweck |
|---|---|
| `composer-prime.py <Projektordner>` | Füllt den Composer-Cache für Pakete ohne Git-Quelle, wenn eine Umgebung GitHub-Archive blockiert, Git über HTTPS aber erlaubt. Danach funktioniert `composer install --prefer-source`. |
| `uop-itest.sh <Plugin-Ordner> [DB-Image] [Suffix] [-- Befehl]` | Startet ein Wegwerf-WordPress mit Datenbank in Docker, führt die Integrationstests sowie Aktivierung und Deaktivierung aus und räumt danach alles ab. Kein Netzzugriff aus dem Container, nur synthetische Daten. |
