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
