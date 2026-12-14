# Evaluation UOP Core / OrgaVela – Ablage

Hier liegen die Ergebnisse der Evaluation nach dem [Evaluationsplan](../project/EVALUATION_PLAN_1.0.0.md). Die Evaluation bewertet den vorhandenen Stand neu und bereitet die Roadmap bis 1.0.0 vor. Die Evaluation ist abgeschlossen. Seit der Freigabe am 14.12.2026 (D3) sind die [Roadmap](../ROADMAP.md) und der [Status](../STATUS.md) die maßgeblichen Quellen; die früheren Plandateien liegen im [Archiv](../archive/2026/README.md). Die Dokumente hier beschreiben den Stand, zu dem sie geschrieben wurden; Verweise darin auf die früheren Plandateien zeigen auf deren alten Ort.

## Stand der Stränge

| Strang | Dokument | Stand |
|---|---|---|
| E0 Vorbereitung | [E0_VORBEREITUNG.md](E0_VORBEREITUNG.md) | teilweise erledigt; E0-02, E0-04, E0-05 und E0-07 warten auf die Testseite |
| E1 Repository-Organisation | [E1_REPO_ORGANISATION.md](E1_REPO_ORGANISATION.md), Zähltabellen in [inventar/](inventar/) | abgeschlossen; Aufräumliste nach D2 in Umsetzung, siehe [D2_UMSETZUNG.md](D2_UMSETZUNG.md) |
| E2 Spezifikation und Scope | [E2_SCOPE.md](E2_SCOPE.md) | abgeschlossen; D1 am 14.12.2026 entschieden; zehn Fragen zum Einsatz noch offen |
| E3 `main` (M0–M2) | [E3_MAIN_M0_M2.md](E3_MAIN_M0_M2.md), Belege in [probes/](probes/) | abgeschlossen: 9 übernehmen, 14 überarbeiten, 1 neu |
| E4 PRs und Branches (M3–M6, P4, Betrieb) | [E4_PRS_BRANCHES.md](E4_PRS_BRANCHES.md), Prüfberichte in [berichte/](berichte/), Belege in [probes/e4/](probes/e4/) | abgeschlossen: 10 übernehmen, 29 überarbeiten; unabhängige Zweitprüfung liegt vor; D2 am 14.12.2026 entschieden |
| D2 Umsetzung | [D2_UMSETZUNG.md](D2_UMSETZUNG.md) | Pull Requests geschlossen, Backup-Pipeline entfernt, Installationsweg und Versionierung umgestellt; **drei Schritte beim Betreiber** (Tags und Branches, Einstellungen) |
| E5 Betrieb (O01–O12) | [E5_BETRIEB.md](E5_BETRIEB.md) | abgeschlossen |
| E6 Live auf der Testseite | [E6_TESTSEITE.md](E6_TESTSEITE.md) | Bestandsaufnahme der Umgebung liegt vor (Roadmap 0.2-C, nur gelesen); das Plugin selbst ist geprüft im [Abnahmebericht zu 0.2.0](../operations/abnahme-0.2.0-testseite.md) |
| E7 Synthese und Roadmap | [Roadmap](../ROADMAP.md) | vom Betreiber am 14.12.2026 freigegeben (D3); seitdem die gültige Planquelle unter `docs/ROADMAP.md`; E6 ist eingeflossen |

**Gesamtergebnis:** Von 71 Paketen sind 63 bewertet (19 übernehmen, 43 überarbeiten, 1 neu) und 8 nicht begonnen. Kein Befund ist kritisch, 20 sind hoch.

Die maschinenlesbare Urteilstabelle ist [`verdicts.json`](verdicts.json). Die frühere Zähldatei `V1_PROGRESS.json` ist mit D3 durch [`status.json`](../status.json) abgelöst.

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
