# OrgaVela (IONOS): GitHub Actions → SFTP/SSH

**Stand:** 12.10.2026, aktualisiert am 14.12.2026. **Nur:** https://orgavela.com, UOP Core und Repository `orgavela/Orgavela-Plugin` (früher `janjrre/Projekt-Wordpress-Plugin`; die alte Adresse leitet weiter). **Striktes Verbot:** Änderungen an Dreamloud oder Verwendung des Dreamloud-Hostings.

> **Aktualisierung 14.12.2026 (Betreiberentscheidung D2, Aufräumpunkt A-03):**
>
> - Der Workflow läuft nur noch im Repository `orgavela/Orgavela-Plugin`. Vorher prüfte er den alten Repository-Namen und lief deshalb gar nicht.
> - **Paketquelle:** Das Paket wird im selben Lauf aus dem Commit von `main` gebaut (Workflow [build-package.yml](../../.github/workflows/build-package.yml), zweimal gebaut und verglichen). Der Branch `staging/uop-plugin-package` wird nicht mehr gelesen. Version, Commit und SHA-256 stehen in der Zusammenfassung des Laufs; der Installationsteil vergleicht die Prüfsumme des übertragenen Pakets mit der des Bauschritts. Das Feld `expected_sha256` ist freiwillig: wenn es ausgefüllt ist, muss das gebaute Paket genau diese Prüfsumme haben.
> - **Neue Betriebsart `replace`:** ersetzt ein vorhandenes, **deaktiviertes** UOP-Plugin durch das Paket des Laufs. Ist das Plugin aktiv, bricht der Lauf ohne Änderung ab. Der bisherige Pluginordner wird erst entfernt, wenn die neue Version nachweislich installiert ist; bei jedem Fehler wird er zurückgestellt. Keine Aktivierung, keine Datenbankmigration.
> - Der Teil, der auf dem Server läuft, liegt jetzt in [scripts/ci/orgavela-install-remote.sh](../../scripts/ci/orgavela-install-remote.sh). Er ist gegen ein Wegwerf-WordPress in Docker geprüft ([Probe](../evaluation/probes/d2/install-remote-probe.sh)).
> - **Nicht nachgewiesen:** ein Lauf gegen `orgavela.com`. Die Seite ist seit dem Reset nicht erreichbar, und ob Umgebung und Zugangsdaten `orgavela-ionos` in diesem Repository hinterlegt sind, ist offen.
>
> Die Abschnitte unten beschreiben Einrichtung und Sicherheitsgrenzen weiterhin zutreffend. Wo sie den Paket-Branch oder eine Pflicht-Prüfsumme nennen, gilt diese Aktualisierung.

## Architektur und Sicherheitsgrenzen

Die GitHub-Action [deploy-orgavela-ssh.yml](../../.github/workflows/deploy-orgavela-ssh.yml) ist nur auf `main` freigegeben: über **manuelles `workflow_dispatch`** oder bei einer **gezielten Änderung an `.github/deploy-requests/orgavela.json`** (nach Einrichtung und freigegebenem Auftrag). Sie verwendet die GitHub-Deployment-Umgebung `orgavela-ionos` und ausschließlich die dort konfigurierten Secrets. Sie setzt **keinen** fremden SSH-Hostschlüssel automatisch als vertrauenswürdig voraus: der hinterlegte `known_hosts`-Eintrag muss zur IONOS-Hostidentität passen.

**Ohne SSH-Shell:** Der [SFTP-only-Workflow](../../.github/workflows/deploy-orgavela-sftp.yml) und dessen [separate Anleitung](orgavela-ionos-sftp-deployment.md) sind der sichere Fallback. Diese Alternative läuft ausschließlich manuell und verlangt statt `IONOS_WP_ROOT` die eigene Variable `IONOS_SFTP_ROOT`. Niemals beide Deployment-Wege parallel auf derselben Website ausführen.

Betriebsarten:
- `probe`: SSH-Anmeldung und rein lesende Prüfungen, einschließlich WordPress-Verzeichnis, `WP-CLI`, HTTPS-Adresse **genau `https://orgavela.com`**, vorhandener Schreibrechte und `unzip`. **Keine Datei-Uploads und keine Änderungen am Ziel.**
- `upload`: Erstinstallation. Nur nach erfolgreichem `probe` und zusätzlicher Eingabe `orgavela.com`. Nimmt das im selben Lauf gebaute `uop-core.zip`, prüft ZIP-Struktur und SHA-256 gegen den Bauschritt (und gegen `expected_sha256`, falls angegeben), transferiert es verschlüsselt per SSH/SCP und installiert ausschließlich den neuen Pluginordner. Verweigert, wenn `uop-core` schon vorhanden ist. **Keine Aktivierung, keine Datenbankmigration, keine weiteren WordPress-Änderungen.**
- `replace` (seit 14.12.2026): wie `upload`, aber für ein vorhandenes, **deaktiviertes** Plugin. Verweigert bei aktivem Plugin, bei Multisite und wenn kein Plugin vorhanden ist. Bei jedem Fehler werden die bisherigen Dateien zurückgestellt.

**Wichtig:** `replace` tauscht nur Dateien. Datenbankinhalte bleiben unberührt; ein Zurück zu einem früheren Datenstand ist auf der Testseite der vollständige Reset durch den Betreiber. Für eine Seite mit echten Daten ist dieser Weg nicht gedacht. Die SHA-Prüfung ist eine Dateiintegritätsprüfung, ersetzt aber kein unabhängiges Code-/Security-Review. Keine Tests mit echten Teilnehmerdaten. `orgavela.com` ist aktuell eine Live-Adresse und darf nicht als private Stagingumgebung betrachtet werden, solange Zugangsschutz/Suchmaschinenindexierung nicht geprüft sind.

## 1. Dedizierten IONOS-Zugang anlegen (durch Kontoinhaber)

1. IONOS → **Menü → Web-Projekte → OrgaVela / orgavela.com → Einstellungen → Erweiterte Einstellungen → SFTP & SSH**. [Offizielle IONOS-Anleitung](https://www.ionos.de/hilfe/wordpress/administration-von-wordpress/sftp-benutzer-fuer-wordpress-anlegen/).
2. **Neues Konto erstellen**, möglichst nur für diese WordPress-Installation. Wenn die Auswahl besteht, **SFTP + SSH** aktivieren und den Zugriff auf das OrgaVela-Projekt begrenzen. Kein Zugang zu Dreamloud oder anderen Projekten erteilen.
3. IONOS **SFTP-Serverhostname**, **Benutzername**, **Passwort** und den tatsächlichen absoluten WordPress-Installationspfad ermitteln. Port im Workflow: **22**. Das SFTP/SSH-Konto darf WordPress-Plugin-Dateien schreiben und SSH-/WP-CLI-Befehle ausführen können.
4. **Keine Passwörter, Zugangsschlüssel, DB-Credentials oder `wp-config.php` in Chats oder GitHub-Issues/Commits veröffentlichen.**

Wenn der Pfad unklar ist: zunächst selbst eine SSH-Terminalverbindung herstellen und im zugewiesenen Projektverzeichnis nach `wp-config.php`, `wp-content/plugins` und dem absoluten `pwd` suchen. Der Wert für `IONOS_WP_ROOT` ist der **absolute Pfad zum Verzeichnis, das `wp-config.php` und `wp-content` enthält**. Das Workflow-Skript prüft diese Eigenschaft erneut und bricht bei Abweichungen ab. Wenn IONOS WP-CLI nicht als `wp` im PATH bereitstellt, schlägt der Verbindungstest bewusst fehl; zuerst den unterstützten CLI-Aufruf klären statt die Site-ID-Prüfung zu entfernen.

## 2. SSH-Hostidentität unabhängig prüfen

Der Hostschlüssel muss vor dem Eintrag in GitHub unabhängig verifiziert werden. Auf einem lokalen Rechner kann `ssh-keyscan -p 22 HOSTNAME > ionos_known_hosts` die öffentliche Hostschlüssel-Zeile erfassen; `ssh-keygen -lf ionos_known_hosts` zeigt den Fingerabdruck. **Das blinde Vertrauen in `ssh-keyscan` allein ist unsicher.** Den Fingerabdruck mit den aktuellen [offiziellen IONOS-Fingerabdrücken](https://www.ionos.de/hilfe/hosting/ssh-zugaenge-einrichten-und-verwalten/uebersicht-der-ssh-fingerabdruecke-im-ionos-webhosting/) oder einer ausdrücklich vom Anbieter bestätigten Hostidentität vergleichen. Erst den **verifizierten** `known_hosts`-Inhalt als Secret eintragen. Bei WordPress-Hosting können die veröffentlichten Webhosting-Fingerabdrücke abweichen; dann den zuständigen IONOS-Support fragen, keinesfalls unkontrolliert die SSH-Hostprüfung abschalten.

**Vereinfachung vom 12.10.2026:** Der SSH-Workflow liest bei fehlendem `IONOS_KNOWN_HOSTS`-Secret den öffentlichen ED25519-Hostschlüssel direkt vom IONOS-Server aus, überprüft **vor jeder Verbindung** dessen SHA-256-Fingerprint gegen die offizielle IONOS-Webhosting-Referenz `SHA256:1gx2w8Rtv3wCgi7Jh8myf/KVd72cRQbow03UP8P095Q` und verweigert bei Abweichung den Zugriff. [IONOS-Fingerprintquelle](https://www.ionos.de/hilfe/hosting/ssh-zugaenge-einrichten-und-verwalten/uebersicht-der-ssh-fingerabdruecke-im-ionos-webhosting/). Ein eigener, bereits unabhängig verifizierter `known_hosts`-Eintrag kann weiterhin als optionaler Secret-Override verwendet werden. Eine andere Hostidentität ist niemals durch Blindakzeptanz freizuschalten.

## 3. Geschützte GitHub-Umgebung erstellen

Im **UOP-Repository** (nicht in Dreamloud!) die [GitHub-Environments](https://github.com/orgavela/Orgavela-Plugin/settings/environments) öffnen und die Umgebung **`orgavela-ionos`** anlegen. Wenn verfügbar, erlaubte Deployment-Branches auf **`main`** begrenzen und erforderliche Reviewer aktivieren; das Workflow-Skript kontrolliert den Branch ebenfalls.

In dieser Umgebung unter **Environment secrets** genau diese Namen anlegen:

| Name | Wert |
| --- | --- |
| `IONOS_SSH_HOST` | SSH/SFTP-Serverhostname, **nicht automatisch orgavela.com** |
| `IONOS_SSH_USER` | Dedizierter IONOS-SSH/SFTP-Benutzer |
| `IONOS_SSH_PASSWORD` | Passwort des dedizierten Kontos, **nur in GitHub Secret** |
| `IONOS_KNOWN_HOSTS` (optional) | Unveränderter, unabhängig geprüfter `known_hosts`-Eintrag nur, wenn die automatische offizielle IONOS-Fingerprintprüfung für diesen Host nicht zutrifft. |

Unter **Environment variables** zusätzlich:

| Name | Wert |
| --- | --- |
| `IONOS_WP_ROOT` | Absoluter WordPress-Installationspfad auf dem IONOS-SSH-Host, z. B. `/home/<ionos-benutzer>/htdocs` **nur falls tatsächlich so geprüft** |

Weder diese Secrets noch das Passwort dürfen im Repository als Datei oder im Chat übermittelt werden. Die `known_hosts`-Zeile ist kein persönlicher Geheimschlüssel, wird zur Vermeidung eines versehentlichen Hostwechsels dennoch zentral verwaltet.

## 4. Verbindung testen

[Workflow auf GitHub starten](https://github.com/orgavela/Orgavela-Plugin/actions/workflows/deploy-orgavela-ssh.yml) → **Run workflow** → Branch `main` → `operation = probe`. Keine Zielbestätigung oder SHA für Probe notwendig.

Erwartet: `Verified OrgaVela WordPress root, SSH identity and plugin write access.` Bei Fehler: nur die Fehlermeldung (ohne Secrets) im Arbeitsprotokoll festhalten und Ursachen prüfen. Ohne erfolgreichen Probe-Lauf **kein** Upload.

## 4a. GitHub-Commit als automatischer Deployment-Auslöser

Zusätzlich zum manuellen `Run workflow` läuft der Workflow **nur dann auf einen Push nach `main`**, wenn die exakt benannte Datei `.github/deploy-requests/orgavela.json` erstellt oder geändert wird. Dadurch kann der autorisierte Coding-Assistent nach Einrichtung der Secrets künftig einen Verbindungstest oder einen vorher freigegebenen Paket-Upload direkt mit einem GitHub-Commit anstoßen. **Andere Repository-Commits lösen kein Hosting-Deployment aus.**

Beispiel für die erste, ausschließlich lesende Verbindungsprüfung:

```json
{
  "request_id": "first-ssh-check",
  "operation": "probe",
  "confirm_target": "",
  "expected_sha256": ""
}
```

Für einen Upload muss später `operation` auf `upload` (oder `replace`) und `confirm_target` auf `orgavela.com` gesetzt werden; `expected_sha256` darf leer bleiben oder den erwarteten 64-stelligen SHA-256-Wert enthalten. `request_id` kann zur Nachvollziehbarkeit geändert werden. Die bereits vorhandenen Sicherheitsprüfungen, Branch-Festlegung, Hostschlüsselprüfung und GitHub-Environment-Gates gelten genauso wie beim manuellen Lauf. **Diese Triggerdatei jetzt noch nicht erstellen**, bevor der Zugang eingerichtet und der erste Probe-Lauf vorbereitet ist; andernfalls scheitert der automatische Job wegen fehlender Secrets. Deployment-Trigger nur nach ausdrücklichem Projektauftrag und mit dokumentierten Sicherheits-Gates verändern.

## 5. Plugin-Paket hochladen oder ersetzen

Seit dem 14.12.2026 baut der Lauf das Paket selbst aus dem Commit von `main`, auf dem er gestartet wird. Vor dem Start prüfen, dass die Pflichtprüfungen für diesen Commit grün sind. (Historisch: Das Paket der ersten Installation stammte vom Branch `staging/uop-plugin-package`, `source_sha=4f2c4df800caf1e5708f05cce9536a7afb34aaa0`, `sha256=acbebdd9df25d996848bbca6ebe6726ee1a986207fc7c7b818474dc93134267a`.)

Workflow → **Run workflow** → Branch `main` → `operation=upload` (Erstinstallation) oder `operation=replace` (vorhandenes, deaktiviertes Plugin ersetzen), `confirm_target=orgavela.com`; `expected_sha256` freiwillig.

Erwartet: `UOP plugin files installed (upload|replace, version …) - NOT activated, no database migration.`. Anschließend `mosmcp__plugin-list` lesen, UOP-Dateien und Version verifizieren, separate Sicherheits-/Backup-Gates für **Aktivierung/Migration** prüfen und erst dann aktivieren. Die Plugin-Berechtigung für Aktivierung ist über den bereits auf `orgavela.com` verbundenen WordPress-MCP vorhanden.

## Kosten, Fehlerfälle, Übergabe

GitHub-hosted Actions und IONOS-Zugang nur innerhalb bereits freigegebener Tarifleistungen verwenden; **keine automatischen zusätzlichen Verträge**. Fehlgeschlagene Probe verursacht keine WordPress-Schreiboperation. Fehlgeschlagener erstmaliger ZIP-Upload versucht, die neu angelegte Plugininstallation wieder zu entfernen; ein fehlgeschlagenes `replace` stellt den bisherigen Pluginordner zurück. Ausfälle müssen vor einem erneuten Lauf überprüft werden. Bleibt nach einem abgebrochenen Lauf ein Ordner `.uop-previous-<Laufnummer>` im Startverzeichnis des Zugangs zurück, enthält er die bisherigen Plugindateien und wird nicht automatisch gelöscht. Aktive Pluginversionen werden nie ersetzt.

Nach **jedem** Verbindungs-/Uploadversuch: Auftrag, Wahl des Weges, Branch/Commit, Workflow-Run-ID, Prüfergebnis und nächster Schritt in `docs/operations/ASSISTANT_WORK_LOG.md` dokumentieren, ohne Secrets oder vertrauliche Hostdetails zu veröffentlichen.
