# Probetests der Evaluation

Diese Dateien sind Belege, keine Regressionstests. Sie wurden während der Evaluation geschrieben, um Aussagen in den Strang-Dokumenten mit einem ausgeführten Test zu belegen.

- Sie laufen **nicht** in der CI und sind nicht Teil des Plugin-Pakets.
- Ein Teil der Tests **schlägt absichtlich fehl**: Die Behauptung im Test beschreibt, was die Spezifikation verlangt, und der Fehlschlag weist den Mangel nach. Tests mit dem Vermerk `CONTROL` prüfen korrektes Verhalten und sind grün.
- Alle Daten sind synthetisch (`@example.invalid`, zufällige Namen).
- Stand der Dateien: der im jeweiligen Strang-Dokument genannte Commit. Nach Korrekturen im Code können sie veralten.

## Ausführen

In einem Wegwerf-Worktree des genannten Commits die Datei nach `tests/Unit/` oder `tests/Integration/` kopieren, Klassennamen und Dateinamen angleichen und dann starten:

```bash
php vendor/bin/phpunit --filter Probe
```

```bash
bash scripts/evaluation/uop-itest.sh <worktree> mariadb:10.11 probe -- sh -c 'php vendor/bin/phpunit -c phpunit.integration.xml --filter Probe'
```

Wird ein Befund in der Umsetzung behoben, gehört der passende Test als regulärer Regressionstest nach `tests/`.

## Inhalt

| Ordner | Gehört zu | Dateien |
|---|---|---|
| `e3/` | [E3](../E3_MAIN_M0_M2.md), `main` @ `8631d5e` | Proben zu M0–M2 und zur unabhängigen Zweitprüfung |
| `e4/M3ProbeTest.php`, `e4/m3-domain-probe.php` | [E4](../E4_PRS_BRANCHES.md), Abschnitt 3.2, Stand `4fb50cb` | 11 Integrationsproben, 75 Einzelfälle für Bedingungen und Felder |
| `e4/M4ProbeTest.php`, `e4/M4Probe2Test.php`, `e4/m4-parallel/` | Abschnitt 3.3, Stand `027af05` | 14 Tests und 15 Szenarien mit parallelen Prozessen |
| `e4/M5ProbeTest.php`, `e4/m5-concurrency.php` | Abschnitt 3.4, Stand `027af05` | 15 Tests, Widerruf unter zwölf parallelen Prozessen |
| `e4/M6ProbeTest.php` | Abschnitt 3.5, Stand `027af05` | 164 REST-Aufrufe mit echten Rollen am gebooteten Plugin |
| `e4/P4ProbeTest.php` | Abschnitt 4, Stand `da3538b` | 12 Tests |
| `e4/SecProbeTest.php`, `e4/sec/` | Abschnitt 3.6, `main` plus Produktcode von `027af05` | 9 Tests, 30 gleichzeitige Gastanfragen |

Die Dateien in `e4/m4-parallel/` und `e4/sec/` gehören nach `tests/Fixtures/`; ihre Namen dort stehen im jeweiligen Prüfbericht unter [`../berichte/`](../berichte/).
