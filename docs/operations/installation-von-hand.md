# Installation von Hand

**Stand:** 15.12.2026. Gilt für die Testseite `https://orgavela.com` und für jede andere WordPress-Installation.

Für eine frisch zurückgesetzte Testseite zuerst [Testseite nach dem Reset einrichten](testseite-einrichten.md) durchgehen: Dort wird der Mailversand abgefangen, bevor das Plugin installiert wird.

Das Plugin wird als Paket eines GitHub-Release im WordPress-Backend hochgeladen (Entscheidung vom 14.12.2026). Dieses Repository hat keine Zugangsdaten zum Server und keinen Workflow, der auf ihn zugreift. Das ist derselbe Weg, den später jeder Nutzer des Plugins geht. Auf der Testseite darf seit dem 15.12.2026 auch ein Assistent das Release starten und das Paket über den Connector installieren; es ist dasselbe Paket mit derselben Prüfsumme, und was er tut, steht im Abnahmebericht der Version.

## Was geprüft ist und was nicht

- Geprüft am 14.12.2026 auf `orgavela.com` mit `0.2.0-alpha.1`: Release über den Workflow, Erstinstallation, Prüfung nach der Installation, Entfernen mit und ohne Daten. Das Ergebnis steht im [Abnahmebericht](abnahme-0.2.0-testseite.md).
- Geprüft am 15.12.2026 auf `orgavela.com`: das Update von `0.2.0-alpha.1` auf `0.2.0-alpha.2` bei aktivem Plugin, über den Connector direkt aus dem Release ([Abnahmebericht](abnahme-0.2.0-testseite.md), Abschnitt 9). Den Dialog „Aktuelle Version durch die hochgeladene ersetzen“ aus Abschnitt 3 hat dabei niemand gesehen.
- Geprüft am 16.12.2026 auf `orgavela.com`: das Update von `0.2.0-alpha.2` auf `0.3.0-alpha.1` bei aktivem Plugin, wieder über den Connector direkt aus dem Release ([Prüfung von 0.3.0 auf der Testseite](abnahme-0.3.0-testseite.md), Abschnitt 3). Es war das erste Update einer Website, auf der das Plugin schon lief und danach mehr konnte; eine Migration hatte es nicht.
- Geprüft am 23.12.2026 auf `orgavela.com`: das Update von `0.3.0-alpha.1` auf `0.3.0-alpha.2` auf demselben Weg (derselbe Bericht, Abschnitt 10).
- Noch nicht auf der Testseite geprüft: der Rückweg auf eine ältere Version (Abschnitt 5). Ihn prüft die CI am gebauten Paket.

Abweichungen von dieser Anleitung gehören in den Abnahmebericht der Version.

## Voraussetzungen

UOP Core verlangt:

- WordPress 6.9 oder neuer und PHP 8.3 oder neuer,
- MySQL 8.0 oder neuer oder MariaDB 10.11 oder neuer, mit der Speicher-Engine InnoDB und dem Zeichensatz `utf8mb4`,
- den Standard-Datenbanktreiber von WordPress (mysqli).

Die Werte stehen unter **Werkzeuge → Website-Zustand → Bericht**. Fehlt etwas, lehnt das Plugin die Aktivierung ab: WordPress zeigt eine Seite mit der Meldung, welche Voraussetzung fehlt, und das Plugin bleibt deaktiviert. Es wird dann nichts angelegt. Nach dem Beheben der Ursache lässt es sich erneut aktivieren.

In einem Netzwerk aus mehreren Websites (Multisite) lässt sich das Plugin nicht für das ganze Netzwerk aktivieren, nur auf einer einzelnen Website. Unterstützt und geprüft ist für 1.0.0 die einzelne WordPress-Installation.

## 1. Paket holen

1. Auf GitHub die Seite [Releases](https://github.com/orgavela/Orgavela-Plugin/releases) öffnen.
2. Beim gewünschten Release unter „Assets“ die Datei `uop-core-<Version>.zip` herunterladen. Die ZIP-Datei nicht entpacken. Die Einträge „Source code“ sind nicht das Installationspaket.

Gibt es für den gewünschten Stand noch kein Release, wird es zuerst erstellt: Ein Pull Request benennt im [Änderungsprotokoll](../../CHANGELOG.md) den Abschnitt „Unveröffentlicht“ in die Versionsnummer um. Nach dem Merge wird der Workflow „Release (Tag und GitHub-Release)“ gestartet, vom Betreiber oder, seit dem 15.12.2026, vom Assistenten. Von Hand geht das so:

1. Auf GitHub die Startseite des Repositorys öffnen. Neben dem obersten Commit von `main` muss ein grüner Haken stehen. Ein gelber Punkt heißt, die Prüfungen laufen noch (rund eine Viertelstunde); so lange warten.
2. Oben auf **Actions** klicken und links in der Liste **Release (Tag und GitHub-Release)** wählen.
3. Rechts auf **Run workflow** klicken. Bei „Use workflow from“ bleibt `main` stehen. In das Feld darunter (es beginnt mit „Version to publish“) die Versionsnummer ohne vorangestelltes `v` eintragen, zum Beispiel `0.2.0-alpha.1`, und auf den grünen Knopf **Run workflow** klicken.
4. Nach einigen Minuten steht das Release auf der Seite [Releases](https://github.com/orgavela/Orgavela-Plugin/releases), bei einer Alpha-, Beta- oder RC-Version mit dem Vermerk „Pre-release“.

Der Workflow veröffentlicht nur, wenn die eingegebene Nummer die Version von `main` ist, das Änderungsprotokoll einen Abschnitt für sie hat, es das Tag noch nicht gibt und die Prüfungen für genau diesen Commit grün sind. Sonst endet er rot, bevor etwas veröffentlicht ist; der rote Schritt nennt den Grund. Wird zwischen dem Merge und dem Start noch etwas anderes nach `main` gemergt, gehört es mit zum Release, ohne im Abschnitt zu stehen; deshalb den Workflow starten, bevor der nächste Pull Request gemergt wird.

**Prüfsumme vergleichen.** Neben der ZIP-Datei liegt eine Datei mit der Endung `.sha256`. Sie enthält die Prüfsumme des Pakets. Die Prüfsumme der heruntergeladenen Datei berechnen und vergleichen: unter macOS im Terminal mit `shasum -a 256 <Datei>`, unter Linux mit `sha256sum <Datei>`, unter Windows in der PowerShell mit `Get-FileHash <Datei>`. Der Vergleich zeigt, dass der Download vollständig und unverändert angekommen ist. Er zeigt nicht, dass das Release selbst echt ist, denn Paket und Prüfsumme kommen aus derselben Quelle.

## 2. Erstinstallation

1. Im WordPress-Backend als Administrator anmelden.
2. **Plugins → Plugin hinzufügen → Plugin hochladen** wählen.
3. Die ZIP-Datei auswählen und auf **Jetzt installieren** klicken.
4. Auf **Plugin aktivieren** klicken. Bei der Aktivierung legt das Plugin seine Datenbanktabellen an.

## 3. Update auf eine neuere Version

1. Wie bei der Erstinstallation **Plugins → Plugin hinzufügen → Plugin hochladen** wählen und die neue ZIP-Datei hochladen.
2. WordPress zeigt die installierte und die hochgeladene Version nebeneinander. Auf **Aktuelle Version durch die hochgeladene ersetzen** klicken.
3. Danach eine beliebige Seite im Backend aufrufen. Dabei bringt das Plugin die Datenbank auf den neuen Stand.

WordPress ersetzt die Dateien sofort, auch wenn das Plugin aktiv ist. Einen automatischen Rückbau bei einem Fehler gibt es auf diesem Weg nicht. Auf einer Seite mit echten Daten gehört deshalb vor jedes Update ein Backup.

## 4. Nach der Installation prüfen

1. **Werkzeuge → Website-Zustand** öffnen.
2. Dort stehen zwei Einträge des Plugins: die Datenbank (installierte und verlangte Version) und die Warteschlange. Beide sollen unter den bestandenen Tests stehen.
3. Unter **Plugins** die angezeigte Versionsnummer mit dem Release vergleichen.

Steht die Warteschlange unter den Empfehlungen mit dem Hinweis auf verspätete Hintergrundläufe, liegt das an der Zeitsteuerung der Website, nicht am Plugin: WordPress startet Hintergrundläufe bei Seitenaufrufen oder, wenn der Hoster das abgeschaltet hat, über einen Zeitgeber des Hosters. Der Zeitgeber soll `wp-cron.php` mindestens alle fünf Minuten aufrufen. Wie das beim Hoster eingerichtet wird, steht in dessen Hilfe unter „Cronjob“. Ohne pünktliche Zeitsteuerung gehen keine Daten verloren; Benachrichtigungen kommen später.

Zeigt der Website-Zustand einen Fehler, nennt er den Schritt, den Grund und den Zeitpunkt des nächsten automatischen Versuchs. Diese Angaben gehören in die Fehlermeldung an das Projekt; Zugangsdaten und Inhalte der Seite gehören nicht hinein.

## 5. Rückweg

- **Zurück auf eine ältere Version:** die ältere ZIP-Datei wie bei einem Update hochladen. Ist die Datenbank schon neuer als die Plugin-Dateien, lässt das Plugin sie unangetastet, arbeitet nicht und weist den Administrator darauf hin, dass die neuere Version nötig ist.
- **Plugin entfernen:** unter **Plugins** deaktivieren und löschen. Die Daten des Plugins bleiben dabei in der Datenbank erhalten: Tabellen, Einstellungen, Rollen und Rechte. Wird das Plugin wieder installiert, arbeitet es mit diesen Daten weiter. Beim Deaktivieren sagt das Plugin seine geplanten Hintergrundaufgaben ab; beim Aktivieren plant es sie neu.

## 6. Alles entfernen, auch die Daten

Dieser Weg ist für den Fall gedacht, dass das Plugin samt allem, was es gespeichert hat, von der Website verschwinden soll. Er lässt sich nicht rückgängig machen. Werden die Daten vielleicht noch gebraucht, gehört davor ein Backup. Grundlage ist [ADR 316](../specification/adr-316-sprache-deinstallation-hintergrundlaeufe.md).

1. Als Administrator **Plugins** öffnen. Beim Plugin auf **Vollständig entfernen** klicken. Der Link steht dort nur, solange das Plugin aktiv ist; ein schon deaktiviertes Plugin dafür noch einmal aktivieren.
2. Die Rückfrage lesen. Sie nennt, was gelöscht wird und was bleibt. Mit **Vollständige Entfernung vorbereiten** bestätigen. Bis hierhin ist nichts gelöscht.
3. Die Seite zeigt jetzt einen Hinweis mit der Uhrzeit, bis zu der die Vorbereitung gilt (30 Minuten). Mit **Zurücknehmen** lässt sie sich jederzeit aufheben.
4. Innerhalb dieser Zeit das Plugin **deaktivieren** und danach **löschen**.

Gelöscht werden dabei die Tabellen des Plugins, seine Einstellungen, seine fünf Rollen, seine Rechte bei allen Rollen und Konten und seine Hintergrundaufgaben. Der Speicher der mitgelieferten Warteschlangen-Bibliothek wird mitgelöscht, wenn kein anderes Plugin ihn benutzt.

Es bleiben alle WordPress-Konten (ein Konto, das nur eine UOP-Rolle hatte, bleibt ohne Rolle bestehen), alle Inhalte von WordPress und die Daten anderer Plugins.

Läuft die Zeit ab, bevor das Plugin gelöscht ist, gilt wieder die Regel aus Abschnitt 5: Löschen behält die Daten.

**Für die Testseite:** Das vollständige Zurücksetzen der Website vor einer öffentlichen Nutzung ersetzt dieser Weg nicht. Er entfernt nur, was das Plugin gespeichert hat.

## Was es nicht mehr gibt

Bis zum 14.12.2026 enthielt das Repository zwei Installations-Workflows (SSH und SFTP), eine tägliche Server-Prüfung über SSH und das Environment `orgavela-ionos` mit den Zugangsdaten. Die Workflows sind von `main` entfernt. Das Environment und seine Secrets löscht der Betreiber unter Settings → Environments; ob das geschehen ist, steht in den [Entscheidungen](../ENTSCHEIDUNGEN.md) unter „Offen“. Bis dahin gilt der Satz „keine Zugangsdaten“ für die Dateien auf `main`, nicht für die Einstellungen des Repositorys.
