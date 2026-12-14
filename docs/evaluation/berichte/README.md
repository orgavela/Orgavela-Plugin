# Prüfberichte zu E4

Diese Dateien sind die vollständigen Berichte der einzelnen Prüfungen, auf denen [E4_PRS_BRANCHES.md](../E4_PRS_BRANCHES.md) beruht. Maßgeblich für Urteile und Schweregrade ist das Strang-Dokument; dort sind abweichende Einstufungen zwischen den Prüfungen benannt und aufgelöst.

| Datei | Gegenstand | Geprüfter Stand |
|---|---|---|
| [E4_M3.md](E4_M3.md) | M3-01 bis M3-10 | `4fb50cb` (PR 62) |
| [E4_M4.md](E4_M4.md) | M4-01 bis M4-09 | `027af05` |
| [E4_M5.md](E4_M5.md) | M5-01 bis M5-10 | `027af05` |
| [E4_M6.md](E4_M6.md) | M6-01 bis M6-10 | `027af05` (PR 6) |
| [E4_P4.md](E4_P4.md) | P4-Kette und Cron-Nachweise | `da3538b`, `630a62c` |
| [E4_SEC.md](E4_SEC.md) | unabhängige Zweitprüfung des zusammengeführten Stands | `main` `8631d5e` plus Produktcode von `027af05` |

Hinweise zum Lesen:

- Die Befundnummern in den Berichten sind die der jeweiligen Prüfung („Befund 1“, „B1“). Das Strang-Dokument führt sie einheitlich als F3-…, F4-…, F5-…, F6-…, P4-F… und Z4-….
- Pfade, die mit `/tmp/` beginnen, bezeichnen Wegwerf-Verzeichnisse der Evaluation. Sie bestehen nicht mehr. Die Probetests daraus liegen unter [`../probes/e4/`](../probes/e4/).
- Die Berichte sind unverändert abgelegt, mit einer Ausnahme: Ein genauer Hostname außerhalb des Projekts wurde durch eine allgemeine Angabe ersetzt.
- Alle Tests liefen mit synthetischen Daten in Wegwerf-Containern. Auf orgavela.com wurde nichts geprüft und nichts verändert.
