# Testseite nach dem Reset einrichten

**Stand:** 15.12.2026. Gilt für die Testseite `https://orgavela.com` nach einem vollständigen Zurücksetzen. Roadmap-Paket 0.2-B; die Rückmeldung am Ende ist zugleich die Bestandsaufnahme aus Paket 0.2-C.

Die Schritte führt der Betreiber im Browser aus. Das Installationspaket lädt er selbst hoch, oder ein Assistent installiert es über den Connector aus dem Release (Regel vom 15.12.2026). Dieses Repository hat keine Zugangsdaten zum Server. Ein Assistent darf die Testseite über den vom Betreiber eingerichteten Connector lesen und zum Testen des Plugins benutzen (Regel des Betreibers vom 14.12.2026). Was er dort tut, steht im Abnahmebericht der Version.

Die Reihenfolge ist wichtig: **Erst wird der Mailversand abgefangen, dann kommt UOP Core.** So verlässt keine E-Mail die Testseite, die WordPress oder UOP Core über die Mail-Funktion von WordPress verschicken. Die Grenzen stehen in Abschnitt 3.

## Was noch nicht geprüft ist

- Die Abschnitte zu Grundeinstellungen, Mail-Abfang und Installation sind am 14.12.2026 auf `orgavela.com` durchgespielt worden; das Ergebnis steht im [Abnahmebericht zu 0.2.0](abnahme-0.2.0-testseite.md). Ein Durchlauf nach einem tatsächlichen Zurücksetzen der Seite steht noch aus.
- Die Voraussetzungen aus Abschnitt 2 erfüllt der Hoster nach der [Bestandsaufnahme vom 14.12.2026](../evaluation/E6_TESTSEITE.md). Nach einem erneuten Zurücksetzen oder einem Umzug gilt das nicht ungeprüft weiter.
- Der Mail-Abfang hält eine Mail der Mail-Funktion von WordPress zurück. Die Bestätigung des Betreibers, dass sie nicht zusätzlich im Postfach ankam, und die Gegenprobe mit „Passwort vergessen?“ stehen aus.

## 1. WordPress-Grundeinstellungen

Nach dem Zurücksetzen als Administrator anmelden und einstellen:

| Wo | Was | Warum |
|---|---|---|
| Einstellungen → Lesen | „Suchmaschinen davon abhalten, diese Website zu indexieren“ ankreuzen | Eine Testseite gehört nicht in Suchergebnisse. |
| Einstellungen → Allgemein | „Jeder kann sich registrieren“ **nicht** ankreuzen | Niemand Fremdes soll ein Konto anlegen können. |
| Einstellungen → Allgemein | Sprache der Website: Deutsch. Zeitzone: Berlin | UOP Core bringt deutsche Texte mit; Zeiten sollen stimmen. |
| Einstellungen → Permalinks | „Beitragsname“ wählen und speichern | Spätere Versionen brauchen sprechende Adressen. |
| Dashboard → Aktualisierungen | WordPress auf den neuesten Stand bringen | UOP Core verlangt WordPress 6.9 oder neuer. |
| Benutzer | Nur das eigene Administratorkonto, mit langem, nur hier verwendetem Passwort | Keine Konten echter anderer Personen auf der Testseite. |

Vom Hoster vorinstallierte Plugins bleiben zunächst, wie sie sind. Ihre Namen gehören in die Rückmeldung (Abschnitt 7).

## 2. Voraussetzungen ablesen

**Werkzeuge → Website-Zustand → Bericht** öffnen. Dort stehen die Werte, die UOP Core braucht:

| Abschnitt im Bericht | Zeile | Verlangt |
|---|---|---|
| WordPress | Version | 6.9 oder neuer |
| Server | PHP-Version | 8.3 oder neuer |
| Datenbank | Server-Version | MySQL 8.0 oder neuer, oder MariaDB 10.11 oder neuer |
| Datenbank | Zeichensatz der Datenbank | `utf8mb4` |
| Datenbank | Erweiterung | `mysqli` |
| WordPress | Ist dies eine Multisite? | Nein |

Die Werte vom 14.12.2026 stehen in der [Bestandsaufnahme](../evaluation/E6_TESTSEITE.md); alle Zeilen waren erfüllt. Ist die PHP-Version zu alt, lässt sie sich im Kundenbereich des Hosters umstellen. Stimmt ein anderer Wert nicht, **nicht weitermachen**, sondern den Wert zurückmelden. UOP Core prüft Versionen, Zeichensatz, Speicher-Engine (InnoDB) und Datenbanktreiber bei der Aktivierung noch einmal und lehnt sie mit einer Meldung ab, wenn etwas fehlt; es wird dann nichts angelegt. Eine Multisite lehnt das Plugin nur bei der Aktivierung für das ganze Netzwerk ab; die Testseite soll trotzdem keine sein.

## 3. Mailversand abfangen, bevor UOP Core installiert wird

Dafür liegt im Repository ein kleines Hilfs-Plugin: `tools/testseite-mailabfang/uop-testseite-mailabfang.php`. Es hält jede E-Mail zurück, die WordPress oder ein Plugin verschicken will, und zeigt sie im Backend an. Nichts verlässt den Server.

1. Die Datei von GitHub herunterladen (auf der Seite der Datei: Schaltfläche „Download raw file“).
2. Die Datei in ein ZIP-Archiv packen. macOS: Rechtsklick → „komprimieren“. Windows: Rechtsklick → „Senden an → ZIP-komprimierter Ordner“.
3. In WordPress **Plugins → Plugin hinzufügen → Plugin hochladen**, die ZIP-Datei wählen, **Jetzt installieren**, dann **Plugin aktivieren**.
4. Oben im Backend steht jetzt auf jeder Seite der Hinweis „Mail-Abfang aktiv“.
5. **Werkzeuge → Abgefangene Mails** öffnen und **Testmail auslösen** klicken. Die Testmail muss in der Liste erscheinen.
6. Gegenprobe: abmelden, auf der Anmeldeseite „Passwort vergessen?“ für das eigene Konto auslösen, wieder anmelden. Die Mail zum Zurücksetzen muss in der Liste stehen und darf **nicht** im eigenen Postfach ankommen.

Erst wenn beide Mails in der Liste stehen und keine angekommen ist, geht es weiter. Das Hilfs-Plugin bleibt aktiv, solange die Seite eine Testseite ist.

Dazu drei Hinweise:

- Die Liste zeigt die letzten 50 Mails im Wortlaut, auch Links zum Zurücksetzen eines Passworts. Nach einem Test mit **Liste leeren** aufräumen.
- Abgefangen wird, was über die Mail-Funktion von WordPress läuft. Das ist der Weg, den WordPress selbst und UOP Core benutzen. Ein Plugin, das an WordPress vorbei versendet (eigener SMTP-Versand), erfasst es nicht. Deshalb auf der Testseite kein weiteres Mail-Plugin installieren.
- Wird das Hilfs-Plugin gelöscht, löscht es seine Liste mit.
- Das Hilfs-Plugin ist ein gewöhnliches Plugin. Bricht ein anderes Plugin schon beim Laden ab, kann die Mail von WordPress zum Wiederherstellungsmodus am Abfang vorbei an die Adresse des Administrators gehen. Auch eine Passwortänderung in Abschnitt 1, also vor dem Abfang, löst die Hinweis-Mail von WordPress an diese Adresse aus. An Dritte geht in beiden Fällen nichts.

Geprüft ist das Hilfs-Plugin auf einer Wegwerf-Installation (WordPress 7.2): Eine Mail an zwei Adressen und die Passwort-Mail von WordPress wurden festgehalten, der Mailversand wurde nicht erreicht.

## 4. UOP Core installieren

Weiter mit [Installation von Hand](installation-von-hand.md), Abschnitte 1 und 2.

## 5. Nach der Installation prüfen

1. **Werkzeuge → Website-Zustand**: Unter den bestandenen Tests stehen zwei Einträge des Plugins, „Die Datenbanktabellen von UOP Core sind aktuell“ und „Die Hintergrund-Warteschlange von UOP Core arbeitet“. Steht einer der beiden unter den Empfehlungen oder den kritischen Problemen, den Text des Eintrags zurückmelden. Den Eintrag zur Warteschlange eine halbe Stunde später noch einmal ansehen: Meldet er dann verspätete Hintergrundläufe, ruft der Hoster die Zeitsteuerung von WordPress zu selten auf (siehe [Installation von Hand](installation-von-hand.md), Abschnitt 4). Auf `orgavela.com` ist das der Stand vom 15.12.2026; die Einrichtung beim Hoster steht noch aus.
2. **Plugins**: Die Versionsnummer von UOP Core stimmt mit dem Release überein. Beim Plugin steht der Link „Vollständig entfernen“ (nicht anklicken; was er tut, steht in der Installationsanleitung, Abschnitt 6).
3. **Benutzer → Neuen Benutzer hinzufügen**: In der Auswahl „Rolle“ stehen fünf Rollen, die mit „UOP“ beginnen. Kein Konto anlegen, nur nachsehen.
4. **Werkzeuge → Abgefangene Mails**: Durch die Installation ist keine neue Mail dazugekommen.

Eine Bedienoberfläche hat UOP Core in dieser Version noch nicht. Mehr als diese vier Punkte gibt es nicht zu sehen.

## 6. Regeln für Testdaten

- Nur erfundene Personen. Keine echten Namen, Geburtsdaten, Adressen oder Telefonnummern, erst recht nicht von Kindern und Jugendlichen.
- E-Mail-Adressen von Testpersonen enden auf `@example.invalid`. Diese Endung kann es im Internet nicht geben.
- Keine Zugangsdaten, keine Bildschirmfotos mit Zugangsdaten und keine Inhalte der Seite in GitHub oder in einen Chat kopieren.
- Vor einer öffentlichen Nutzung wird die Seite vollständig zurückgesetzt (Roadmap, Freigabepunkt R19).

## 7. Was zurückmelden

Ohne Zugangsdaten und ohne Bildschirmfotos, als Text:

1. WordPress-Version, PHP-Version, Server-Version und Zeichensatz der Datenbank aus Abschnitt 2.
2. Namen der vom Hoster vorinstallierten Plugins und welches Theme aktiv ist.
3. Ergebnis von Abschnitt 3: Testmail und Passwort-Mail in der Liste, nichts angekommen?
4. Version von UOP Core und der Wortlaut der beiden Einträge im Website-Zustand.
5. Jede Fehlermeldung im Wortlaut, mit dem Schritt, bei dem sie erschien.
6. Alles, was in dieser Anleitung nicht gestimmt hat oder unklar war.

Die Rückmeldung wird im Abnahmebericht der Version festgehalten und ist die Grundlage für die weitere Prüfung auf dem Zielsystem.
