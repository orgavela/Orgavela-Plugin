# Zweitprüfung von 0.3.0

**Stand:** 15.12.2026. Dieser Bericht wächst mit jedem Paket der Version 0.3.0 „Einrichten“. Bisher geprüft: Paket 0.3-A (Profilfelder, Profilwerte, Bedingungen, Formulare, ADR 311 und 312), Paket 0.3-B (Veranstaltungen, ADR 317) und Paket 0.3-C (REST-Schnittstelle, ADR 318).

Die [Roadmap](../ROADMAP.md) verlangt in Regel 6.1 Nummer 3 für jedes Paket eine unabhängige Prüfung ohne Kenntnis der ersten Ergebnisse.

## 1. Paket 0.3-A

### 1.1 Ergebnis

**Kein Befund der Schwere „kritisch“ oder „hoch“.** Drei Befunde „mittel“, neun „niedrig“, drei Hinweise.

Die Prüfung hat keinen Weg über die Grenze einer Organisation gefunden, keinen Weg, ein Formular ohne das Recht dafür zu ändern, keine Altersregel, die bei fehlendem oder unlesbarem Geburtsdatum als erfüllt gilt, und keinen Wert im Protokoll oder in einem gespeicherten Ereignis.

Alle drei mittleren und acht der neun niedrigen Befunde sind im selben Pull Request behoben (Abschnitt 1.3). Ein niedriger Befund ist als beabsichtigt festgehalten (N-05). Aus den Hinweisen bleiben Punkte für spätere Pakete (Abschnitt 1.5).

### 1.2 Wie geprüft wurde

Ein eigener Prüfer (KI-Assistent in frischer Sitzung) bekam eine Arbeitskopie mit dem Stand des Pull Requests 118 vor den Korrekturen (Commit `4426f6e`, Vergleich mit `main` auf `a42f1d9`, 36 Dateien) und den Auftrag, nur zu berichten, was er selbst gelesen oder ausgeführt hat. Die Ergebnisse der ersten Prüfung, den Text des Pull Requests und die übrigen Berichte kannte er nicht.

Ausgeführt hat er: die Unit-Tests (61 Tests, grün), die ganze Integrationssuite auf MariaDB 10.11 (93 Tests, grün), die Tests zu Profil und Formular auf MySQL 8.0 (14 Tests, grün), einen eigenen Integrationstest mit Proben gegen die Dienste mit echten Rollen und sechs eigene Skripte gegen die Regeln für Bedingungen, Felder und Formulare. „Nachgestellt“ heißt unten: Der Prüfer hat Code ausgeführt und die Ausgabe zitiert.

Der Assistent, der das Paket umgesetzt hat, hat jeden Befund danach am Code nachvollzogen, behoben oder begründet stehen gelassen und zu jeder Korrektur einen Test geschrieben.

Nicht geprüft hat der Prüfer: einen echt gleichzeitigen Lauf auf zwei Verbindungen (der Wettlauf um einen Schlüssel wurde erzwungen), die ganze Integrationssuite auf MySQL 8.0, die Rechte-Tabelle Buchstabe für Buchstabe, die Stilprüfung, die statische Analyse und die Statusdokumente. Diese Teile laufen in der CI und liefen vor dem Commit auf dem Rechner des umsetzenden Assistenten.

### 1.3 Befunde und Umgang

| Kennung | Schwere | Was falsch war | Nachgestellt | Umgang |
|---|---|---|---|---|
| N-01 | mittel | Ein Konto, das Mitarbeiter der Organisation und zugleich die Person selbst ist, konnte das eigene Geburtsdatum über seine Zuständigkeit ändern. ADR 311 Nummer 2 schließt das aus. | ja | Behoben mit einer allgemeinen Regel: Was ein Feld für die Person und für eine Vertretung schließt, ändern beide auch über eine eigene Zuständigkeit nicht ([ADR 315](../specification/adr-315-rechte-und-zugangswege.md) Nummer 15). Zwei neue Konten und 14 neue Feldzeilen in der Rechte-Tabelle. |
| N-02 | mittel | Ein Geburtsdatum mit unmöglichem Jahr (`0014-05-06`) wurde gespeichert und machte die Person für jede Altersregel zum Erwachsenen. | ja | Behoben: Als Geburtsdatum wird nur gespeichert, was höchstens 150 Jahre zurück und nicht in der Zukunft liegt. Ein Alter über 150 Jahre ergibt in der Altersregel „unbekannt“. Daten vor dem Jahr 1000 nimmt kein Datumsfeld an. |
| N-03 | mittel, noch ohne Wirkung | „Gleich“, „ungleich“, „enthalten in“ und „nicht enthalten in“ ergaben für Werte verschiedener Art falsch oder wahr statt unbekannt; die Verneinung wurde damit zu einem Ja. Noch ruft nichts die Auswertung auf. | ja | Behoben: Werte verschiedener Art und eine Auswahl aus nur leeren Einträgen sind unbekannt ([ADR 312](../specification/adr-312-dreiwertige-bedingungen.md)). |
| N-04 | niedrig | In einer archivierten Organisation ließ sich ein Profilfeld anlegen. | ja | Behoben: abgelehnt, solange die Organisation nicht aktiv ist. |
| N-05 | niedrig | Wer Profile ändern darf, bekommt für ein Feld, das er nicht ändern darf, eine andere Antwort als für ein Feld, das es nicht gibt. | ja | Beabsichtigt und in ADR 315 festgehalten: Diese Konten sehen die Felder ihrer Organisation ohnehin. Für Konten ohne das Recht bleibt die Ablehnung immer dieselbe; der Text im Änderungsprotokoll sagt das jetzt genau. |
| N-06 | niedrig | Belegten zwei Anfragen im selben Augenblick denselben Schlüssel, bekam die zweite einen Datenbankfehler statt der zugesagten Meldung. | ja, erzwungen | Behoben für Felder und Formulare; Test mit zweiter Datenbankverbindung. |
| N-07 | niedrig | Text, der kein gültiges UTF-8 ist, wurde angenommen und von der Datenbank verändert gespeichert, auf MariaDB anders als auf MySQL. | ja, auf beiden | Behoben: wird abgelehnt (Bezeichnung, Auswahlwerte, Zweck, Textwerte, Titel und Inhalt eines Formulars). |
| N-08 | niedrig | Die gültigen Auswahlwerte „1“ und „01“ galten zusammen als Doppelung. | ja | Behoben: Auswahlwerte werden als Text verglichen. |
| N-09 | niedrig | Eine Zahl mit vielen Stellen wurde stillschweigend gerundet; was angenommen wurde, hing von einer Einstellung des Servers ab. | ja | Behoben: Die Zahl wird mit allen angegebenen Stellen gespeichert oder abgelehnt. |
| N-10 | niedrig | Text, der wie eine Zahl aussieht („01234“, „1e2“), wurde als Zahl verglichen. | ja | Behoben: Als Zahl gilt nur die Form, in der das Plugin Zahlen speichert. |
| N-11 | niedrig | Beginn der Veranstaltung mit der Abweichung `+99:00` angenommen; ältere Namen von Zeitzonen machten jede Altersregel unbekannt; eine Angabe, die kein Text ist, endete in einem Programmfehler. | ja | Behoben: höchstens 14 Stunden Abweichung; jeder Name, den der Server kennt; sonst „unbekannt“. |
| N-12 | niedrig | Tests: Die beiden Zeilensperren ließen sich entfernen, ohne dass ein Test es merkte; ein Fall bestand aus einem anderen Grund als dem genannten; mehrere Regeln hatten keinen Test. | ja | Behoben: Test mit zweiter Verbindung, der beim Speichern eines Entwurfs, beim Veröffentlichen und beim Ersetzen eines Wertes prüft, dass niemand dazwischenkommt; die fehlenden Fälle sind ergänzt. Gegenprobe siehe 1.4. |
| N-13 | Hinweis | Texte, die mehr oder anderes sagten als der Code: Zahl der Ebenen und Größe der Liste in ADR 312, drei Kommentare im Code, die Größenangabe und die fehlenden Namen der fünf neuen Ereignisse im Änderungsprotokoll. | zum Teil | Texte berichtigt. Dass niemand die Formulare einer archivierten Organisation lesen kann, ist in ADR 315 festgehalten und wird mit Paket 0.3-F entschieden. |
| N-14 | Hinweis | Eingaben, die angenommen werden und es vielleicht nicht sollten (Liste in 1.5). Leere Angaben (`null`) für Bedingung, Auswahl und Einwilligung wurden gespeichert, wie sie kamen. | ja | `null` wird jetzt abgelehnt. Der Rest steht in 1.5. |
| N-15 | Hinweis | Grenzen und Sperren (Liste in 1.5). | zum Teil | Kein Fehler; für spätere Pakete vermerkt. |

### 1.4 Prüfungen nach den Korrekturen

Auf dem Stand mit den Korrekturen liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request 118.

Gegenproben:

- Mit entfernten Zeilensperren schlägt der neue Sperrtest in allen drei Fällen fehl; mit Sperren besteht er.
- Die Rechte-Tabelle wurde neu erzeugt und mit einem Skript gegen die vorige verglichen: 525 Zeilen für Aktionen und 42 Zeilen für Felder sind bis auf die beiden neuen Spalten buchstabengleich, 14 Feldzeilen für Person 2 sind neu, die Tabelle der Rechte je Rolle ist unverändert.

**Nicht erneut unabhängig geprüft** sind die Korrekturen selbst, darunter die neue Regel in ADR 315 Nummer 15. Sie sind getestet und stehen in der Rechte-Tabelle; einen zweiten Blick eines unbeteiligten Prüfers bekommen sie mit der Zweitprüfung des nächsten Pakets, das auf ihnen aufbaut.

### 1.5 Was für spätere Pakete bleibt

Gesammelt in [Issue 119](https://github.com/orgavela/Orgavela-Plugin/issues/119):

| Punkt | Woher | Gehört zu |
|---|---|---|
| Bezeichnungen und Werte dürfen Markup und Steuerzeichen enthalten. Das ist beim Speichern richtig; jede Ausgabe muss maskieren. | N-14 | 0.3-D, 0.3-E, 0.3-F (jede Seite, die sie anzeigt) |
| Eine Bedingung darf einen Operator verwenden, der zum Feld nicht passt („kleiner als“ auf einem Textfeld). Ein solches Feld wird nie angezeigt. Beim Veröffentlichen sind die Typen bekannt; dort ließe es sich ablehnen. | N-14 | 0.3-F |
| Eine Altersgrenze lässt sich auch ohne Altersregel schreiben, als Datumsvergleich auf ein Feld, das die Person ändern darf. ADR 311 schützt nur die beiden Altersoperatoren. Der Editor soll zur Altersregel führen. | N-14 | 0.3-F |
| Die Schutzstufe „intern“ behält die Voreinstellung „die Person darf sehen und ändern“. Wer nur die Stufe setzt, zeigt der Person eine interne Notiz. | N-14 | 0.3-E, Frage an den Betreiber in [Entscheidungen](../ENTSCHEIDUNGEN.md) |
| Formulare einer archivierten Organisation kann niemand lesen. | N-13 | 0.3-F |
| Das Ersetzen eines Wertes sperrt die Zeile der Person und die des Feldes; alle Änderungen eines Feldes in einer Organisation warten aufeinander. Bei einem Import spürbar. | N-15 | 0.6.0 (Import) |
| Ein Formular, dessen Bedingungen mehr als 100 verschiedene Profilfelder lesen, wird beim Veröffentlichen abgelehnt. Ein Profil mit mehr als 10.000 Wertezeilen kann niemand lesen. Beides lehnt ab, statt etwas preiszugeben. | N-15 | 0.3-E, 0.3-F (Grenzen in der Bedienung nennen) |
| Auswertung im ungünstigsten Fall: etwa 0,4 Sekunden je Person bei 100 Feldern mit langen Listen. | N-15 | 0.5.0 (Warteliste prüft viele Anmeldungen neu) |
| Die Dienste bekommen die Uhrzeit vom Aufrufer. Ein Zugang von außen darf keinen Wert des Aufrufers durchreichen. | N-15 | 0.3-C |

### 1.6 Was das für die Stufe heißt

Paket 0.3-A hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald der Pull Request 118 gemergt ist: Die Zweitprüfung hat keinen hohen oder kritischen Befund hinterlassen. „Auf der Testseite bestätigt“ ist es nicht; das Paket hat noch keine Bedienoberfläche und kommt erst mit einem Release von 0.3.0 auf die Testseite.

## 2. Paket 0.3-B

### 2.1 Ergebnis

**Kein Befund der Schwere „kritisch“ oder „hoch“.** Vier Befunde „mittel“, elf „niedrig“, zwei Hinweise.

Die Prüfung hat keinen Weg gefunden, auf dem ein Konto ohne das Recht dafür eine Veranstaltung, ihre Einstellungen oder ihre Termine ändert oder endgültig löscht, keinen Schreibzugriff über die Grenze einer Organisation, keine ungeschützte Ausgabe auf der Seite, kein Formular ohne Signatur und keine offene Weiterleitung.

Gefunden hat sie vor allem Lesewege an der Rechteprüfung vorbei: Texte nicht veröffentlichter Veranstaltungen in Listen von WordPress (P-01, P-04, P-05). Dazu eine Lücke in der Regel „eine Veranstaltung mit Anmeldungen kommt nicht in den Papierkorb“ (P-02) und einen Fehler bei den Adressen nach Aus- und Einschalten des Plugins (P-03).

Alle vier mittleren und zehn der elf niedrigen Befunde sind im selben Pull Request behoben (Abschnitt 2.3). Ein niedriger Befund ist eine Frage an den Betreiber (P-14). Aus den Hinweisen bleiben Punkte für spätere Pakete (Abschnitt 2.5).

### 2.2 Wie geprüft wurde

Ein eigener Prüfer (KI-Assistent in frischer Sitzung) bekam eine Arbeitskopie mit dem Stand des Pakets vor den Korrekturen (32 Dateien gegenüber dem Stand von Paket 0.3-A) und den Auftrag, nur zu berichten, was er selbst gelesen oder ausgeführt hat. Die Ergebnisse der ersten Prüfung und die übrigen Berichte kannte er nicht.

Er hat den ganzen Unterschied gelesen und ausgeführt: die Unit-Tests (72 Tests, grün), Stilprüfung und statische Analyse (ohne Meldung), die ganze Integrationssuite auf MariaDB 10.11 zusammen mit einem eigenen Integrationstest (131 Tests, grün), seine Proben auf MariaDB 10.11 und MySQL 8.0 mit gleichem Ergebnis, Skripte gegen die Zeitrechnung in allen Zeitzonen, Proben mit WP-CLI in einem Wegwerf-WordPress (WordPress 7.2, PHP 8.3) und acht Gegenproben, bei denen er eine Regel aus dem Code nahm und nachsah, ob ein Test es merkt.

Der Assistent, der das Paket umgesetzt hat, hat jeden Befund danach am Code nachvollzogen, behoben oder begründet stehen gelassen und zu jeder Korrektur einen Test geschrieben.

Nicht geprüft hat der Prüfer: die Seite in einem Browser, die Hauptabfrage von WordPress über HTTP mit einem Theme (er hat die Abfrage als das Konto direkt ausgeführt), einen echt gleichzeitigen Lauf auf zwei Verbindungen und die Statusdokumente.

### 2.3 Befunde und Umgang

„Nachgestellt“ heißt: Der Prüfer hat Code ausgeführt und die Ausgabe zitiert.

| Kennung | Schwere | Was falsch war | Nachgestellt | Umgang |
|---|---|---|---|---|
| P-01 | mittel | Jedes Konto mit dem WordPress-Recht für Veranstaltungen las in Listen den vollen Text privater Veranstaltungen, auch der anderen Organisation. Die REST-Liste verriet über ihren Zähler, ob ein Wort in fremden Entwürfen steht. | ja | Behoben: Jede Abfrage von WordPress, die Veranstaltungen finden kann, zeigt eine nicht veröffentlichte Veranstaltung nur dem, der sie verwalten darf; der Zähler der REST-Liste zählt nur diese ([ADR 317](../specification/adr-317-veranstaltungen.md) Nummer 2). Offen bleiben die Zahlen über der Liste der Verwaltung (Abschnitt 2.5). |
| P-02 | mittel | Eine Veranstaltung mit Anmeldungen kam auf vier Wegen in den Papierkorb, weil nur „In den Papierkorb legen“ gesperrt war, nicht das Speichern mit dem Status „Papierkorb“. | ja | Behoben: Auch beim Speichern behält der Beitrag seinen Status und seine Adresse. |
| P-03 | mittel | Nach Ausschalten, Erneuern der Adressregeln und Einschalten führte keine Adresse einer Veranstaltung mehr ans Ziel. | ja, mit WP-CLI | Behoben: Ausschalten löscht den Vermerk und die gespeicherten Regeln, Einschalten erneuert sie, die Verwaltung repariert sie und versucht es nicht endlos. |
| P-04 | mittel | Wer als Autor eines Veranstaltungsbeitrags eingetragen war, las Entwurf und privaten Text ohne jedes Recht des Plugins, auch ein Redakteur nach „Inhalte zuordnen“. | ja | Behoben: Eine Frage zu einem Beitrag wird am Beitrag erkannt, nicht an den Namen der Rechte. Die Rechte-Matrix fragt jetzt in jedem Status und mit dem fragenden Konto als Autor. |
| P-05 | niedrig | Autoren und Redakteure sahen über den Dialog „Beiträge finden“ der Mediathek Titel aller Entwürfe und privaten Veranstaltungen und konnten deren Text durchsuchen. | ja | Behoben mit P-01: Die Bedingung gilt auch für Abfragen, die die Filter von WordPress abschalten. |
| P-06 | niedrig | Lief die vollständige Entfernung im selben Aufruf wie das Ausschalten, blieben Veranstaltungen mit Anmeldungen stehen, und die Entfernung meldete Erfolg. | ja | Behoben: Während der Entfernung treten die Regeln des Plugins zurück. |
| P-07 | niedrig | Verweigerte etwas anderes auf der Website das Löschen eines Beitrags, endete die Entfernung nie. | ja | Behoben: Jeder Beitrag wird genau einmal versucht. |
| P-08 | niedrig | Unverändert erneut gespeichert, verschob die Seite eine Zeit aus der zweiten doppelten Stunde um eine Stunde und meldete Erfolg. | ja | Behoben: Ein unverändertes Feld behält den Zeitpunkt, den die Seite gezeigt hat; diese Angabe wird wie jede Zeit geprüft. |
| P-09 | niedrig | Die doppelte Stunde wurde in über 40 Zeitzonen als die spätere gelesen, nicht als die frühere. | ja | Behoben: neu gerechnet, mit einem Test über alle Zeitzonen und fünf Jahre. |
| P-10 | niedrig | Der Anmeldezeitraum wurde nicht gegen die Zeitzone geprüft: Jeder Versatz und die übersprungene Stunde wurden angenommen. | ja | Behoben: dieselbe Prüfung wie bei Terminen. |
| P-11 | niedrig | Die Seite antwortete für eine vorhandene fremde Veranstaltung anders als für eine, die es nicht gibt; nur die Signatur des Formulars verdeckte das. | ja | Behoben: eine Antwort für jedes Konto ohne das Recht, bei jedem Schritt. Die Tests prüfen genau diese eine Antwort. |
| P-12 | niedrig | Nach dem Löschen einer Veranstaltung blieb die Zuständigkeit für sie aktiv und galt für einen neuen Beitrag mit derselben Nummer. Nach einem Wechsel des Beitragstyps blieben Einstellungen, Termine und Anmeldungen ohne Veranstaltung zurück. | ja | Behoben: Zuständigkeiten und Vertretungen für die Veranstaltung enden mit ihr; ein Beitrag mit Einstellungen bleibt eine Veranstaltung, und die Regeln richten sich nach den Einstellungen, nicht nach dem Typ. |
| P-13 | niedrig | Die Liste der Seite zeigte höchstens 100 Veranstaltungen ohne Blättern und sagte sonst fälschlich „Es gibt noch keine Veranstaltung“. Jede Rechtefrage kostet mehrere Datenbankabfragen ohne Zwischenspeicher. | ja | Liste behoben: genau die Veranstaltungen des Kontos, 50 je Seite, mit eigener Meldung. Die Kosten bleiben und sind in ADR 317 als Grenze genannt (Abschnitt 2.5). |
| P-14 | niedrig | Organisations- und Veranstaltungsleitung können kein Bild hochladen und die Mediathek nicht öffnen. | ja | Nicht geändert: Das Recht zum Hochladen öffnet die ganze Mediathek. Frage an den Betreiber in den [Entscheidungen](../ENTSCHEIDUNGEN.md), mit Empfehlung. Texte berichtigt. |
| P-15 | niedrig | Tests bewiesen weniger, als ihr Name sagte: Vier von acht Gegenproben blieben grün (Zeilensperren, Löschen trotz Anmeldung im Dienst, zwei Stellen ohne Wirkung); der Test der Entfernung hing an Resten eines anderen Tests. | ja | Behoben: Test mit zweiter Datenbankverbindung für die Sperren, der Dienst wird direkt gefragt, jeder Test beginnt ohne Veranstaltungen, die Entfernung bringt ihre eigenen Fälle mit. Eine der beiden Stellen ohne Wirkung ist entfernt, die andere als Absicherung geblieben. Gegenproben siehe 2.4. |
| P-16 | Hinweis | Elf Sätze in ADR 315, 316 und 317, im Änderungsprotokoll, in der Kurzanleitung und in den Entwicklerhinweisen sagten mehr als der Code. | wie bei den Befunden | Texte berichtigt; wo der Code geändert wurde, stimmt der Satz jetzt. |
| P-17 | Hinweis | 17 kleinere Beobachtungen. | zum Teil | Behoben: Frage mit dem Beitrag statt seiner Nummer; fremde Datenbanktransaktion beim Speichern; Veranstaltung im Papierkorb auf der Seite; Sekunden im Zeitfeld; Liste der Termine nach einem entfernten Termin; Meldung bleibt nicht in der Adresse; Kasten im Editor; Reste der Entfernung. Der Rest steht in 2.5. |

### 2.4 Prüfungen nach den Korrekturen

Auf dem Stand mit den Korrekturen liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request des Pakets.

Gegenproben: 19 Korrekturen wurden einzeln wieder aus dem Code genommen. Jedes Mal schlug mindestens ein Test fehl:

- die Bedingung für Listen, das Wiedereinschalten der Filter, die Bedingung für den vorigen und nächsten Beitrag, das Erkennen der Frage am Beitrag;
- der Status beim Speichern, die Adresse des Beitrags, der Beitragstyp, das Ende der Zuständigkeiten;
- der Vermerk beim Ausschalten, die Reparatur in der Verwaltung;
- der gezeigte Zeitpunkt beim erneuten Speichern, das Blättern der Liste;
- die Sperre der Veranstaltungszeile, die Sperre der Terminzeile, die Prüfung auf Anmeldungen im Dienst, die Prüfung des Anmeldezeitraums gegen die Zeitzone;
- das Zurücktreten während der Entfernung, das Löschen nie gespeicherter Beiträge, das Entfernen der gemerkten Bildschirmeinstellungen und der Adressregeln.

Die Rechte-Tabelle (`tests/Integration/permission-matrix.txt`) ist durch das Paket und durch die Korrekturen unverändert: Die Regeln sind dieselben, neu ist nur, auf wie vielen Wegen sie gelten.

**Nicht erneut unabhängig geprüft** sind die Korrekturen selbst, vor allem die Bedingung für Listen. Sie sind getestet; einen zweiten Blick eines unbeteiligten Prüfers bekommen sie mit der Zweitprüfung des nächsten Pakets, das auf ihnen aufbaut (0.3-C, die REST-Routen für Veranstaltungen).

### 2.5 Was für spätere Pakete bleibt

Gesammelt in [Issue 121](https://github.com/orgavela/Orgavela-Plugin/issues/121):

| Punkt | Woher | Gehört zu |
|---|---|---|
| Die Zahlen über der Liste der Verwaltung („Alle“, „Entwürfe“, „Privat“) zählen alle Veranstaltungen, auch die, die das Konto nicht sieht. | P-01 | 0.3-G (Menü), Frage in den Entscheidungen |
| Die Bedingung für Listen kostet für ein Konto mit dem WordPress-Recht einige Abfragen je Liste, jede Rechtefrage drei bis vier. Nichts wird zwischengespeichert. | P-13 | 0.9.0 (Last), früher, wenn eine Liste spürbar langsam wird |
| Bilder: Organisations- und Veranstaltungsleitung dürfen keine Dateien hochladen. | P-14 | Entscheidung des Betreibers, dann 0.3-G |
| „Entfernen“ eines Termins wirkt sofort, ohne Rückfrage. | P-17 | 0.3-G |
| Die Zeitzonenliste hat 419 Einträge ohne Gruppen und ohne Übersetzung. | P-17 | 0.8.0 (Bedienbarkeit) |
| Ein Jahr weit außerhalb der Grenzen (1800) meldet „Zeit gibt es nicht“ statt „außerhalb der Jahre 2000 bis 2199“. Abgelehnt wird es in beiden Fällen. | P-17 | 0.8.0 |
| Eine Veranstaltung, deren Zeitzone der Server nach einer Aktualisierung seiner Zeitzonendaten nicht mehr kennt, nimmt keine Termine mehr an und kann die Zone nicht wechseln, solange sie Termine hat. | P-17 | 0.9.0 (Betrieb) |
| Zeilen des Plugins ohne Beitrag, falls ein Beitrag an WordPress vorbei aus der Datenbank verschwindet: Es gibt keinen Abgleich beim Start. | P-12 | 0.7.0 (Aufbewahrung und Löschung) |
| Multisite: Wechselt Code mitten in einer Anfrage die Website, antwortet das Plugin mit den Tabellen der ersten. | P-17 | nicht in V1 |
| Ein Test im Browser fehlt. Die Liste älterer Zeitzonennamen im Unit-Test ist leer, wo der Server keine älteren Namen kennt. | P-15 | Testseite ab dem ersten Release von 0.3.0 |

### 2.6 Was das für die Stufe heißt

Paket 0.3-B hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald sein Pull Request gemergt ist: Die Zweitprüfung hat keinen hohen oder kritischen Befund hinterlassen. „Auf der Testseite bestätigt“ ist es nicht; das kommt mit dem ersten Release von 0.3.0 auf der Testseite.

## 3. Paket 0.3-C

### 3.1 Ergebnis

**Kein Befund der Schwere „kritisch“ oder „hoch“.** Zwei Befunde „mittel“, acht „niedrig“, sieben Hinweise.

Die Prüfung hat keinen Weg gefunden, auf dem ein Konto ohne das Recht über `/wp-json/uop/v1/` Einstellungen, Termine oder Formulare liest oder ändert, keinen Weg über die Grenze einer Organisation, keinen Unterschied zwischen „gibt es nicht“ und „für dieses Konto verborgen“, keinen Wert, der an der strengen Prüfung vorbeikommt, keinen Text aus dem Inneren des Plugins in einer Antwort und auf 849 verformte Anfragen keine Antwort 500 und keine Warnung von PHP.

Die beiden mittleren Befunde betreffen Zusagen, die das Paket machte und nicht hielt: Die häufigsten Fehler in einem Formularentwurf kamen als 422 ohne Grund an, obwohl der Vertrag für jede Ablehnung einen Grund zusagt (Q-01). Und der Test für „Prüfung an jeder Adresse“ bemerkte nicht, wenn die Prüfung an der Liste der Formulare fehlte, solange der Dienst dahinter richtig ablehnte (Q-02). Am Verhalten für berechtigte und unberechtigte Konten war in beiden Fällen nichts falsch.

Beide mittleren und sechs der acht niedrigen Befunde sind im selben Pull Request behoben. Zwei niedrige Befunde kann dieses Paket nicht beheben, weil das Schema dafür eine Spalte bräuchte oder der Dienst aus 0.3-B stammt; sie stehen jetzt als Grenze in ADR 318 und als offener Punkt in Abschnitt 3.5. Die Hinweise sind berichtigt oder dokumentiert (Abschnitt 3.3).

### 3.2 Wie geprüft wurde

Ein eigener Prüfer (KI-Assistent in frischer Sitzung) bekam eine Arbeitskopie mit dem Stand des Pakets vor den Korrekturen (19 Dateien, 2371 neue Zeilen gegenüber dem Stand von Paket 0.3-B) und den Auftrag, nur zu berichten, was er selbst gelesen oder ausgeführt hat. Die Ergebnisse der ersten Prüfung kannte er nicht.

Er hat den ganzen Unterschied gelesen, dazu die bedienten Dienste und die Stellen von WordPress 7.2, auf die sich das Paket verlässt. Ausgeführt hat er: die Unit-Tests (81 Tests, grün), Stilprüfung und statische Analyse (ohne Meldung), die ganze Integrationssuite auf MariaDB 10.11 (132 Tests, grün), eigene Proben auf MariaDB 10.11 und MySQL 8.0 mit gleichem Ergebnis, eine Runde von rund 80 Anfragen über echtes HTTP mit Anwendungspasswort und mit Cookie und Nonce, und 33 Gegenproben, bei denen er eine Regel aus dem Code nahm und nachsah, ob ein Test es merkt.

Aus den Proben, ohne Befund:

- **Verborgen gegen nicht vorhanden:** sechs Arten von Konto ohne das Recht, 15 Formen der Anfrage, jeweils gegen eine vorhandene, eine fehlende, eine Veranstaltung im Papierkorb und eine der anderen Organisation. 122 Vergleiche der ganzen Antwort mit Status, Kopfzeilen und Körper, kein Unterschied, Daten unverändert.
- **Zwischen Prüfung und Schritt:** Beitrag nach der Prüfung in den Papierkorb gelegt: 404, nichts gespeichert. Zuständigkeit nach der Prüfung entzogen: 403 vom Dienst, nichts geändert.
- **Verformte Körper:** 714 Formularentwürfe und 135 Einstellungen, dazu Zahlen in jeder Schreibweise, doppelte Schlüssel, Null-Bytes, kein UTF-8, falscher oder fehlender `Content-Type`: jeweils 400 oder 422 mit dem Code des Plugins.
- **Anmeldung über HTTP:** ohne Anmeldung 401, falsches Anwendungspasswort 401, Cookie ohne Nonce 401, falscher Nonce 403 mit dem Grund `nonce`, richtiger Nonce 200.

Von den 33 Gegenproben waren 28 rot. Zwei grüne sind die Befunde Q-02 und Q-07. Drei grüne betreffen doppelten oder gleichwertigen Code und sind kein Mangel (Abschnitt 3.4).

Der Assistent, der das Paket umgesetzt hat, hat jeden Befund danach am Code nachvollzogen, behoben oder begründet stehen gelassen und zu jeder Korrektur einen Test geschrieben.

Nicht geprüft hat der Prüfer: zwei Anfragen wirklich gleichzeitig auf zwei Verbindungen (die Sperren hat er gelesen), WordPress 6.9 (alle Läufe waren auf 7.2; die CI des Pull Requests läuft auf 6.9), das ruhende Plugin über eine echte ausstehende Migration (er hat es nachgestellt), Multisite, Apache und nginx (die HTTP-Runde lief auf dem eingebauten Server von PHP) und einen Browser.

### 3.3 Befunde und Umgang

„Nachgestellt“ heißt: Der Prüfer hat Code ausgeführt und die Ausgabe zitiert.

| Kennung | Schwere | Was falsch war | Nachgestellt | Umgang |
|---|---|---|---|---|
| Q-01 | mittel | Ablehnungen der Feld- und Bedingungsregeln hatten keinen Platz im Fehlervertrag: 15 von 18 üblichen Fehlern in einem Formularentwurf kamen als 422 ohne Grund an. Der Test, der das verhindern soll, las die beiden Dateien nicht. | ja | Behoben: 31 Ablehnungen haben einen Grund (etwa `field_identity`, `field_options`, `condition_too_complex`). Der Test liest die beiden Dateien und folgt jetzt den Verweisen der bedienten Dateien: Entscheidet eine mit Regeln einer Datei, die er nicht liest, schlägt er fehl. |
| Q-02 | mittel | Ohne Prüfung an der Adresse `/forms` blieben alle Tests grün, weil die Ablehnung des Dienstes dieselbe Antwort gibt (403). Für Sammlungen war „Prüfung an jeder Adresse“ nicht bewiesen. | ja, Gegenprobe | Behoben: Der Test hält für jede Anfrage fest, ob die Prüfung an der Adresse sie durchgelassen hat, und vergleicht das mit der Rechtematrix. Die Gegenprobe ist jetzt rot. |
| Q-03 | niedrig | Wird der letzte Termin einer Seite verschoben, bevor die nächste Seite geholt wird, fehlen Termine; wird er entfernt, ist die nächste Seite 422. | ja | Nicht geändert: Das liegt am Blättern des Dienstes aus 0.3-B. Als Grenze in ADR 318, offener Punkt (3.5). |
| Q-04 | niedrig | Termine tragen keine Version: Zwei Konten überschreiben einander ohne Meldung. Die Spezifikation nennt für Termine „command/version“. | ja | Nicht geändert: Das Schema hat keine Spalte dafür, und dieses Paket ändert das Schema nicht. Als Grenze in ADR 318, offener Punkt (3.5). |
| Q-05 | niedrig | Eine veraltete Version der Einstellungen wurde zuletzt geprüft. Wer veraltet war, bekam eine Ablehnung zu einem Stand, den er nicht kannte. | ja | Behoben im Dienst: Die Version wird gleich nach der Sperre und der Rechteprüfung verglichen. Gilt auch für die Seite „Anmeldung und Termine“. |
| Q-06 | niedrig | Ein `PATCH` der Einstellungen, das nichts ändert, erhöhte die Version und schrieb Protokoll und Ereignis; alle anderen Leser waren danach veraltet. | ja | Behoben im Dienst: Speichern ohne Änderung speichert nichts. Gilt auch für die Seite; ein Test aus 0.3-B, der nach erneutem Speichern die nächste Version erwartete, erwartet jetzt die unveränderte und prüft das ausdrücklich. |
| Q-07 | niedrig | Der Satz „alles andere in der Abfrage wird übergangen“ stimmte nicht: WordPress prüft jede Angabe, die wie ein beschriebenes Attribut heißt, an jedem Ort. Dass `after` nur aus der Abfrage gelesen wird, prüfte kein Test. | ja, Gegenprobe | Text in ADR 318 und im Code berichtigt. Neuer Test: Eine Liste mit `after` im Körper beginnt von vorn. Die Gegenprobe ist jetzt rot. |
| Q-08 | niedrig | „Jeder Fehler unter `/uop/v1` hat dieselbe Form“ hatte drei Ausnahmen: ein ungültiger JSONP-Rückruf, das ruhende Plugin (404 von WordPress, wo die Spezifikation 503 vorsieht) und die Sammelanfrage ohne Grund. | ja | Das ruhende Plugin antwortet jetzt an jeder seiner Adressen 503 `uop_unavailable`, mit Test über eine ausstehende Migration. Die Sammelanfrage bekommt den Grund `batch`. Der JSONP-Rückruf bleibt bei WordPress und steht als Ausnahme in ADR 318. |
| Q-09 | niedrig | Fehler anderer Plugins an einer Adresse des Plugins bekamen einen anderen Status: 405 und 413 wurden 400, 502 wurde 500. | ja | Behoben: Ein Fehler mit einem Status, den der Vertrag nicht kennt, bleibt, wie er kam. |
| Q-10 | niedrig | Die Prüfung einer Adresse wird nicht zweimal je Anfrage gefragt, sondern einmal vor dem Schritt und einmal je Methode der Adresse. | ja | Texte berichtigt. Die Antwort wird bewusst nicht gemerkt: Eine gemerkte Antwort auf die Frage nach einem Recht kann veraltet sein. Die Kosten stehen in ADR 318. |
| Q-11 | Hinweis | „Genau eine Schreibweise“ gilt nur für Groß- und Kleinschreibung; WordPress entschlüsselt den Pfad und entfernt Schrägstriche am Ende. | ja | Text berichtigt. |
| Q-12 | Hinweis | Eine Kennung mit Zeilenumbruch am Ende bestand die Musterprüfung von WordPress und wurde erst im Dienst abgelehnt (422 statt 400); `form` hatte kein Muster. | ja | Behoben: Das Plugin prüft ein Muster selbst über den ganzen Text, und `form` hat das Muster einer öffentlichen Kennung. |
| Q-13 | Hinweis | Die Grenzen 1 MiB und 64 Ebenen greifen erst, nachdem WordPress den Körper gelesen hat. | ja | Text berichtigt: Regel des Vertrags, kein Schutz. |
| Q-14 | Hinweis | WordPress lässt eine Anfrage mit `_method` eine andere Methode nennen; das stand nirgends. | ja | In ADR 318 beschrieben. Anmeldung, Recht und Form werden für die bediente Methode geprüft. |
| Q-15 | Hinweis | 201 ohne `Location`; ein einzelner Termin lässt sich nicht lesen. | ja | Als Grenze in ADR 318, offener Punkt (3.5). |
| Q-16 | Hinweis | Titel und Beschriftungen nehmen Null-Bytes und Markup an; die Schnittstelle ist der erste Eingang von außen dafür. | ja | Nicht geändert: Die Regeln stammen aus 0.3-A. Als Grenze in ADR 318, offener Punkt für das Paket, das Formulare anzeigt (3.5). |
| Q-17 | Hinweis | Die Liste verbotener Attributnamen ist eine feste Aufzählung; `error_log()` im ausgelieferten Code; die Adresse über die Nummer des Beitrags war nicht als Abweichung von der Spezifikation benannt. | gelesen | ADR 318 nennt die Abweichung und die Grenze der Namensliste. `error_log()` bleibt, mit Begründung im Code; für die Einreichung im Plugin-Verzeichnis gehört es in die Liste der bewussten Abweichungen (3.5). |

### 3.4 Prüfungen nach den Korrekturen

Auf dem Stand mit den Korrekturen liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request des Pakets.

Gegenproben: Die 33 Gegenproben des Prüfers und elf weitere zu den Korrekturen liefen auf dem Stand mit den Korrekturen noch einmal. Jede nimmt eine Regel aus dem Code oder verfälscht sie. 41 von 44 ließen mindestens einen Test fehlschlagen, darunter jetzt die beiden, die beim Prüfer grün geblieben waren:

- die Prüfung an der Adresse für die Liste der Formulare, ein Formular, eine Veranstaltung, die Adresse über den Beitrag und das Entfernen eines Termins; 401 ohne Anmeldung; verborgen statt verboten; nur ein klares Ja der Prüfung lässt ein;
- Teile des Pfads und Angaben der Abfrage nur von ihrem Ort; unbekannte Attribute; strenge Typen; Größe und Tiefe des Körpers; `Content-Type`; Schreibung der Adresse; das frühe Ablehnen eines Körpers ohne Objekt; die Beschreibung für `OPTIONS`;
- der Fehlervertrag: ein verweigertes Recht ist kein Konflikt; die Fehler von WordPress bekommen den Code des Plugins, aber nur unter `/uop/v1`; kein Text einer Ausnahme in der Antwort oder im Protokoll; die besondere Bedeutung von „Formular nicht verfügbar“ beim Speichern der Einstellungen;
- das Verhalten der Adressen: nur das Genannte ändern, derselbe Zeitpunkt nach einem Wechsel der Zeitzone, die Zeit von der Uhr, die nächste Seite der Termine, 201 beim Anlegen, eine Veranstaltung im Papierkorb;
- die Korrekturen: die eigene Musterprüfung (zwei Proben), das Muster für `form`, die Antwort des ruhenden Plugins (zwei Proben), die veraltete Version zuerst, Speichern ohne Änderung (zwei Proben), der unveränderte fremde Fehler, der Grund `batch`.

Drei blieben grün, wie schon beim Prüfer, und sind kein Mangel: eine zweite Prüfung des Körpers gegen das Schema von WordPress, die WordPress selbst schon gemacht hat; eine zweite Prüfung der Anmeldung im Schritt, die nach der Prüfung an der Adresse nicht mehr erreichbar ist; und die Prüfung für ein einzelnes Formular, die zum selben Ergebnis kommt wie die für die Organisation, weil die Rechtematrix kein Recht für ein einzelnes Formular kennt. Alle drei bleiben als Absicherung im Code.

Zwei Tests sind aus den Proben des Prüfers dauerhaft geworden: Ein Recht, das auf einer zweiten Datenbankverbindung zwischen der Prüfung an der Adresse und dem Schritt entzogen wird, gilt für den Schritt nicht mehr (403, nichts geändert, danach 404). Und 18 abgelehnte Formularentwürfe nennen jeweils ihren Grund.

Die Rechte-Tabelle (`tests/Integration/permission-matrix.txt`) ist durch das Paket und durch die Korrekturen unverändert.

**Nicht erneut unabhängig geprüft** sind die Korrekturen selbst: die Antwort des ruhenden Plugins, die eigene Musterprüfung und die beiden Änderungen am Dienst für die Einstellungen. Sie sind getestet; einen zweiten Blick eines unbeteiligten Prüfers bekommen sie mit der Zweitprüfung des nächsten Pakets, das die Schnittstelle benutzt oder erweitert (nach heutigem Plan 0.3-F).

Zu Abschnitt 2.4: Der Prüfer von 0.3-C hat die Dienste aus 0.3-B gelesen, soweit die Schnittstelle sie bedient, und zwei Befunde dazu gemeldet (Q-05, Q-06). Die Bedingung für Listen von WordPress aus 0.3-B war nicht Teil seines Auftrags; sie hat weiterhin nur die Tests aus 0.3-B.

### 3.5 Was für spätere Pakete bleibt

Gesammelt in [Issue 123](https://github.com/orgavela/Orgavela-Plugin/issues/123):

| Punkt | Woher | Gehört zu |
|---|---|---|
| Termine ohne Version: gleichzeitiges Verschieben überschreibt ohne Meldung. Braucht eine Spalte im Schema. | Q-04 | 0.4.0 (Anmelden), mit der ersten Migration dieser Version |
| Blättern durch Termine verliert oder verdoppelt Einträge, wenn sich der letzte Termin einer Seite bewegt. | Q-03 | 0.4.0, wenn Listen von Terminen für Besucher entstehen |
| Keine Wiederholungssicherheit über `command_id`; ein doppelt gesendetes `POST` legt zwei Termine an. | ADR 318, Grenzen | 0.4.0, mit der Tabelle dafür |
| 201 ohne `Location`, kein Lesen eines einzelnen Termins. | Q-15 | 0.3-G oder mit der ersten Oberfläche, die es braucht |
| Steuerzeichen in Titeln und Beschriftungen ablehnen; jede Ausgabe dieser Texte schützen. | Q-16 | 0.3-F (Formular-Editor) |
| `error_log()` in die Liste der bewussten Abweichungen für das Plugin-Verzeichnis. | Q-17 | 0.9-E (Paket, vorgezogene Prüfung mit „Plugin Check“) |
| Die Schnittstelle über Apache oder nginx, mit Browser und auf der Testseite. | 3.2 | Abnahme von 0.3.0 auf der Testseite |
| Ein Recht, das entzogen wird, während die Transaktion eines Dienstes läuft, und zwei Änderungen derselben Einstellungen wirklich gleichzeitig sind über die Schnittstelle nicht mit zwei Verbindungen getestet. Für die Dienste gibt es den Test der Zeilensperren aus 0.3-B. | 3.2 | 0.5-C (Schutz bei gleichzeitigen Anfragen) |

### 3.6 Was das für die Stufe heißt

Paket 0.3-C hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald sein Pull Request gemergt ist: Die Zweitprüfung hat keinen hohen oder kritischen Befund hinterlassen. „Auf der Testseite bestätigt“ ist es nicht; das kommt mit dem ersten Release von 0.3.0 auf der Testseite.

## Grenzen

Dieser Bericht fasst zusammen. Die Prüfer haben ausführlich berichtet (zu 0.3-A auf Englisch, zu 0.3-B und 0.3-C auf Deutsch) und ihre Proben als Skripte hinterlassen; beides liegt nicht im Repository, weil es Pfade und Ausgaben der Arbeitsumgebung enthält. Was aus den Proben dauerhaft gebraucht wird, steht als Test in `tests/Unit/M3DomainTest.php`, `tests/Unit/EventDomainTest.php`, `tests/Integration/M3ProfileFormTest.php`, `tests/Integration/M3EventTest.php`, `tests/Integration/RemovalTest.php`, `tests/Integration/PermissionMatrixTest.php`, `tests/Unit/RestContractTest.php` und `tests/Integration/RestTest.php`.
