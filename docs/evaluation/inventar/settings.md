# Repository-Einstellungen orgavela/Orgavela-Plugin (soweit über REST sichtbar)

Erzeugt 2026-12-14 13:46 UTC mit `gh api` (nur GET). Der Sitzungstoken meldet für das Repository `permissions.admin = true`; trotzdem sperrt der Sitzungs-Proxy mehrere Pfade (siehe letzter Abschnitt). Nicht abrufbare Werte sind als solche gekennzeichnet, nichts wurde geschätzt.

## Grunddaten (`GET /repos/orgavela/Orgavela-Plugin`, 200)

| Feld | Wert |
|---|---|
| Sichtbarkeit | public |
| Beschreibung | Wordpress Plugin für Verwaltungsportal usw. |
| Homepage | – (leer) |
| Default-Branch | main |
| Lizenz | GPL-2.0 |
| Erstellt | 2026-09-21T07:51:41Z |
| Letzter Push | 2026-12-14T13:12:37Z |
| Hauptsprache laut GitHub | PHP |
| Topics | keine (`GET /topics` → leere Liste) |
| Archiviert / Template / Fork | nein / nein / nein |
| Stars / Forks / Watcher | 0 / 0 / 0 |
| open_issues_count | 34 (= 25 offene PRs + 9 offene Issues) |
| Eigentümer | orgavela (Organization) |

## Funktionen

| Funktion | Zustand |
|---|---|
| Issues | ja |
| Discussions | nein |
| Wiki | ja |
| Projects | ja |
| Pages | nein |
| Forking erlaubt | ja |
| Pull Requests | ja |

Wiki und Projects sind eingeschaltet; ob sie Inhalt haben, ist über REST nicht prüfbar.

## Merge-Optionen

| Option | Wert |
|---|---|
| Merge-Commit erlaubt | ja |
| Squash erlaubt | ja |
| Rebase erlaubt | ja |
| Auto-Merge | nein |
| Branch nach Merge automatisch löschen | nein |
| „Update branch“ anbieten | nein |
| Web-Commit-Signoff Pflicht | nein |
| Titel/Text Squash-Commit | COMMIT_OR_PR_TITLE / COMMIT_MESSAGES |
| Titel/Text Merge-Commit | MERGE_MESSAGE / PR_TITLE |

Beobachtete Praxis bei den 33 nach main gemergten PRs: 16 per Squash (#45, #46, #48–#61), 16 per Merge-Commit (#66–#80, #82), dazu #18 als Sonderfall (als merged geführt, Commits nicht in main). `delete_branch_on_merge = nein` passt zum Aktivitätslog: 86 Branch-Erstellungen, 0 Löschungen.

## Branch-Schutz von `main` (`GET /branches/main/protection`, 200)

| Regel | Wert |
|---|---|
| Force-Push erlaubt | nein |
| Löschen erlaubt | nein |
| Gilt auch für Admins (enforce_admins) | nein |
| Pflicht-Reviews (required_pull_request_reviews) | **nicht im Schutzobjekt enthalten** |
| Pflicht-Statuschecks (required_status_checks) | **nicht aktiv** – Unterendpunkt antwortet 404 „Required status checks not enabled“; `GET /branches/main` meldet `enforcement_level: off`, keine Kontexte |
| Push-Beschränkungen (restrictions) | nicht aktiv – 404 „Push restrictions not enabled“ |
| Lineare Historie Pflicht | nein |
| Signierte Commits Pflicht | nein |
| Konversationen müssen gelöst sein | nein |
| Branch gesperrt (lock_branch) | nein |
| Branch-Erstellung blockiert | nein |

**Unstimmigkeit, nicht aufgelöst:** Der Unterendpunkt `…/protection/required_pull_request_reviews` antwortet mit 200 und `required_approving_review_count: 1`, obwohl das Gesamtobjekt den Schlüssel nicht enthält. Dieselbe Antwort liefert der Unterendpunkt auch für die vier gesperrten Branches ohne Review-Regel; nur bei `test/orgavela-age-release-o03` steht die Regel im Gesamtobjekt (dort mit 0 Freigaben). Tatsächlich wurden #66, #80 und #82 ohne jedes Review vom Autor selbst gemergt.

Aktivitätslog von main (`GET /activity?ref=refs/heads/main`, 277 Einträge): 244 direkte Pushes (alle bis 2026-10-13), 32 PR-Merges (ab 2026-11-05), 1 Erstellung. Am 2026-10-12 09:57 UTC wechselte main per Push auf d059585, einen Commit ohne Eltern; die 27 Einträge davor verweisen auf Commits, die von main aus nicht mehr erreichbar sind.

## Schutz weiterer Branches (Feld `protected = true` in `GET /branches`: 6 Branches)

| Branch | gesperrt (lock) | enforce_admins | Löschen erlaubt | Review-Regel im Schutzobjekt |
|---|---|---|---|---|
| `main` | nein | nein | nein | nein |
| `security/pgp04-synthetic-release-20261020` | ja | ja | nein | nein |
| `security/pgp04-synthetic-release-v2-20261020` | ja | ja | nein | nein |
| `security/pgp04-synthetic-release-v3-20261021` | ja | ja | nein | nein |
| `test/orgavela-age-release-o03` | nein | ja | nein | ja, 0 Freigaben |
| `test/orgavela-github-release-o03` | ja | ja | nein | nein |

Fünf der sechs geschützten Branches gehören zur beendeten Backup-Pipeline; vier davon sind schreibgesperrt und lassen sich erst nach Aufheben des Schutzes löschen.

## Rulesets

- `GET /rulesets` → 200, leere Liste. `GET /rules/branches/main` → 200, leere Liste. Es gibt keine Repository-Rulesets. Organisationsweite Rulesets wären in `/rules/branches/main` sichtbar – ebenfalls keine.

## Labels, Milestones, Releases, Tags

- Labels (10, alle GitHub-Standard): accessibility, bug, documentation, duplicate, enhancement, good first issue, help wanted, invalid, question, wontfix. Keines ist an einem Issue oder PR verwendet.
- Milestones: 0 (`GET /milestones?state=all` → leere Liste).
- Releases: 0 (`GET /releases` → leere Liste). Unveränderliche Releases: aus (`GET /immutable-releases` → enabled false).
- Tags: 0 (`GET /tags` → leere Liste; `git ls-remote --tags origin` ohne Ausgabe). Die im Plugin geführte Version 0.1.0-alpha.2 hat weder Tag noch Release.
- Deployments: 54, alle im Environment `orgavela-ionos` (2026-10-12 bis 2026-12-13).

## Sicherheitsfunktionen

| Funktion | Zustand | Quelle |
|---|---|---|
| secret_scanning | disabled | `security_and_analysis` in `GET /repos/…` |
| secret_scanning_push_protection | disabled | `security_and_analysis` in `GET /repos/…` |
| dependabot_security_updates | disabled | `security_and_analysis` in `GET /repos/…` |
| secret_scanning_non_provider_patterns | disabled | `security_and_analysis` in `GET /repos/…` |
| secret_scanning_validity_checks | disabled | `security_and_analysis` in `GET /repos/…` |
| Dependabot-Alerts | deaktiviert | `GET /dependabot/alerts` → 403 „Dependabot alerts are disabled for this repository.“ |
| Code-Scanning Default-Setup | not-configured (erkannte Sprachen: actions, javascript, javascript-typescript, python, typescript) | `GET /code-scanning/default-setup` → 200 |
| Code-Scanning-Alerts | nicht abrufbar | `GET /code-scanning/alerts` → 403 „Resource not accessible by integration“ |
| Private Schwachstellenmeldung | aus | `GET /private-vulnerability-reporting` → 200, enabled false |
| Dependabot-Konfiguration (`.github/dependabot.yml`) | **nicht vorhanden** (auf keinem der 86 Branches) | Dateibaum |
| CODEOWNERS | **nicht vorhanden** (auf keinem der 86 Branches); `GET /codeowners/errors` → 404 | Dateibaum |
| SECURITY.md, CONTRIBUTING.md, CODE_OF_CONDUCT.md, Issue-Templates, CHANGELOG.md | nicht vorhanden auf main | Dateibaum; `GET /community/profile` (health_percentage 50) |
| PR-Vorlage | vorhanden: `.github/pull_request_template.md` (1 073 B) | Dateibaum |

Das Repository ist öffentlich; Secret-Scanning und Push-Protection sind trotzdem ausgeschaltet. `ci.yml` führt `composer audit` und `npm audit --audit-level=high` selbst aus.

## Mitwirkende und Teams

- `GET /contributors` → janjrre 724 Beiträge, claude 5 Beiträge. `GET /teams` → leere Liste. Alle 71 PRs und alle 11 Issues stammen von janjrre.

## Endpunkte, die 403 oder 404 geliefert haben

| Endpunkt | Status | Meldung | Folge |
|---|---|---|---|
| `/repos/…/environments` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | Environments, Schutzregeln, Reviewer nicht prüfbar |
| `/repos/…/actions/secrets` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | Existenz der Secrets nicht prüfbar |
| `/repos/…/actions/variables` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | Existenz der Variablen nicht prüfbar |
| `/repos/…/actions/permissions` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | Actions-Berechtigungen nicht prüfbar |
| `/repos/…/actions/permissions/workflow` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | Standardrechte des GITHUB_TOKEN nicht prüfbar |
| `/repos/…/vulnerability-alerts` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | – |
| `/repos/…/automated-security-fixes` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | – |
| `/repos/…/secret-scanning/alerts` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | – |
| `/repos/…/hooks` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | Webhooks (z. B. CircleCI) nicht prüfbar |
| `/repos/…/collaborators` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | Zugriffsrechte einzelner Personen nicht prüfbar |
| `/repos/…/keys` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | Deploy-Keys nicht prüfbar |
| `/repos/…/pages` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | (has_pages ist laut Repository-Objekt nein) |
| `/repos/…/autolinks` | 403 | vom Sitzungs-Proxy gesperrt („Access to this GitHub … path is not permitted through this proxy“) | – |
| `/orgs/orgavela` | 403 | vom Sitzungs-Proxy gesperrt („sessions are bound to their configured repositories“) | Organisations-Einstellungen (2FA, Basisrechte, Org-Secrets) nicht prüfbar |
| `/repos/…/dependabot/alerts` | 403 | GitHub: „Dependabot alerts are disabled for this repository.“ | als Befund verwertet |
| `/repos/…/code-scanning/alerts` | 403 | GitHub: „Resource not accessible by integration“ | – |
| `/repos/…/branches/main/protection/required_status_checks` | 404 | 404 „Required status checks not enabled“ | als Befund verwertet |
| `/repos/…/branches/main/protection/restrictions` | 404 | 404 „Push restrictions not enabled“ | als Befund verwertet |
| `/repos/…/codeowners/errors` | 404 | 404 Not Found | keine CODEOWNERS-Datei |
| `/repos/…/tags/protection` | 404 | 404 Not Found | Endpunkt nicht verfügbar; Tag-Schutz nicht prüfbar |

Mit 200 beantwortet und ausgewertet: `/repos/…`, `/branches`, `/branches/<b>/protection` (6 Branches), `/rulesets`, `/rules/branches/main`, `/labels`, `/milestones`, `/releases`, `/tags`, `/topics`, `/teams`, `/contributors`, `/languages`, `/community/profile`, `/deployments`, `/actions/workflows`, `/actions/workflows/<id>/runs`, `/actions/runs`, `/code-scanning/default-setup`, `/private-vulnerability-reporting`, `/immutable-releases`, `/interaction-limits` (leer), `/activity`, `/pulls`, `/issues`, `/commits/<sha>/check-runs`, `/commits/<sha>/status`.
