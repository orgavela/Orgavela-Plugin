# D2 – Umsetzung der Betreiberentscheidung

**Stand:** 14.12.2026 | **Entscheidung:** Der Betreiber hat D2 am 14.12.2026 wie vorgeschlagen freigegeben ([E4, Abschnitt 6](E4_PRS_BRANCHES.md), [E1, Abschnitt 4](E1_REPO_ORGANISATION.md)).

Dieses Dokument hält fest, was umgesetzt ist, was der Betreiber selbst auslösen muss und was noch offen ist.

## Kernaussage

1. **Erledigt:** PR 81 ist gemergt, 23 überholte Pull Requests sind mit Begründung geschlossen, die Backup-Pipeline ist aus `main` entfernt, die Workflows sind bereinigt, Standarddateien und Sicherheitsrichtlinie sind angelegt.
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

Sicherungen im Skript [`scripts/evaluation/d2-tags-und-branches.sh`](../../scripts/evaluation/d2-tags-und-branches.sh):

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

A-03 (Installationsweg) und A-13 (Versionierung) folgen in einem eigenen Pull Request.

## 5. Offene Fragen an den Betreiber

1. **CircleCI:** Soll es ganz entfallen? Dann bitte das Projekt bei CircleCI trennen; ich entferne danach `.circleci/config.yml`. Entferne ich die Datei vorher, meldet CircleCI bei jedem Commit einen Fehler.
2. **`staging/uop-plugin-package`:** Dieser Branch enthält das alte Installationspaket von Alpha.2. Mit dem neuen Installationsweg wird er nicht mehr gebraucht. Darf er weg?
3. **Zugangsdaten:** Sind die Secrets und das Environment `orgavela-ionos` in diesem Repository angelegt? Ich kann das nicht einsehen; davon hängt der Installationsweg ab.

Beantwortet durch Prüfung: Das frühere Repository `janjrre/Projekt-Wordpress-Plugin` gibt es nicht mehr als eigenes Repository; die Adresse leitet auf dieses weiter.
