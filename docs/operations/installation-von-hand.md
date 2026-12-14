# Installation von Hand

**Stand:** 14.12.2026. Gilt für die Testseite `https://orgavela.com` und für jede andere WordPress-Installation.

Für eine frisch zurückgesetzte Testseite zuerst [Testseite nach dem Reset einrichten](testseite-einrichten.md) durchgehen: Dort wird der Mailversand abgefangen, bevor das Plugin installiert wird.

Der Betreiber lädt das Plugin selbst im WordPress-Backend hoch (Entscheidung vom 14.12.2026). Dieses Repository hat keine Zugangsdaten zum Server und keinen Workflow, der auf ihn zugreift. Das ist derselbe Weg, den später jeder Nutzer des Plugins geht.

## Was noch nicht geprüft ist

- Der Workflow „Release (Tag und GitHub-Release)“ ist bis zu diesem Stand noch nie gelaufen.
- Diese Anleitung ist auf `orgavela.com` noch nicht durchgespielt worden.

Der erste Durchlauf ist deshalb zugleich die Prüfung der Anleitung. Abweichungen gehören in den Abnahmebericht der Version.

## 1. Paket holen

1. Auf GitHub die Seite [Releases](https://github.com/orgavela/Orgavela-Plugin/releases) öffnen.
2. Beim gewünschten Release die Datei `uop-core-<Version>.zip` herunterladen. Die ZIP-Datei nicht entpacken.

Gibt es für den gewünschten Stand noch kein Release, wird es zuerst erstellt: Ein Pull Request benennt im [Änderungsprotokoll](../../CHANGELOG.md) den Abschnitt „Unveröffentlicht“ in die Versionsnummer um. Nach dem Merge startet der Betreiber den Workflow „Release (Tag und GitHub-Release)“:

1. Auf GitHub die Startseite des Repositorys öffnen. Neben dem obersten Commit von `main` muss ein grüner Haken stehen. Ein gelber Punkt heißt, die Prüfungen laufen noch (rund eine Viertelstunde); so lange warten.
2. Oben auf **Actions** klicken und links in der Liste **Release (Tag und GitHub-Release)** wählen.
3. Rechts auf **Run workflow** klicken. Bei „Use workflow from“ bleibt `main` stehen. In das Feld darunter (es beginnt mit „Version to publish“) die Versionsnummer ohne vorangestelltes `v` eintragen, zum Beispiel `0.2.0-alpha.1`, und auf den grünen Knopf **Run workflow** klicken.
4. Nach einigen Minuten steht das Release auf der Seite [Releases](https://github.com/orgavela/Orgavela-Plugin/releases), bei einer Alpha-, Beta- oder RC-Version mit dem Vermerk „Pre-release“.

Der Workflow veröffentlicht nur, wenn die eingegebene Nummer die Version von `main` ist, das Änderungsprotokoll einen Abschnitt für sie hat, es das Tag noch nicht gibt und die Prüfungen für genau diesen Commit grün sind. Sonst endet er rot, bevor etwas veröffentlicht ist; der rote Schritt nennt den Grund. Wird zwischen dem Merge und dem Start noch etwas anderes nach `main` gemergt, gehört es mit zum Release, ohne im Abschnitt zu stehen; deshalb den Workflow starten, bevor der nächste Pull Request gemergt wird.

**Optional, Prüfsumme vergleichen.** Neben der ZIP-Datei liegt eine Datei mit der Endung `.sha256`. Sie enthält die Prüfsumme des Pakets. Wer sichergehen will, dass der Download unverändert ist, berechnet die Prüfsumme der heruntergeladenen Datei und vergleicht sie: unter macOS im Terminal mit `shasum -a 256 <Datei>`, unter Windows in der PowerShell mit `Get-FileHash <Datei>`.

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
2. Dort stehen zwei Einträge des Plugins: die Datenbank (installierte und verlangte Version) und die Warteschlange. Beide sollen ohne Befund sein.
3. Unter **Plugins** die angezeigte Versionsnummer mit dem Release vergleichen.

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

Bis zum 14.12.2026 enthielt das Repository zwei Installations-Workflows (SSH und SFTP), eine tägliche Server-Prüfung über SSH und das Environment `orgavela-ionos` mit den Zugangsdaten. Diese Teile sind entfernt. Das Environment und seine Secrets kann der Betreiber unter Settings → Environments löschen.
