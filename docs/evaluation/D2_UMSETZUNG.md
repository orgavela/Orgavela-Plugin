# D2 – Umsetzung der Betreiberentscheidung

**Stand:** 14.12.2026 (Teil 1 mit PR 84 und Teil 2 mit PR 88 gemergt; die ersten drei Pull Requests von Dependabot gemergt, `main` = `9adce5d`) | **Entscheidung:** Der Betreiber hat D2 am 14.12.2026 wie vorgeschlagen freigegeben ([E4, Abschnitt 6](E4_PRS_BRANCHES.md), [E1, Abschnitt 4](E1_REPO_ORGANISATION.md)).

Dieses Dokument hält fest, was umgesetzt ist, was der Betreiber selbst auslösen muss und was noch offen ist.

## Kernaussage

1. **Erledigt:** PR 81 ist gemergt, 23 überholte Pull Requests sind mit Begründung geschlossen, die Backup-Pipeline ist aus `main` entfernt, die Workflows sind bereinigt, Standarddateien und Sicherheitsrichtlinie sind angelegt. Der Installationsweg läuft im jetzigen Repository und baut sein Paket selbst; die Versionsnummer hat eine einzige Quelle (Abschnitt 6).
2. **Nicht von mir ausführbar:** Tags anlegen, Branches löschen und GitHub-Einstellungen ändern. Die Sitzung, in der ich arbeite, lässt diese drei Dinge nicht zu. Dafür gibt es unten drei kurze Schritte für den Betreiber.
3. **Nichts ist verloren gegangen:** Es wurde kein Branch gelöscht. Alle Stände, aus denen noch Code geholt wird, sind zusätzlich über ihre geschlossenen Pull Requests dauerhaft erreichbar.

## 1. Was umgesetzt ist

| Schritt | Ergebnis | Beleg |
|---|---|---|
| Integrationsweg | Weg C gilt: versionsweise übertragen statt mergen | [E4, Abschnitt 6](E4_PRS_BRANCHES.md) |
| A-05: PR 81 übernehmen | `main` hineingemergt, CI auf dem neuen Stand `93a6991` vollständig grün (neun Prüfungen), gemergt | Merge-Commit `3464b48` |
| A-07: überholte Pull Requests schließen | 23 geschlossen, jeweils mit Begründung als Kommentar: 1, 3, 6, 11, 17, 19, 20, 21, 25, 26, 28, 32, 35, 37–44, 47, 62 | Kommentare in den Pull Requests |
| A-06: Backup-Pipeline entfernen | 63 Skripte, 26 Dokumente, zwei Dateien unter `.github/backup/`, die Workflows `pgp05-offline-regression` und `orgavela-restore-rehearsal` samt Skript `orgavela-synthetic-restore.sh` | letzter Stand davor: `3464b48` |
| A-10: Workflows bereinigen | `o09-circleci-bootstrap-check` entfernt; alle Actions auf feste Commits gelegt | siehe Abschnitt 4 zu den beiden Workflows, die bleiben |
| A-02 (Dateien) | `SECURITY.md`, `.github/dependabot.yml` | – |
| A-04: früherer Repository-Name | in `README.md`, `readme.txt` und drei gültigen Betriebsdokumenten ersetzt; `README.md` beschreibt den heutigen Stand | siehe Abschnitt 4 zu `AGENTS.md` |
| A-14 (Dateien) | `CONTRIBUTING.md`, `.github/CODEOWNERS`, Issue-Vorlagen, `.editorconfig` | – |
| A-03: Installationsweg | beide Workflows laufen im jetzigen Repository, bauen das Paket im selben Lauf aus `main` und prüfen dessen Prüfsumme; der SSH-Weg kann ein deaktiviertes Plugin ersetzen | Abschnitt 6; Test `tests/deploy/install-remote-test.sh` |
| A-13: Versionierung | eine Quelle (`package.json`), Prüfung in der CI, `CHANGELOG.md`, Release-Workflow; `main` trägt `0.2.0-alpha.1` | Abschnitt 6 |

Offen sind nach diesem Schritt nur noch PR 63 (wird nach D3 geschlossen) und laufende Arbeit.

## 2. Drei Schritte für den Betreiber

Alle drei sind kostenlos. Die Bezeichnungen folgen der englischen Oberfläche von GitHub und können leicht abweichen.

### Schritt 1: Schutz der fünf alten Backup-Branches aufheben

**Settings → Branches.** Dort die Regeln für diese fünf Branches löschen (nicht die Regel für `main`):

- `security/pgp04-synthetic-release-20261020`
- `security/pgp04-synthetic-release-v2-20261020`
- `security/pgp04-synthetic-release-v3-20261021`
- `test/orgavela-age-release-o03`
- `test/orgavela-github-release-o03`

Ohne diesen Schritt bleiben genau diese fünf Branches stehen; alles andere funktioniert trotzdem.

### Schritt 2: Tags setzen und alte Branches löschen

**Actions → „Repository aufräumen (einmalig, D2)“ → Run workflow** (Branch `main`).

1. Zuerst **ohne Haken** starten. Das ist ein Probelauf: Er zeigt im Protokoll, was geschehen würde, und verändert nichts.
2. Danach **mit Haken** bei „ausfuehren“ starten.

Was der Lauf tut:

| Aktion | Anzahl | Bedeutung |
|---|---|---|
| Archiv-Tag setzen | 5 | `archive/stack-m6`, `archive/m3-port`, `archive/p4-chain`, `archive/p4-02` (Quellen für die Übertragung) und `archive/backup-pipeline` (letzter Stand vor dem Entfernen der Backup-Pipeline) |
| Sichern und löschen | 17 | Branches mit Commits, die `main` nicht hat. Jeder bekommt zuerst einen Tag `archive/<Branchname>`; gelöscht wird nur, wenn der Tag steht. |
| Löschen | 49 | Branches, deren Inhalt vollständig auf `main` liegt (Vorfahre von `main` oder inhaltsgleich mit dem Merge-Commit) |

Sicherungen im Skript [`scripts/evaluation/d2-tags-und-branches.sh`](https://github.com/orgavela/Orgavela-Plugin/blob/9cdb46bd4fb4a3e891dd82929e48b43594dd330d/scripts/evaluation/d2-tags-und-branches.sh) (nach dem Lauf entfernt, siehe Abschnitt 7):

- Ein Branch wird nur gelöscht, wenn seine Spitze noch genau dem am 14.12.2026 geprüften Commit entspricht.
- Der Lauf ist wiederholbar. Schlägt etwas fehl, zum Beispiel wegen eines noch geschützten Branches, endet er rot und kann nach der Korrektur erneut gestartet werden.

Geprüft ist das Skript im Probelauf gegen dieses Repository (22 Tags, 66 Branches, kein Fehler) und im Ausführungsmodus gegen eine lokale Attrappe mit Störfällen. **Nicht geprüft** ist der echte Lauf in GitHub Actions, weil ich Workflows nicht starten kann. Sollte GitHub dort das Anlegen einzelner Tags ablehnen, bleiben die betroffenen Branches stehen; das Skript lässt sich dann mit der GitHub-CLI auch von einem eigenen Rechner starten (`bash scripts/evaluation/d2-tags-und-branches.sh --apply`).

Danach bleiben 20 Branches: `main`, der Arbeitsbranch der laufenden Sitzung, der Branch von PR 63, die 16 Branches des Produktstapels (bis die Übertragung abgeschlossen ist) und `staging/uop-plugin-package` (siehe Abschnitt 5).

### Schritt 3: Einstellungen

**A-01, `main` absichern.** Settings → Branches → Regel für `main` → Edit:

- „Require a pull request before merging“ einschalten, Zahl der nötigen Freigaben auf 0 lassen.
- „Require status checks to pass before merging“ einschalten und diese acht Prüfungen hinzufügen:
  `quality`, `artifact-smoke`, `integration (8.3, mysql:8.0)`, `integration (8.3, mariadb:10.11)`, `integration (8.4, mysql:8.0)`, `integration (8.4, mariadb:10.11)`, `integration (8.5, mysql:8.0)`, `integration (8.5, mariadb:10.11)`
- „Do not allow bypassing the above settings“ einschalten.

Settings → General → Pull Requests: „Automatically delete head branches“ einschalten.

**A-02, Sicherheitsfunktionen.** Settings → Advanced Security (früher „Code security and analysis“), jeweils einschalten:

- Private vulnerability reporting (darauf verweist `SECURITY.md`)
- Dependabot alerts und Dependabot security updates
- Secret scanning (auch „Secret Protection“) mit Push protection

**A-14.** Settings → General → Features: „Wikis“ und „Projects“ ausschalten, wenn sie nicht genutzt werden.

## 3. Was sich durch Dependabot ändert

Mit `.github/dependabot.yml` öffnet GitHub montags gebündelte Pull Requests für kleine Aktualisierungen: höchstens je einen für Composer, npm und die GitHub Actions. Sprünge auf neue Hauptversionen von Composer- und npm-Paketen sind ausgenommen und werden von Hand geplant. Jeder dieser Pull Requests durchläuft die normale CI.

**Erster Lauf am 14.12.2026.** Dependabot hat wie vorgesehen drei Pull Requests geöffnet:

| PR | Inhalt | Einordnung |
|---|---|---|
| 85 | Composer, nur Entwicklungswerkzeuge: PHPUnit 11.5.56 → 11.5.58, PHPStan 2.2.14 → 2.4.0, phpstan-wordpress 2.0.4 → 2.0.5 | klein; betrifft nur `composer.lock`, nichts davon kommt ins Plugin-Paket außer der Lock-Datei selbst |
| 86 | GitHub Actions: `checkout` 4 → 7, `setup-node` 4 → 7, `upload-artifact` 4 → 7, `download-artifact` 4 → 8 | Sprünge über mehrere Hauptversionen; betrifft sieben Workflow-Dateien, darunter die beiden Installations-Workflows |
| 87 | npm, nur Entwicklungswerkzeug: Playwright 1.63.0 → 1.66.0 | klein |

Auf ihrem ursprünglichen Stand waren alle drei vollständig grün. Nach dem Merge von PR 88 habe ich sie auf den neuen Stand von `main` gebracht, damit die Prüfungen dort erneut laufen. Ergebnis: alle drei wieder vollständig grün und ohne Konflikt (PR 85 Lauf 49319706163, PR 86 Läufe 49319713278 und 49319713868, PR 87 Lauf 49319724367).

Zu PR 86 nachgeprüft: Die vier eingetragenen Commits sind genau die Commits der offiziellen Release-Tags (`v7.0.1`, `v7.2.0`, `v7.0.2`, `v8.0.2`) in den Repositories von GitHub. Die in den Versionshinweisen genannten Brüche (Laufzeit Node 24, Umstellung auf ESM, strengere Voreinstellung bei `pull_request_target`, Abbruch bei abweichender Prüfsumme eines Artefakts) treffen die Workflows hier nicht: Sie laufen auf den Runnern von GitHub, und `pull_request_target` wird nicht verwendet.

**Gemergt am 14.12.2026 auf Bitte des Betreibers.** Von mir aus hatte ich sie nicht gemergt, weil ich Pull Requests, die ich nicht selbst geöffnet habe, nur auf ausdrückliche Bitte übernehme. Der Betreiber hat alle drei freigegeben: PR 85 als `fb401f5`, PR 86 als `8a7caa5`, PR 87 als `9adce5d`. Die fünf Workflow-Dateien aus PR 88, die PR 86 noch nicht kannte, habe ich danach auf dieselben vier Action-Commits gebracht, damit im Repository nicht zwei Generationen nebeneinander laufen. Für künftige Vorschläge bleibt die Grundsatzfrage offen (Abschnitt 5, Frage 4).

**Eine Folge der Bündelung:** Für die GitHub Actions habe ich Hauptversionen nicht ausgenommen, anders als bei Composer und npm. Das ist gewollt, weil alte Hauptversionen von Actions von GitHub abgekündigt werden; es bedeutet aber, dass solche Vorschläge wie PR 86 mehr Aufmerksamkeit brauchen als die übrigen.

## 4. Abweichungen vom Plan

| Punkt | Geplant | Umgesetzt | Grund |
|---|---|---|---|
| Archiv-Tags | von mir gesetzt, vor dem Schließen der Pull Requests | noch nicht gesetzt; Schritt 2 | Die Sitzung darf keine Tags anlegen. Geschlossen wurde trotzdem, weil dabei nichts gelöscht wird und die Commits über die Pull Requests erreichbar bleiben. |
| A-08 Branches | von mir gelöscht | Schritt 2 | Die Sitzung darf keine Branches löschen. |
| A-01, A-02, A-14 Einstellungen | von mir geändert | Schritt 3 | Die Sitzung darf keine Einstellungen ändern. |
| A-10 `o04-premerge-security-review` | entfernen oder in die CI übernehmen | bleibt vorerst | Der Workflow sichert das Prüfskript ab, das auf die Testseite zugreift. Er wird zusammen mit dem Skript überarbeitet (E0-07). |
| A-10 `orgavela-operations-closeout-gate` | entfernen oder in die CI übernehmen | bleibt bis D3 | Er schützt `V1_PROGRESS.json`, die bis zur Freigabe der Roadmap maßgeblich bleibt. Nur der tote Auslöserpfad ist entfernt. |
| A-09 CircleCI | abschalten | offen | Braucht eine Antwort des Betreibers (Abschnitt 5). |
| A-04 in `AGENTS.md` | alter Name ersetzt | unverändert | `AGENTS.md` bleibt bis D3 unverändert; der alte Name leitet auf dieses Repository weiter. |
| Verweise in den alten Plandokumenten | – | zeigen teils auf entfernte Backup-Dokumente | Die Plandokumente werden mit D3 abgelöst und bis dahin nicht angefasst. Die Dateien bleiben in der Historie auffindbar (Stand `3464b48`). |
| Branch `docs/m3-review-handoff-20261106` | in E4 nicht bewertet | nachgeprüft: sichern und löschen | Er enthält gegenüber PR 62 keinen eigenen Produktcode, nur Dokumente und ein Hilfsskript. |

| A-03 Prüfsumme | – | Eingabe der Prüfsumme ist freiwillig statt Pflicht | Früher kam das Paket von einem anderen Branch; die von Hand eingegebene Prüfsumme war das Einzige, was den Inhalt festlegte. Jetzt baut der Lauf das Paket selbst aus dem Commit von `main`, vergleicht die Prüfsumme zwischen Bau und Installation und schreibt sie ins Protokoll. Wer zusätzlich eine erwartete Prüfsumme eingibt, bekommt sie weiterhin geprüft. |
| A-13 Tags und Releases | Tags und Releases aus der CI | Workflow vorhanden, noch kein Tag und kein Release | Die Sitzung darf keine Tags anlegen und keine Workflows starten. Den Release-Workflow startet der Betreiber. |

## 5. Offene Fragen an den Betreiber

1. **CircleCI:** Soll es ganz entfallen? Dann bitte das Projekt bei CircleCI trennen; ich entferne danach `.circleci/config.yml`. Entferne ich die Datei vorher, meldet CircleCI bei jedem Commit einen Fehler.
2. **`staging/uop-plugin-package`:** Dieser Branch enthält das alte Installationspaket von Alpha.2. Seit der Umstellung liest ihn kein Workflow mehr. Darf er weg?
3. **Zugangsdaten:** Sind die Secrets und das Environment `orgavela-ionos` in diesem Repository angelegt? Ich kann das nicht einsehen; ohne sie bricht der Installationsweg beim ersten Schritt ab, ohne etwas zu verändern.

4. **Dependabot:** Soll ich die Pull Requests von Dependabot künftig selbst prüfen und mergen, wenn die CI grün ist und es keine Sprünge auf neue Hauptversionen sind? Sprünge auf Hauptversionen und alles, was die Installations-Workflows betrifft, würde ich dir weiterhin mit einer kurzen Einschätzung vorlegen. Die ersten drei (PR 85, 86, 87) hast du am 14.12.2026 einzeln freigegeben; die Frage betrifft die künftigen.

Beantwortet durch Prüfung: Das frühere Repository `janjrre/Projekt-Wordpress-Plugin` gibt es nicht mehr als eigenes Repository; die Adresse leitet auf dieses weiter.

## 6. Installationsweg und Versionierung (A-03, A-13)

### Was sich geändert hat

**Versionsnummer.** Sie steht nur noch in `package.json`. `node bin/version.mjs --set <Version>` trägt sie in Plugin-Kopf, Konstante, `readme.txt` und `package-lock.json` ein; `--check` läuft in der CI und schlägt fehl, wenn die Stellen voneinander abweichen. `main` trägt jetzt `0.2.0-alpha.1`. Der Grund für den Sprung: `0.1.0-alpha.2` bezeichnete zwei verschiedene Inhalte, den Stand von `main` und das Paket der Testseite, das von einem anderen Branch gebaut war. Einzelheiten und Regeln stehen in [CHANGELOG.md](../../CHANGELOG.md).

**Paket.** Der Workflow `build-package.yml` baut das installierbare Paket zweimal aus demselben Commit, vergleicht beide und gibt Version und SHA-256 weiter. Ihn benutzen die beiden Installations-Workflows, der Release-Workflow und die neue Prüfung des Installationswegs.

**Installieren.** Beide Workflows prüften bisher den alten Repository-Namen und liefen deshalb gar nicht; außerdem hätten sie ein Paket von einem anderen Branch geholt. Jetzt gilt:

| Weg | Betriebsarten | Neu |
|---|---|---|
| SSH (`deploy-orgavela-ssh.yml`) | `probe`, `upload`, `replace` | `replace` ersetzt ein vorhandenes, **deaktiviertes** Plugin. Ist es aktiv, bricht der Lauf ohne Änderung ab. Die bisherigen Dateien werden erst entfernt, wenn die neue Version nachweislich installiert ist; bei jedem Fehler werden sie zurückgestellt. |
| SFTP (`deploy-orgavela-sftp.yml`) | `probe`, `install` | bleibt reine Erstinstallation und überschreibt nichts |

Unverändert: nur von `main`, nur mit der Bestätigung `orgavela.com`, Prüfung der Zielidentität vor jedem Schreiben, keine Aktivierung, keine Datenbankmigration. Der Auslöser über eine Datei unter `.github/deploy-requests/` besteht weiter; diese Datei gibt es derzeit nicht, und ich lege sie nicht ohne Auftrag an.

**Releases.** `release.yml` wird von Hand auf `main` gestartet. Er verweigert die Arbeit, wenn die Version nicht zu `package.json` passt, der Abschnitt im Änderungsprotokoll fehlt, das Tag schon existiert oder die CI für den Commit nicht grün ist. Danach baut er das Paket und veröffentlicht Tag und GitHub-Release mit ZIP und Prüfsumme.

### Was geprüft ist und was nicht

| Gegenstand | Prüfung | Ergebnis |
|---|---|---|
| Versionswerkzeug | Abweichung, ungültige Form, Setzen und Zurücksetzen, Release-Notizen (vorhanden, leer, fehlend, ähnliche Nummer) | bestanden |
| Paketbau mit `0.2.0-alpha.1` | zweimal gebaut, Prüfsummen gleich, `tests/packaging.php` | bestanden |
| Skript auf dem Server (`orgavela-install-remote.sh`) | 13 Fälle gegen ein Wegwerf-WordPress in Docker: Erstinstallation, zweite Erstinstallation verweigert, Pfad mit `..` verweigert, Ersetzen bei aktivem Plugin verweigert, Rückbau bei falscher Version, beschädigtes Paket, Ersetzen bei deaktiviertem Plugin, fremdes Ziel verweigert, Ersetzen ohne Plugin verweigert, unbekannte Betriebsart, Überrest eines früheren Laufs bleibt erhalten, Dateirechte, Lauf über Standardeingabe | 13 von 13 |
| Vorprüfung für Releases | gegen dieses Repository (nur lesend) und mit gestellten Antworten: freies Tag, vorhandenes Tag, Commit ohne grüne CI, unlesbare Antwort | bestanden |
| Startskript `bin/dispatch-orgavela-workflow.sh` | elf Aufrufe mit gestelltem `gh`, darunter fremdes Ziel und falsche Prüfsumme | bestanden |
| `build-package.yml` und der Test des Server-Skripts in GitHub Actions | als „Installation path check“ in PR 88 gelaufen (Lauf 49318360178): Paket `0.2.0-alpha.1` gebaut, Test des Server-Skripts 13 von 13 | bestanden |
| **Installations-Workflows gegen `orgavela.com`** | **nicht geprüft** | Die Seite ist nicht erreichbar, und ich starte keine Workflows mit Zugriff auf den Server. |
| **`release.yml`** | **nicht gelaufen** | Den ersten Lauf startet der Betreiber; bis dahin gilt der Workflow als ungeprüft. |

### Was daraus folgt

- Das Prüfskript für die Testseite (`scripts/ci/orgavela-readonly-audit.sh`) erwartet dort noch `0.1.0-alpha.2`. Nach einer Installation von `main` schlägt es deshalb fehl, ohne etwas zu verändern. Die Anpassung gehört zu E0-07 und folgt, sobald die Seite wieder erreichbar ist.
- Für den ersten Release benenne ich im Änderungsprotokoll den Abschnitt „Unveröffentlicht“ per Pull Request um; danach startet der Betreiber **Actions → „Release (Tag und GitHub-Release)“ → Run workflow** mit der Versionsnummer. Sinnvoll ist das frühestens mit dem ersten Stand, der auf die Testseite soll.
- Die Prüfungen „Installation path check“ laufen nur bei Änderungen am Installationsweg. Sie gehören deshalb **nicht** in die Liste der Pflichtprüfungen aus Schritt 3, sonst blieben alle anderen Pull Requests hängen.

## 7. Nachtrag vom 14.12.2026: Stand nach dem Aufräumen

Dieser Abschnitt ergänzt die Abschnitte 1 bis 6; sie beschreiben den Stand, zu dem sie geschrieben wurden, und bleiben unverändert.

**Schritt 2 ist erledigt.** Der Betreiber hat den Workflow „Repository aufräumen (einmalig, D2)“ auf `main` gestartet: zuerst als Probelauf (Lauf 49333908442, grün), dann zum Ausführen (Lauf 49334111394 endete im Schritt „Archiv-Tags setzen und überholte Branches löschen“ rot; die Wiederholung, Lauf 49336256766, ist grün). Der Lauf ist wiederholbar angelegt. Warum der mittlere Lauf scheiterte, habe ich nicht untersucht; nach dem grünen Lauf entspricht der Stand dem Plan (Tabelle).

Nachgeprüft am 14.12.2026 über die Schnittstelle von GitHub:

| Was | Stand |
|---|---|
| Archiv-Tags | 22, alle unter `archive/`. Darunter die fünf Quellen-Tags `archive/stack-m6`, `archive/m3-port`, `archive/p4-chain`, `archive/p4-02`, `archive/backup-pipeline`. |
| Branches | 23: `main`, der Arbeitsbranch der laufenden Sitzung, der Branch von PR 63, die 16 Branches des Produktstapels und drei Branches von Dependabot (zu den gemergten PR 85, 86, 87). |
| `staging/uop-plugin-package` | existiert nicht mehr. Frage 2 aus Abschnitt 5 ist damit erledigt. |
| CircleCI | `.circleci/` liegt nicht mehr auf `main`. |
| Einstellung „Head-Branches nach dem Merge löschen“ | eingeschaltet. |

**Mit diesem Nachtrag entfernt:** der Workflow `.github/workflows/repo-aufraeumen.yml` und das Skript `scripts/evaluation/d2-tags-und-branches.sh`. Beide waren für genau einen Lauf gedacht; der Workflow hatte Schreibrecht auf das Repository und soll nicht versehentlich noch einmal laufen. Beide bleiben im Stand `9cdb46b` nachlesbar.

**Durch spätere Entscheidungen überholt:**

- Abschnitt 6 beschreibt die Installation über SSH und SFTP. Seit der Betreiberentscheidung vom 14.12.2026 wird von Hand installiert ([Installation von Hand](../operations/installation-von-hand.md)); die Installations-Workflows und die tägliche Server-Prüfung sind entfernt. Frage 3 aus Abschnitt 5 (Zugangsdaten im Repository) hat sich damit erledigt.
- Für eine frisch zurückgesetzte Testseite gibt es die Anleitung [Testseite nach dem Reset einrichten](../operations/testseite-einrichten.md).

**Weiter offen:**

- Die drei Branches von Dependabot kann nur der Betreiber löschen (Code → Branches); die Sitzung darf keine Branches löschen. Sie stören nichts.
- Schritt 3 (Einstellungen): Welche Schalter gesetzt sind, kann die Sitzung nicht einsehen. Offen sind laut Protokoll der zweiten Sitzung noch zwei Schalter; maßgeblich ist das Arbeitsprotokoll.
- Frage 4 aus Abschnitt 5 (Dependabot künftig selbst mergen) ist unbeantwortet. Bis dahin lege ich jeden Pull Request von Dependabot vor.
- Die 16 Branches des Produktstapels bleiben, bis ihr Code mit den Roadmap-Paketen übertragen ist.

