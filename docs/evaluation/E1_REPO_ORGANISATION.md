# E1 – Repository-Organisation und Arbeitsweise

**Stand:** 14.12.2026 | **Geprüft:** `main` = `8631d5e`, alle 86 Branches, alle 71 Pull Requests, 11 Issues, Workflows, Skripte, Dokumente und die über die Schnittstelle lesbaren Einstellungen | **Belegstufe:** L1 (gezählt und gelesen; nichts wurde verändert)

Die vollständigen Zähltabellen liegen unter [`inventar/`](inventar/). Sie sind eine Momentaufnahme vom 14.12.2026.

## Kernaussage

1. **Das Repository dokumentiert vor allem Betrieb und Planung, nicht das Produkt.** Dokumente: 1,56 MB. Skripte: 474 KB, davon 91 % für die beendete Backup-Pipeline. Produktcode in `src/`: 134 KB. GitHub führt Python fast gleichauf mit PHP, obwohl das Plugin kein Python enthält.
2. **Der größte Teil des Produkts liegt außerhalb von `main`** und ist über normale Git-Werkzeuge nicht zusammenführbar (siehe E4).
3. **Es wird nichts aufgeräumt.** 86 Branches wurden angelegt, keiner je gelöscht. 25 Pull Requests sind offen, 17 davon aufeinander gestapelt.
4. **Die Schutzmechanismen von GitHub sind kaum eingeschaltet,** obwohl das Projekt sehr viel eigene Kontrolle in Dokumenten und Skripten nachgebaut hat. `main` verlangt keine grüne CI; Geheimnis- und Abhängigkeitsprüfung sind aus.
5. **Der frühere Repository-Name steht noch an 502 Stellen,** darunter in den beiden Deploy-Workflows, die deshalb nicht laufen (E5).
6. **Der Planungsapparat ist für ein Ein-Personen-Projekt zu schwer.** Fünf „kanonische“ Planquellen, ein Arbeitsprotokoll von 487 KB und ein Pflicht-Statusblock in jeder Antwort erzeugen Aufwand, ohne dass der Stand dadurch verlässlicher wurde: Der Zähler „62 von 71 implementiert“ hat die Befunde aus E3 nicht verhindert.

## 1. Ist-Zustand in Zahlen

| Bereich | Befund |
|---|---|
| Branches | 86. Davon 47 für die Backup-Pipeline, 17 für den Produktstapel, 13 Betrieb, 5 Dokumentation. 30 sind vollständig in `main` enthalten, 16 haben keine gemeinsame Historie mit `main`. Sechs sind geschützt, fünf davon gehören zur Backup-Pipeline. |
| Pull Requests | 71: 42 gemergt, 25 offen (20 als Entwurf), 4 ungemergt geschlossen. 36 der 71 betreffen die Backup-Pipeline. Kein Pull Request hat eine Freigabe durch eine zweite Person. |
| Issues | 11: 9 offen. Keine Labels, keine Meilensteine, keine Zuweisungen. Die zentrale Abnahme läuft über Kommentare in Issue 15 (50 Kommentare). |
| Versionen | Keine Tags, keine Releases. Die Version 0.1.0-alpha.2 steht an fünf Stellen im Code und bezeichnete zwei verschiedene Codestände (E3, F1-01). |
| Workflows | 9 auf `main`, dazu CircleCI. GitHub führt 16; sieben davon gibt es nur auf Branches. Von rund 2.000 Läufen sind 787 fehlgeschlagen und 397 abgebrochen. |
| Skripte | 72 Dateien. 63 gehören zur Backup-Pipeline; von 24 einzelnen Backup-Skripten ruft kein Workflow auf `main` eines auf. |
| Dokumente | 55 Dateien, 1,56 MB. Arbeitsprotokoll 487 KB (2.729 Zeilen), Planung und Status 353 KB in acht Dateien, Backup-Historie 339 KB in 26 Dateien, Spezifikation 245 KB. |
| Schutz von `main` | Kein Force-Push, kein Löschen. Nicht aktiv: Pflicht-Statusprüfungen, Geltung für Administratoren. Bis 13.10.2026 gingen 244 direkte Pushes auf `main`; seit 05.11.2026 nur noch Merges. |
| Sicherheitsfunktionen | Geheimnis-Scan, Push-Schutz, Dependabot-Warnungen und -Updates, Code-Scan, private Schwachstellenmeldung: alle aus. Für öffentliche Repositories sind sie kostenlos. |
| Fehlende Standarddateien | Änderungsprotokoll, `SECURITY.md`, `CONTRIBUTING.md`, `CODEOWNERS`, Issue-Vorlagen, `.editorconfig`, Dependabot-Konfiguration. |
| Verweise auf Fremdes | 502-mal der frühere Repository-Name, 62-mal das archivierte Backup-Repository, 58-mal Repositories von Dreamloud (in Dokumenten, als Abgrenzung oder Vorlage). |

Nicht prüfbar waren Secrets, Variablen und Environments (die Schnittstelle dieser Sitzung sperrt diese Pfade) sowie die Einstellungen bei CircleCI.

## 2. Bewertung

**Was gut ist und bleiben soll**

- Die CI für das Produkt (`ci.yml`) ist gründlich: Stil, statische Analyse, Unit- und Integrationstests auf sechs Kombinationen, reproduzierbares Paket.
- Seit November gehen Änderungen nur noch über Pull Requests nach `main`.
- Die Spezifikation ist vollständig und im Repository.
- Sicherheitsregeln sind klar formuliert: keine echten Daten, keine Kosten, strikte Trennung von Dreamloud.

**Was nicht funktioniert**

| Nr. | Befund | Folge |
|---|---|---|
| R-01 | Lange Stapel von Pull Requests auf nicht gemergten Branches | Der Produktcode aus vier Meilensteinen ist nie auf `main` angekommen. Korrekturen an `main` fehlen im Stapel und umgekehrt (E4). |
| R-02 | Fünf Planquellen mit Vorrangregeln, die sich gegenseitig zitieren | Entscheidungen des Betreibers stehen teils nur in offenen Pull Requests (PR 81). Die Quellen widersprechen sich (E2). |
| R-03 | Fortschritt wird gezählt, nicht geprüft | „Implementiert“ wurde ohne unabhängige Prüfung vergeben (E3: 15 von 24 Paketen brauchen Nacharbeit). |
| R-04 | Pflichtdokumentation je Antwort | Das Arbeitsprotokoll wächst um mehrere Kilobyte je Arbeitsschritt, 193-mal mit dem alten Repository-Namen. Niemand kann es mehr lesen. |
| R-05 | Betriebsnachweise vor Produktfortschritt | 36 von 71 Pull Requests und 91 % der Skripte dienten einer Backup-Pipeline, die am 06.12.2026 beendet wurde. |
| R-06 | Eigene Kontrollskripte statt Plattformfunktionen | Es gibt ein Skript, das Falschfreigaben verhindern soll, aber keine Pflichtprüfung auf `main`. |
| R-07 | Zwei CI-Systeme | CircleCI wiederholt einen Teil der Prüfungen von GitHub Actions. Auf den Branches gibt es 17 verschiedene Fassungen der CircleCI-Konfiguration. |
| R-08 | Keine Versionen und kein Änderungsprotokoll | Was auf der Testseite lief, war keinem Commit eindeutig zuzuordnen. |
| R-09 | Der Umzug des Repositorys wurde nicht nachgezogen | Deploy-Workflows laufen nicht; `AGENTS.md` nennt das alte Repository als Geltungsbereich. |
| R-10 | Regeln für Assistenten stehen doppelt und widersprüchlich in `AGENTS.md` | Zwei lange Abschnitte regeln dasselbe mit unterschiedlichen Zahlen und Pflichten; der „Ausgangszustand“ beschreibt den Stand vom Oktober. |
| R-11 | Das Arbeitsprotokoll ist nicht verlässlich | Es ist nicht chronologisch geordnet, und auf vier nicht gemergten Branches liegen zusammen rund 1.500 Protokollzeilen, die `main` fehlen. Als lückenloser Nachweis taugt es damit nicht. |
| R-12 | Die Historie von `main` wurde am 12.10.2026 durch einen Commit ohne Vorgänger ersetzt | Der Produktstapel hängt noch an der alten Historie und lässt sich deshalb nicht mergen. PR 18 wird als gemergt geführt, seine 103 Commits sind von `main` aus aber nicht erreichbar. Ältere Verweise auf Commits führen teils ins Leere. |

## 3. Zielstruktur

Der Vorschlag hält an allem fest, was Sicherheit bringt, und entfernt, was nur Aufwand erzeugt. Alles ist kostenlos.

### 3.1 Arbeitsweise

- **Ein Hauptzweig.** `main` ist immer installierbar. Jede Änderung kommt über einen kurzen Branch und einen Pull Request, der höchstens ein Paket der Roadmap umfasst. Keine Stapel über mehr als eine Ebene.
- **Pflichtprüfungen auf `main`:** Qualität, Integrationsmatrix und Paket-Test müssen grün sein, auch für Administratoren. Zusammenführen per Squash, Branch wird danach automatisch gelöscht.
- **Prüfung statt Zählung.** Ein Paket gilt als fertig, wenn seine Abnahmekriterien als Tests in der CI laufen und eine unabhängige Zweitprüfung keine Befunde ab „hoch“ offen lässt. Sicherheitskritische Pakete werden zusätzlich auf der Testseite geprüft.
- **Versionen.** Jeder installierbare Stand bekommt eine eigene Versionsnummer, einen Tag und ein Release mit Paket und Prüfsumme aus der CI. Ein Änderungsprotokoll im Format „Keep a Changelog“.

### 3.2 Planung und Status

| Heute | Künftig |
|---|---|
| `V1_ACCEPTANCE_PLAN.md`, `V1_MASTER_PLAN.md`, `V1_STATUS.md`, `V1_ACCEPTANCE_MATRIX.md`, `V1_PROGRESS.json` | **Eine** Roadmap-Datei mit Meilensteinen, Paketen und Abnahmekriterien. Der Status steht in GitHub: ein Meilenstein je Roadmap-Abschnitt, ein Issue je Paket, wenige Labels. |
| Abnahme in Kommentaren von Issue 15 | Abnahme-Checkliste je Meilenstein im jeweiligen Meilenstein-Issue |
| Arbeitsprotokoll mit Pflichteintrag je Antwort | Der Pull Request ist der Nachweis (Zweck, Tests, Commit). Das Protokoll wird eingefroren und archiviert. Für Entscheidungen des Betreibers gibt es eine kurze Datei `docs/ENTSCHEIDUNGEN.md` mit Datum und einem Satz je Entscheidung. |
| Statusblock am Ende jeder Antwort | Statusbericht auf Wunsch und am Ende jedes Meilensteins |

### 3.3 Ablage

```
docs/
  ROADMAP.md               Plan bis 1.0.0 (aus E7)
  ENTSCHEIDUNGEN.md        Entscheidungen des Betreibers
  specification/           Spezifikation und alle angenommenen ADRs
  development.md           Entwicklung, Tests, Release
  operations/              nur gültige Anleitungen: Installation, Reset, Wiederherstellung, Mail
  evaluation/              diese Evaluation
  archive/2026/            eingefrorene Planstände und das alte Arbeitsprotokoll
scripts/                   nur, was ein Workflow auf main aufruft
```

Die Backup-Dokumente (26 Dateien) und die Backup-Skripte (63 Dateien) werden entfernt, nicht archiviert. Sie bleiben in der Git-Historie auffindbar; ein Tag markiert den letzten Stand vor dem Entfernen.

### 3.4 Regeln für Assistenten (`AGENTS.md`)

Neu schreiben, auf etwa ein Fünftel der Länge. Unverändert bleiben die Schutzregeln: kein Zugriff auf Dreamloud, keine Kosten, keine echten Daten, keine Geheimnisse im öffentlichen Repository, Installation nur über den geprüften Weg mit Zielprüfung, vollständiger Reset vor öffentlicher Nutzung. Es entfallen: doppelte Abschnitte, der überholte „Ausgangszustand“, die Pflicht zum Statusblock in jeder Antwort, der Pflichteintrag ins Arbeitsprotokoll je Antwort. Die dauerhaften Freigaben des Betreibers für kostenlose Werkzeuge (bisher nur im offenen PR 35) werden aufgenommen.

Bis zur Entscheidung D3 gilt die heutige `AGENTS.md` unverändert weiter, und ich halte sie ein.

## 4. Aufräumliste

Umgesetzt wird erst nach Entscheidung D2. Reihenfolge nach Nutzen und Risiko. Jeder Schritt ist umkehrbar, solange die markierenden Tags bestehen.

| Nr. | Schritt | Wirkung | Aufwand | Risiko |
|---|---|---|---|---|
| A-01 | Pflicht-Statusprüfungen für `main` einschalten, auch für Administratoren; automatisches Löschen gemergter Branches | `main` kann nicht mehr rot werden | S | gering |
| A-02 | Geheimnis-Scan mit Push-Schutz, Dependabot-Warnungen und -Updates, private Schwachstellenmeldung einschalten; `SECURITY.md` | Schwachstellen wie zuletzt bei `cross-spawn` fallen sofort auf | S | gering; der erste Scan kann alte Funde melden |
| A-03 | Installationsweg auf das jetzige Repository umstellen (E5) | Voraussetzung für jede Prüfung auf der Testseite | S–M | mittel; Zugangsdaten liegen beim Betreiber |
| A-04 | Früheren Repository-Namen in allen gültigen Dateien ersetzen; in zu archivierenden Dateien nicht | Verweise funktionieren wieder | S | gering |
| A-05 | PR 81 übernehmen (Betreiberentscheid „nur IONOS“) | `main` sagt dasselbe wie der Betreiber | S | gering |
| A-06 | Backup-Pipeline entfernen: 63 Skripte, 26 Dokumente, die Workflows `pgp05-offline-regression`, `orgavela-restore-rehearsal`, zugehörige Ordner unter `.github/` | Repository schrumpft um rund 770 KB; Sprachstatistik stimmt wieder | S | gering; vorher Tag setzen |
| A-07 | Offene Pull Requests schließen wie in E4, Abschnitt 5 | Übersicht | S | gering |
| A-08 | Branches aufräumen: 48 gemergte löschen; 13 mit einem Tag `archive/…` sichern und löschen; Schutz der fünf gesperrten Backup-Branches vorher aufheben; Produktstapel bis zum Abschluss der Integration behalten | von 86 auf etwa 20, nach der Integration auf unter 5 | S–M | gering; Tags halten die Commits |
| A-09 | CircleCI abschalten oder auf eine Aufgabe begrenzen, die GitHub Actions nicht hat | ein CI-System | S | gering; Einstellungen bei CircleCI liegen beim Betreiber |
| A-10 | Workflows bereinigen: `o09-circleci-bootstrap-check`, `o04-premerge-security-review` und `orgavela-operations-closeout-gate` entfernen oder in die CI übernehmen; Actions auf Commits festlegen | weniger Sonderwege | S | gering |
| A-11 | Planquellen ablösen: Roadmap einführen, Meilensteine, Issues und Labels anlegen, alte Plandateien und Arbeitsprotokoll nach `docs/archive/2026/` | eine Wahrheit | M | mittel; erst nach D3 |
| A-12 | `AGENTS.md` neu fassen (3.4) | klare, kurze Regeln | S | mittel; erst nach D3 |
| A-13 | Versionierung einführen: eine Quelle für die Versionsnummer, Tags, Releases aus der CI, Änderungsprotokoll | jeder Stand ist zuordenbar | S–M | gering |
| A-14 | Standarddateien ergänzen: `CONTRIBUTING.md`, `CODEOWNERS`, Issue-Vorlagen, `.editorconfig`; Wiki und Projects abschalten, falls leer | Ordnung | S | gering |
| A-15 | Angenommene ADRs (311–313) nach `main` in die Spezifikation | Architekturentscheidungen liegen dort, wo sie gelten | S | gering; zusammen mit der Integration |

## 5. Fragen an den Betreiber (für D2)

1. Gibt es das frühere Repository `janjrre/Projekt-Wordpress-Plugin` noch, und darf sein Branch `staging/uop-plugin-package` entfallen?
2. Soll CircleCI ganz entfallen? Dafür muss das Projekt dort getrennt werden; das kann nur der Betreiber.
3. Sind Secrets, Variablen und das Environment `orgavela-ionos` im jetzigen Repository angelegt? Ich kann das nicht einsehen.
4. Dürfen die Backup-Dateien entfernt statt archiviert werden?

## Grenzen dieser Bewertung

- Einstellungen, die nur in der Weboberfläche sichtbar sind (Secrets, Environments, Zugriffsrechte der Organisation, CircleCI), sind nicht geprüft.
- Die Disposition einzelner Branches in `inventar/branches.md` ist ein Vorschlag aus Zähldaten. Vor dem Löschen wird jeder Branch noch einmal gegen `main` geprüft.
- Inhalte der 26 Backup-Dokumente wurden nicht einzeln gelesen, nur zugeordnet.
