# E0 – Vorbereitung

**Stand:** 14.12.2026 | **Geprüfter Commit:** `main` = `8631d5e`

## Übersicht

| ID | Aufgabe | Stand |
|---|---|---|
| E0-01 | Testumgebung | **erledigt** |
| E0-02 | Eigener Zugang zu orgavela.com | wartet auf den Betreiber (IONOS-Störung) |
| E0-03 | CI-Grundgesundheit | **erledigt** – PR #82 gemergt, `main` grün |
| E0-04 | Reset-Verfahren festlegen und erproben | Reset durch den Betreiber am 14.12.2026 erfolgt; unabhängige Prüfung und Runbook stehen aus |
| E0-05 | Mail-Abfang auf der Testseite | entschieden (Must-Use-Plugin über `pre_wp_mail`); Umsetzung zusammen mit E6 |
| E0-06 | Evaluationsablage | **erledigt** – dieses Verzeichnis |
| E0-07 | Read-only-Audit an den Reset anpassen | analysiert; Umsetzung, sobald der Zustand der Seite bekannt ist |

## E0-01 Testumgebung

**Ergebnis:** Alle Prüfungen der CI lassen sich jetzt auch lokal für einen beliebigen Commit ausführen.

| Prüfung | Ergebnis auf `8631d5e` |
|---|---|
| `composer validate --strict`, `composer audit` | gültig, keine Sicherheitsmeldungen |
| phpcs (WordPress Coding Standards) | ohne Befund |
| PHPStan | ohne Fehler |
| Unit-Tests | 19 Tests, 5.168 Assertions, grün |
| Integrationstests | 23 Tests, 199 Assertions, grün auf PHP 8.3.37, MariaDB 10.11 und **WordPress 7.2** |
| Aktivierung und Deaktivierung per WP-CLI | erfolgreich auf WordPress 7.2 |
| `npm ci`, `npm audit --audit-level=high`, ESLint, Schema-Manifest-Prüfung, Build | grün, 0 Schwachstellen |
| CI auf GitHub ([Run 49294283510](https://github.com/orgavela/Orgavela-Plugin/actions/runs/49294283510)) | `quality`, 6 Integrationskombinationen (PHP 8.3/8.4/8.5 × MySQL 8.0/MariaDB 10.11), `artifact-smoke` und CircleCI grün |

**Wie es gelöst wurde:**

- **Composer:** Die Arbeitsumgebung blockiert GitHub-Archive fremder Repositories, erlaubt aber Git über HTTPS. 35 von 36 Paketen lassen sich mit `--prefer-source` installieren. Nur `phpstan/phpstan` hat im Lockfile keine Git-Quelle. `scripts/evaluation/composer-prime.py` holt genau den gesperrten Commit per Git aus dem offiziellen Repository und legt ihn in den Composer-Cache.
- **Integration:** `scripts/evaluation/uop-itest.sh` startet eine Wegwerf-Datenbank und ein WordPress aus den offiziellen Docker-Images, installiert WordPress, bindet den Plugin-Ordner ein und führt die Tests aus. Danach wird alles entfernt.

**Nebenbefund:** Das aktuelle offizielle WordPress-Image enthält WordPress **7.2**. Die CI prüft 6.9 und 7.1.4, `readme.txt` nennt „Tested up to: 7.1.1“. Die lokalen Tests laufen auf 7.2 grün. Die CI-Matrix und die Angabe in `readme.txt` sollten nachgezogen werden (siehe E3).

## E0-07 Read-only-Audit nach dem Reset

Das tägliche Audit setzt den Zustand vor dem Reset fest voraus:

| Stelle | Annahme |
|---|---|
| `scripts/ci/orgavela-readonly-audit.sh`, Zeilen 76–86 | Das Verzeichnis `wp-content/plugins/uop-core` muss existieren, sonst Abbruch mit Code 21. |
| dieselbe Datei, Zeilen 90–95 | Die Plugin-Version muss genau `0.1.0-alpha.2` sein, sonst Abbruch mit Code 24. |
| dieselbe Datei, Zeile 348, und `scripts/ci/orgavela-cron-status-evaluate.sh`, Zeile 22 | Die Auswertung akzeptiert nur `alpha2`. |
| dieselbe Datei, ab Zeile 284 | Die Diagnose lädt `uop-core/vendor/autoload.php`. |

**Folge:** Nach dem Reset wird jeder geplante Lauf rot, solange das Plugin nicht wieder in genau dieser Version installiert ist. Das ist kein Fehler des Plugins.

**Geplante Anpassung:**

1. Der erwartete Zustand wird ausdrücklich festgelegt, als Feld in `.github/audit-requests/orgavela-readonly.json`. Erlaubte Werte: „UOP nicht installiert“ oder eine genau benannte Version.
2. Die Identitätsprüfung des Ziels (`home` = `https://orgavela.com`) bleibt die erste Prüfung und hängt nicht mehr vom Plugin-Verzeichnis ab.
3. Ohne installiertes UOP prüft das Audit nur Ziel, WordPress-Cron und Erreichbarkeit. Die UOP-spezifischen Prüfungen entfallen dann ausdrücklich und nicht stillschweigend.
4. Ein Zustand, der vom erwarteten abweicht, bleibt rot.
5. Die Offline-Tests des Auswerters (`orgavela-cron-evaluator-tests.sh`) bekommen Fälle für beide Zustände.

Die Änderung wird erst umgesetzt, wenn die Seite wieder erreichbar und ihr Zustand nach dem Reset bekannt ist. Vorher ließe sich nicht prüfen, ob das Audit auf dem echten Zustand grün wird.

## Offene Punkte für den Betreiber

- Eigener OrgaVela-Zugang, sobald die IONOS-Störung behoben ist (E0-02).
- Kurze Angabe, wie der Reset ausgelöst wurde und welcher Zustand danach gilt (WordPress-Version, Theme, Plugins). Daraus entsteht das Reset-Runbook (E0-04).
