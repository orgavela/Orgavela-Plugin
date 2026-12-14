# Änderungsprotokoll

Alle nennenswerten Änderungen an UOP Core (OrgaVela) stehen in dieser Datei. Der Aufbau folgt [Keep a Changelog](https://keepachangelog.com/de/1.1.0/), die Versionsnummern folgen [Semantic Versioning](https://semver.org/lang/de/).

## Regeln

- Die Versionsnummer steht an genau einer Stelle, in `package.json`. `node bin/version.mjs --set <Version>` trägt sie in Plugin-Kopf, Konstante `UOP_CORE_VERSION`, `readme.txt` und `package-lock.json` ein; `node bin/version.mjs --check` läuft in der CI und schlägt fehl, wenn die Stellen voneinander abweichen.
- Erlaubte Formen: `X.Y.Z`, `X.Y.Z-alpha.N`, `X.Y.Z-beta.N`, `X.Y.Z-rc.N`.
- Eine Versionsnummer wird genau einmal veröffentlicht. Ein veröffentlichtes Paket wird nie ersetzt; eine Korrektur bekommt eine neue Nummer.
- Eine Veröffentlichung besteht aus dem Abschnitt in dieser Datei, dem Tag `v<Version>` und einem GitHub-Release mit ZIP-Datei und Prüfsumme. Das erledigt der Workflow [release.yml](.github/workflows/release.yml); er wird von Hand auf `main` gestartet und verweigert die Arbeit, wenn die CI für den Commit nicht grün ist, der Abschnitt fehlt oder das Tag schon existiert.
- Vor einer Veröffentlichung wird die Überschrift „Unveröffentlicht“ per Pull Request in `## [<Version>] – <Datum>` umbenannt und darüber ein neuer, leerer Abschnitt „Unveröffentlicht“ angelegt.
- Ein Release hier ist ein nachvollziehbares Paket, keine Abnahme. Ob eine Version auf der Testseite geprüft oder fachlich abgenommen ist, steht in der Roadmap und im Arbeitsprotokoll.

## [Unveröffentlicht]

Stand auf `main`: `0.2.0-alpha.1`. Für diese Nummer gibt es noch kein Tag und kein Release.

### Hinzugefügt

- Versionswerkzeug `bin/version.mjs`: eine Quelle für die Versionsnummer, Prüfung in der CI.
- Wiederverwendbarer Workflow `build-package.yml`: baut das installierbare Paket zweimal aus demselben Commit, vergleicht beide und gibt Version und SHA-256 aus.
- Workflow `release.yml` für Tag und GitHub-Release (noch nie gelaufen).
- Betriebsart `replace` im SSH-Installationsweg: ersetzt ein vorhandenes, deaktiviertes Plugin auf der Testseite und stellt bei einem Fehler die bisherigen Dateien zurück.
- Standarddateien des Repositorys: `SECURITY.md`, `CONTRIBUTING.md`, Dependabot, Vorlagen für Fehler und Aufgaben.

### Geändert

- Versionsnummer `0.1.0-alpha.2` → `0.2.0-alpha.1` (Begründung unter „Frühere Stände“).
- Beide Installations-Workflows laufen im Repository `orgavela/Orgavela-Plugin` und installieren das Paket, das im selben Lauf aus `main` gebaut wurde. Vorher prüften sie den alten Repository-Namen, liefen deshalb nicht und hätten ein Paket von einem anderen Branch geholt.
- Alle GitHub Actions sind auf Commits festgelegt und auf dem Stand der aktuellen Hauptversionen (`checkout` 7, `setup-node` 7, `upload-artifact` 7, `download-artifact` 8).
- Entwicklungswerkzeuge aktualisiert: PHPUnit 11.5.58, PHPStan 2.4.0, phpstan-wordpress 2.0.5, Playwright 1.66.0. Laufzeit-Abhängigkeiten des Plugins sind unverändert.

### Entfernt

- Die eigene Backup-Pipeline (Skripte, Workflows, Dokumente). Für die Testseite ersetzt der vollständige Reset durch den Betreiber das Backup. Letzter Stand mit diesen Dateien: Commit `3464b48`.

## Frühere Stände ohne Release

Bis zum 14.12.2026 gab es weder Tags noch Releases.

- **`0.1.0-alpha.2`** stand seit Oktober 2026 im Plugin-Kopf von `main`. Das Paket, das im Oktober 2026 für die Testseite gebaut wurde, stammte aber aus Commit `4f2c4df800caf1e5708f05cce9536a7afb34aaa0` auf dem Branch `feat/p4-age-evidence` und nicht aus `main`. Dieselbe Nummer bezeichnete also zwei verschiedene Inhalte. Deshalb zählt `main` seit dem 14.12.2026 mit `0.2.0-alpha.1` neu, und `0.1.0-alpha.2` wird nicht mehr vergeben.
- Der Code der Arbeitspakete M3 bis M6 und P4 liegt auf Branches außerhalb von `main` und kommt versionsweise nach `main` (siehe [Roadmap-Entwurf](docs/evaluation/E7_ROADMAP_1.0.0_ENTWURF.md)).
