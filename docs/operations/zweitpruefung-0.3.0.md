# Zweitprüfung von 0.3.0

**Stand:** 16.12.2026. Dieser Bericht wächst mit jedem Paket der Version 0.3.0 „Einrichten“. Bisher geprüft: Paket 0.3-A (Profilfelder, Profilwerte, Bedingungen, Formulare, ADR 311 und 312), Paket 0.3-B (Veranstaltungen, ADR 317), Paket 0.3-C (REST-Schnittstelle, ADR 318), Paket 0.3-D (Seite „Personen“, ADR 319, mit dem Nachtrag zu ADR 315), Paket 0.3-E (Seiten „Profilfelder“ und „Einwilligungstexte“, ADR 320), Paket 0.3-F (Seite „Formulare“, ADR 321) und Paket 0.3-G (Menü „OrgaVela“, Rollen in WordPress, Rückfragen, ADR 322). Damit sind alle sieben Pakete der Version geprüft.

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

## 4. Paket 0.3-D

### 4.1 Ergebnis

**Ein Befund der Schwere „hoch“, behoben und nachgeprüft.** Dazu drei Befunde „mittel“, sieben „niedrig“ und fünf Hinweise. Kein Befund „kritisch“. Die Nachprüfung der Korrekturen fand keinen Befund „hoch“ oder „kritisch“, aber zwei weitere „mittel“, drei „niedrig“ und vier Hinweise (Abschnitt 4.5).

Die Prüfung hat keinen Weg gefunden, auf dem ein Konto ohne Recht über die Seite „Personen“ oder die neuen Dienste eine Person einer anderen Organisation, eine verborgene oder eine archivierte Person liest oder ändert, keinen Unterschied zwischen „gibt es nicht“ und „für dieses Konto verborgen“, keine roh ausgegebene Stelle, kein Formular, das ohne gültige Signatur wirkt, keine Meldung von PHP bei verformter Eingabe und keinen halb ausgeführten Schritt.

Gefunden hat sie, dass drei Regeln aus ADR 315 nur für das eigene Konto hielten und sich mit einem zweiten Konto umgehen ließen:

- **R-01 (hoch):** Eine Organisationsleitung, deren Schutzstufe nicht einmal Namen zeigt, legte eine Person an, verknüpfte ein zweites Konto und richtete es als Vertretung ein. Dieses Konto las Namen und Adresse und, über die Dienste, ein medizinisches Feld, und änderte es.
- **R-02 (mittel):** Regel 15 erkannte eine Vertretung nur an der Befugnis „Profil ändern“. Ein Mitarbeiter, der sein Kind nur anmelden durfte (so empfahl es die Kurzanleitung), änderte dessen Namen, Adresse und Geburtsdatum.
- **R-05 (niedrig):** Eine befristete Organisationsleitung hob ihre Befristung über ein zweites Leitungskonto auf.

Alle drei sind im selben Pull Request geschlossen, als neue Regeln 17 bis 19 in [ADR 315](../specification/adr-315-rechte-und-zugangswege.md) (Nachtrag zu 0.3-D). Jede ist eine Verschärfung; ob sie für kleine Vereine passt, steht als Frage an den Betreiber in den [Entscheidungen](../ENTSCHEIDUNGEN.md). Auch die übrigen Befunde sind behoben oder als Grenze beschrieben (Abschnitt 4.3).

Weil ein Befund „hoch“ dabei war, hat ein zweiter, unbeteiligter Prüfer die Korrekturen noch einmal geprüft (Abschnitt 4.5). Er hat bestätigt, dass R-01 geschlossen ist. Was er zusätzlich gefunden hat, ist eingearbeitet oder als Grenze beschrieben; diese letzten Änderungen hat kein Unbeteiligter mehr gesehen (Abschnitt 4.5, letzter Absatz).

### 4.2 Wie geprüft wurde

Ein eigener Prüfer (KI-Assistent in frischer Sitzung) bekam eine Arbeitskopie mit dem Stand des Pakets vor den Korrekturen (25 Dateien, 3199 neue Zeilen gegenüber dem Stand von Paket 0.3-C) und den Auftrag, nur zu berichten, was er selbst gelesen oder ausgeführt hat. Die Ergebnisse der ersten Prüfung kannte er nicht.

Er hat den ganzen Unterschied gelesen, dazu die Berechtigungsprüfung und die Dienste, auf die sich das Paket stützt. Ausgeführt hat er: die Unit-Tests, Stilprüfung und statische Analyse (ohne Meldung), die ganze Integrationssuite auf MariaDB 10.11 (144 Tests, grün), die Tests des Pakets auf MySQL 8.0 und in umgekehrter und zufälliger Reihenfolge, 17 eigene Proben auf MariaDB 10.11 und MySQL 8.0 mit gleichem Ergebnis und 64 Gegenproben, bei denen er jeweils eine Regel aus dem Code nahm.

Aus den Proben, ohne Befund:

- **Verborgen gegen nicht vorhanden:** fünf Arten von Konto ohne Zugang, sechs Arten von Ziel, neun Schritte: eine einzige Seite und eine einzige Antwort.
- **Ausgabe:** feindliche Texte direkt in die Tabellen geschrieben; keine Stelle gibt sie roh aus, keine bricht aus einem Attribut aus.
- **Verformte Eingaben:** 30 verformte Formulare und acht verformte Adressen; keine Meldung von PHP, keine Ausnahme.
- **Fehler mitten im Schritt:** nichts bleibt halb gespeichert.

Von den 64 Gegenproben waren 53 rot. Fünf der elf grünen fängt die Stilprüfung oder die statische Analyse. Sechs fing nichts; sie sind der Befund R-04.

Nicht geprüft hat der Prüfer: die Testseite, einen Browser und ein Vorlesegerät, Formulare über echtes HTTP (`admin-post.php`), zwei Anfragen gleichzeitig auf zwei Datenbankverbindungen, PHP 8.4 und 8.5 (das macht die CI) und die Rechtematrix auf MySQL 8.0 (ebenfalls die CI).

### 4.3 Befunde und Umgang

„Nachgestellt“ heißt: Der Prüfer hat Code ausgeführt und die Ausgabe zitiert.

| Kennung | Schwere | Was falsch war | Nachgestellt | Umgang |
|---|---|---|---|---|
| R-01 | hoch | Schutzstufe und Regel 9 ließen sich mit einem zweiten Konto umgehen: Eine Organisationsleitung mit der Stufe „intern“ oder „persönlich“ richtete ein zweites Konto als Vertretung ein; es las und änderte, was der Leitung selbst verwehrt war, bis zu einem medizinischen Feld. | ja | Behoben: Ein Konto verknüpft und eine Vertretung richtet nur ein, wer selbst bis zur höchsten Schutzstufe reicht (ADR 315 Nummer 17). Die Prüfung steht im Dienst für die Verknüpfung, in beiden Diensten, die eine Befugnis erteilen, und im Lesedienst; die Seite zeigt einen Hinweis statt des Formulars. Entziehen und Beenden bleiben möglich. Test: Leitung mit „intern“, „persönlich“ und „sensibel“ gegen Seite und Dienste, das zweite Konto erfährt nichts. Neues Konto `mgP` in der Rechtematrix. |
| R-02 | mittel | Regel 15 galt für eine Vertretung nur mit der Befugnis „Profil ändern“. Eine Leitung konnte sich die Befugnis selbst entziehen oder die eigene Verknüpfung lösen und danach ändern. | ja | Behoben: Vertretung ist, wer irgendeine nicht entzogene Befugnis für die Person hat. Niemand löst die eigene Verknüpfung, entzieht sich selbst eine Befugnis oder beendet die Beziehung, an der eine hängt (ADR 315 Nummer 18). Test mit fünf Kombinationen von Befugnissen und einer Leitung, die Elternteil ist. Neues Konto `stR` in der Rechtematrix. Die Kurzanleitung nennt die Regel. |
| R-03 | mittel | Nach „Verknüpfung lösen“ wirkten die Zuständigkeiten des Kontos weiter, waren aber auf keiner Seite mehr zu sehen und nicht zu entziehen. | ja | Behoben: Solange das Konto eine Zuständigkeit in der Organisation hat, wird nicht gelöst; die Seite sagt, was zuerst zu tun ist. Die Kurzanleitung hat einen Abschnitt „Jemanden aus der Verwaltung herausnehmen“. |
| R-04 | mittel | Sechs Gegenproben blieben in allen Prüfungen grün: die Organisation in zwei neuen Abfragen, der Rang beim Blättern über gleiche Namen, das Konto im Protokoll einer Vertretung, archivierte Personen in der Auswahl, eine Ausgabe hinter einer Ausnahme der Stilprüfung. | ja, Gegenproben | Der Code war richtig, die Tests fehlten. Ein neuer Test deckt alle sechs ab (ein Konto in zwei Organisationen, 60 Personen gleichen Namens, Protokoll, Auswahl, feindliche Namen auf drei Seiten). Alle sechs Gegenproben sind jetzt rot. |
| R-05 | niedrig | Eine befristete Organisationsleitung hob ihre Befristung über ein zweites Leitungskonto auf. | ja | Behoben: Wer befristet verwaltet, vergibt nichts, das länger gilt (ADR 315 Nummer 19). |
| R-06 | niedrig | Wird die letzte gezeigte Person umbenannt, bevor weitergeblättert wird, endet die Liste ohne Meldung. | ja | Nicht geändert: Der Name im Verweis auf die nächste Seite würde Namen in Adressen und Protokolle bringen. Als Grenze in ADR 319 und in der Kurzanleitung; offener Punkt (4.6). |
| R-07 | niedrig | In Zeitzonen, die um Mitternacht auf Sommerzeit stellen, endete der letzte Tag am Tag der Umstellung 60 Minuten zu spät. | ja | Behoben: Der Tag endet, wo der nächste Kalendertag beginnt. Test für Kairo und Havanna. |
| R-08 | niedrig | Verformte Eingaben fielen auf den weitesten Wert: `scope=abc` vergab für die ganze Organisation, ein letzter Tag als Feldgruppe vergab unbefristet, `version=1abc` galt als Fassung 1. | ja | Behoben: Zahlen sind Ziffern und sonst nichts; ein Feld als Gruppe wird abgelehnt. Test mit zehn Schreibweisen für den Bereich, sieben für die Fassung und fünf Feldern als Gruppe. |
| R-09 | niedrig | Die Kurzanleitung nannte die Rollen in WordPress englisch; eine deutsche Website zeigt deutsche Namen. | ja | Berichtigt: beide Schreibweisen. |
| R-10 | niedrig | Schaltflächen und Auswahlen waren nicht eindeutig benannt (viermal derselbe Name für „Beenden“, zwei gleichnamige Personen oder Veranstaltungen in einer Auswahl). | ja | Behoben: „Beenden“ nennt die Art der Beziehung; gleiche Titel bekommen die Nummer der Veranstaltung. In der Auswahl der Vertretung steht seit der Nachprüfung bei jeder Person der Benutzername ihres Kontos (N-03), das unterscheidet auch gleiche Namen. Test. |
| R-11 | niedrig | Vier Sätze der Dokumentation stimmten nicht mit dem Code. | gelesen | Berichtigt in `docs/development.md` und ADR 319; diesen Abschnitt gibt es jetzt. |
| R-12 | Hinweis | Das Protokoll nennt bei Beginn und Ende einer Beziehung die andere Person nicht; beim Entzug wegen einer beendeten Beziehung fehlte das Konto. | ja | Das Konto steht jetzt im Protokoll (mit Test). Die andere Person einer Beziehung bleibt offen (4.6). |
| R-13 | Hinweis | Eine Zuständigkeit mit späterem Beginn zeigt die Seite wie eine geltende; der 31.12.9999 wird als „Tag gibt es nicht“ abgelehnt; eine archivierte Vertretung wird mit der allgemeinen Meldung abgelehnt. | ja | Als Grenze in ADR 319. Eine Zuständigkeit mit späterem Beginn kann die Seite nicht anlegen. |
| R-14 | Hinweis | Eine Leitung mit der Stufe „intern“ sieht keinen Namen, aber den Benutzernamen des Kontos; „verknüpfen“ sagt, ob es ein Konto gibt. | ja | Gewollt (ADR 319 Nummer 3 und 4); der Preis steht jetzt bei den Grenzen. |
| R-15 | Hinweis | Die Dienste nahmen Namen mit Zeilenumbruch, Null-Byte, ungültigem UTF-8 und Leerraum am Rand an; nur die Seite filterte. | ja | Behoben im Dienst, für jeden Zugang. Test mit elf Formen. |
| R-16 | Hinweis | Kein Index für die Sortierung nach Namen; gegenseitige Beziehungen sind möglich; der Schritt „verknüpfen“ sucht das Konto vor der Prüfung des Dienstes (gleiche Antwort). | gelesen | Als Grenze in ADR 319; offener Punkt (4.6). |

Über die Befunde hinaus geändert: Wer eine Person nicht ändern darf, bekommt für jede Form des Formulars „Keine Berechtigung“, auch für ein verformtes.

### 4.4 Prüfungen nach den Korrekturen

Auf dem Stand, der gemergt wird, liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request des Pakets.

Gegenproben: Jede nimmt eine Regel aus dem Code oder verfälscht sie und sieht nach, ob ein Test es merkt. Es gibt 110: 62 zu den Regeln des Pakets (nach den Gegenproben des ersten Prüfers neu geschrieben, weil sich der Code mit den Korrekturen geändert hat), 29 zu den Korrekturen nach der ersten Prüfung und 19 zu den Änderungen nach der Nachprüfung. **104 von 110 ließen mindestens einen Test fehlschlagen.**

- Die ersten 91 liefen auf dem Stand mit den Korrekturen nach der ersten Prüfung: 85 rot, darunter alle sechs aus Befund R-04. Nach den Änderungen aus der Nachprüfung liefen sie nicht noch einmal. Eine weitere, zur Unterscheidung gleicher Namen in der Auswahl der Vertretung, gibt es seit der Nachprüfung nicht mehr; an ihre Stelle trat eine der 19 neuen, und sie ist hier nicht mitgezählt.
- Die 19 neuen liefen auf dem endgültigen Stand: alle rot. Sie decken die Regel „wer die Person ist oder sie vertritt“ in den drei Diensten (einzeln für die eigene und die vertretene Person und für die Ausnahme des Site Admin), den Benutzernamen in Auswahl, Tabelle und Lesedienst und die fünf Regelteile, die bei der Nachprüfung ohne Test waren (N-05).

Sechs blieben grün und sind kein Mangel der Tests:

- Drei fängt nicht ein Test, sondern die statische Analyse oder die Stilprüfung, die bei jedem Pull Request laufen: Adressen in der Liste ohne Rücksicht auf die Schutzstufe (statische Analyse) und zwei Ausgaben ohne Schutz (Stilprüfung).
- Eine nimmt eine von zwei gleichen Prüfungen heraus, die innerhalb der Transaktion; die andere, davor, lehnt weiter ab. Beide bleiben im Code.
- Zwei ändern den Code in eine gleichwertige Form: Das Verhalten ist für jede Eingabe dasselbe.

Die Rechte-Tabelle (`tests/Integration/permission-matrix.txt`) ist mit dem Paket gewachsen: zwei neue Arten von Konto (`mgP`, `stR`), die neuen Schritte der Seite und das Feld aus ADR 315 Nummer 17. Die Änderungen nach der Nachprüfung haben sie nicht verändert; was daraus folgt, steht in Abschnitt 4.6 (letzter Punkt zu N-02).

Aus den Proben beider Prüfer dauerhaft geworden sind sieben Tests in `tests/Integration/PeopleTest.php`, darunter je einer für R-01, R-02, R-04 und für das, was die Nachprüfung fand (`test_what_the_recheck_found`).

### 4.5 Nachprüfung der Korrekturen

Ein zweiter Prüfer (KI-Assistent in frischer Sitzung, ohne Kenntnis der Berichte davor außer der Liste der behaupteten Korrekturen) hat den Stand mit den Korrekturen geprüft. Er hat die fünf Korrekturen am Code gelesen, zehn eigene Proben ausgeführt und 34 Gegenproben laufen lassen.

**Ergebnis: kein Befund „kritisch“ oder „hoch“.** Zwei Befunde „mittel“, drei „niedrig“, vier Hinweise. R-01 ist geschlossen; die Korrekturen zu R-03, R-07, R-08, R-10 und R-15 halten; die zu R-02 und R-05 halten mit den Einschränkungen N-01 und N-04. Regel 13 (verborgen gleich nicht vorhanden) hält auch für die neuen Ablehnungen. Von seinen 34 Gegenproben waren 26 rot, eine war nur wegen ihrer Form rot, sieben grün: fünf mit sichtbarer Wirkung (Befund N-05), zwei gleichwertig.

| Kennung | Schwere | Was der Prüfer fand | Nachgestellt | Umgang |
|---|---|---|---|---|
| N-03 | mittel | Wer als Vertretung eingerichtet wird, entschied allein ein Name in einer Auswahl, und Namen ändert schon ein Mitarbeiter. Wer der Person eines eigenen zweiten Kontos den Namen eines Elternteils gab, konnte eine Leitung dazu bringen, das falsche Konto als Vertretung einzurichten. | ja | Behoben: Die Auswahl und die Tabelle „Wer für diese Person handeln darf“ nennen zu jedem Namen den Benutzernamen des Kontos, das den Zugang bekommt; der Hilfetext sagt, dass er zu prüfen ist. Den Benutzernamen liest nur, wer Zuständigkeiten vergeben darf, und nur in dieser Auswahl. Test mit dem Angriff des Prüfers. Rest: 4.6. |
| N-05 | mittel | Fünf Regelteile hatten keinen Test: Regel 18 für eine Befugnis nur für eine Veranstaltung und für eine abgelaufene; die Ausnahme des Site Admin beim Entziehen und beim Beenden; dass nur eine Zuständigkeit für die ganze Organisation die eigene Frist bestimmt. | ja, Gegenproben | Der Code war richtig. Fünf Tests ergänzt; alle fünf Gegenproben sind jetzt rot. |
| N-01 | niedrig | Wer eine Veranstaltung endgültig löscht, für die eine eigene Befugnis gilt, verliert damit die Befugnis und die Bindung aus Regel 18. Der Entzug beim Löschen steht nicht im Protokoll. | ja | Nicht geändert: Die Seite richtet Befugnisse nur für die ganze Organisation ein; der Weg ist erst mit einem Eingang für Befugnisse je Veranstaltung erreichbar. Als Grenze in ADR 315 Nummer 18, offener Punkt (4.6). |
| N-02 | niedrig | ADR 315 Nummer 17 sagte: Wer die Person ist oder sie schon vertritt, richtet für sie keine weitere Vertretung ein. Der Code tat das nicht. | ja | Behoben, als Regel im Code: In den drei Diensten (Befugnis erteilen, Vertretung einrichten, Konto verknüpfen) wird abgelehnt, wer die Person ist oder sie vertritt; eine zweite Leitung oder der Administrator der Website tut es. Das ist eine Verschärfung und steht als Frage an den Betreiber in den Entscheidungen. Test. |
| N-04 | niedrig | Regel 19 begrenzt nur Zuständigkeiten. Eine Verknüpfung oder Vertretung, die eine befristete Leitung einrichtet, gilt über ihre Frist hinaus. | ja | Nicht geändert: Eine Vertretung für ein Kind soll nicht enden, weil die Leitung wechselt, die sie eingetragen hat. Überschrift und Text von Nummer 19 und die Kurzanleitung sagen jetzt genau, was begrenzt ist. Frage an den Betreiber in den Entscheidungen; offener Punkt (4.6). |
| N-06 | Hinweis | Eine neue Vergabe derselben Rolle überschreibt die Zuständigkeit einer anderen Leitung und steht im Protokoll als Vergabe. | ja | Offener Punkt (4.6). Es geht nicht über das hinaus, was Entziehen erlaubt. |
| N-07 | Hinweis | Der Dienst vergibt eine Zuständigkeit an ein Konto ohne Person; die Seite zeigt sie nirgends. Die Seite selbst lässt das nicht zu. | ja | Offener Punkt (4.6). |
| N-08 | Hinweis | Drei Stellen der Dokumentation stimmten nicht, darunter: Eine Leitung mit der Stufe „intern“ kann auf der Seite weder entziehen noch beenden. | teils | Texte berichtigt; dass die Seite es dieser Leitung nicht anbietet, ist offener Punkt (4.6). |
| N-09 | Hinweis | Die Verknüpfung einer archivierten Person löst niemand; ihr Konto vertritt weiter, bis jemand die Befugnisse entzieht. | ja | Offener Punkt (4.6). War vor dem Paket schon so. |

Nicht geprüft hat der zweite Prüfer: einen Browser und echtes HTTP, gleichzeitige Zugriffe, die Rechte-Tabelle Zeile für Zeile, die Integrationssuite und die Gegenproben auf MySQL 8.0 (nur seine Proben liefen dort) und die Befunde R-06, R-09, R-11 bis R-14 und R-16 der ersten Prüfung.

**Nicht erneut unabhängig geprüft** sind die Änderungen nach der Nachprüfung: die Regel aus N-02 in den drei Diensten, der Benutzername in Auswahl und Tabelle und die fünf neuen Tests. Sie sind getestet und mit 19 Gegenproben belegt. Ein Befund „hoch“ oder „kritisch“ war zu diesem Zeitpunkt nicht offen. Einen zweiten Blick bekommen sie mit der Zweitprüfung des nächsten Pakets, das die Seite „Personen“ oder ihre Dienste erweitert (nach heutigem Plan 0.3-G).

### 4.6 Was für spätere Pakete bleibt

Gesammelt in [Issue 126](https://github.com/orgavela/Orgavela-Plugin/issues/126):

| Punkt | Woher | Gehört zu |
|---|---|---|
| Blättern durch die Liste der Personen verliert Einträge, wenn die letzte gezeigte Person zwischen zwei Seiten umbenannt wird. | R-06 | 0.6-A (Listen), zusammen mit dem Blättern durch Termine aus 0.3-C |
| Das Protokoll nennt bei Beginn und Ende einer Beziehung die andere Person nicht. | R-12 | 0.7.0 (Auskunft und Protokoll) |
| Eine Zuständigkeit mit späterem Beginn anzeigen; eigene Meldung für eine archivierte Vertretung. | R-13 | 0.3-G |
| Index für die Sortierung nach Namen; Kosten der Liste ab einigen tausend Personen. | R-16 | 0.9.0 (Last) |
| Gegenseitige Beziehungen verhindern oder ausdrücklich erlauben. | R-16 | 0.4.0, wenn Eltern Kinder anmelden |
| Rückfrage vor „Beenden“, „Entziehen“ und „Verknüpfung lösen“. | ADR 319, Grenzen | 0.3-G |
| Wer eine Veranstaltung endgültig löscht, für die eine eigene Befugnis gilt, streift Regel 18 ab; der Entzug von Befugnissen und Zuständigkeiten beim Löschen einer Veranstaltung steht weder im Protokoll noch in den Ereignissen. Die Seite richtet Befugnisse nur für die ganze Organisation ein. | N-01 | 0.4.0, sobald Befugnisse für eine Veranstaltung über eine Oberfläche entstehen; das Protokoll mit 0.6-D |
| Verknüpfungen und Vertretungen, die eine befristete Leitung einrichtet, gelten über ihre Frist hinaus. | N-04 | Am 15.12.2026 vom Betreiber entschieden: bleibt so ([Entscheidungen](../ENTSCHEIDUNGEN.md)). |
| Eine neue Vergabe derselben Rolle überschreibt die Zuständigkeit einer anderen Leitung (Stufe, letzter Tag) und steht im Protokoll als Vergabe, nicht als Herabsetzung. | N-06 | 0.6-D (Protokoll einsehen) |
| Der Dienst vergibt eine Zuständigkeit an ein Konto ohne Person; die Seite zeigt sie nirgends. Die Seite selbst lässt das nicht zu. | N-07 | 0.3-G oder mit dem nächsten Eingang, der Zuständigkeiten vergibt |
| Eine Leitung mit der Schutzstufe „intern“ kann auf der Seite weder Befugnisse entziehen noch Beziehungen beenden, weil sie den Abschnitt „Vertretung“ nicht sieht; die Dienste erlauben es. | N-08 | 0.3-G |
| Die Verknüpfung einer archivierten Person löst niemand; ihr Konto vertritt weiter, bis jemand die Befugnisse entzieht. | N-09 | 0.7.0 (Archivieren und Löschen) |
| Die Auswahl der Vertretung nennt den Benutzernamen des Kontos. Wer Konten anlegt, kann einen irreführenden Benutzernamen wählen; das Anlegen ist dem Administrator der Website vorbehalten. Zu prüfen, ob eine Bestätigung durch die vertretende Person selbst dazukommen soll (D1-1: „richtet ein oder bestätigt“). | N-03, Rest | 0.4.0 (Portal) |
| Die Rechtematrix kennt kein Konto, das bis „medizinisch“ reicht und zugleich die Person ist oder sie vertritt; der dritte Punkt von ADR 315 Nummer 17 ist nur in `PeopleTest` geprüft. | Nachprüfung, N-02 | mit der nächsten Erweiterung der Rechtematrix |
| Die Seite im Browser, mit Tastatur und Vorlesegerät, und über echtes HTTP. | 4.2 | Abnahme von 0.3.0 auf der Testseite |
| Zwei Änderungen derselben Person oder Zuständigkeit wirklich gleichzeitig auf zwei Verbindungen. | 4.2 | 0.5-C (Schutz bei gleichzeitigen Anfragen) |

### 4.7 Was das für die Stufe heißt

Paket 0.3-D hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald sein Pull Request gemergt ist: Der hohe Befund ist behoben und von einem Unbeteiligten nachgeprüft, und kein hoher oder kritischer Befund ist offen. „Auf der Testseite bestätigt“ ist es nicht; das kommt mit dem ersten Release von 0.3.0 auf der Testseite. Die Regeln 17 bis 19 und die Regel aus N-02 sind Verschärfungen, die der Assistent im Rahmen der Freigabe getroffen hat; der Betreiber kann sie in den [Entscheidungen](../ENTSCHEIDUNGEN.md) bestätigen oder ändern lassen. Am 15.12.2026 hat er dazu entschieden: Es bleibt bei diesen Regeln.

## 5. Paket 0.3-E

### 5.1 Ergebnis

**Kein Befund der Schwere „kritisch“ oder „hoch“.** Drei Befunde „mittel“, neun „niedrig“ und fünf Hinweise. Alle 17 sind im selben Pull Request eingearbeitet oder als Grenze beschrieben (Abschnitt 5.3).

Die Prüfung hat keinen Weg gefunden, auf dem eine Leitung ein Profilfeld über ihrer eigenen Schutzstufe festlegt, ändert, archiviert oder zurückholt, keinen Weg über die Grenze der Organisation, keinen Unterschied zwischen „gibt es nicht“ und „für dieses Konto verborgen“ auf der Seite der Einwilligungstexte, keine veröffentlichte Version, die sich ändert oder deren Nummer doppelt oder lückenhaft ist, keine roh ausgegebene Stelle, kein Formular, das ohne gültige Signatur wirkt, keine Meldung von PHP bei verformter Eingabe und keinen Inhalt im Protokoll oder in den Ereignissen.

Gefunden hat sie vor allem dreierlei:

- **R-01 (mittel):** Eine Organisationsleitung, die selbst als Person geführt wird, öffnete ein für die Person geschlossenes Feld über die Festlegung, änderte ihre eigene Antwort und schloss es wieder. Die Regel 15 aus ADR 315 hielt am einzelnen Zugriff, aber dieselbe Zuständigkeit durfte die Regel für das Feld ändern, und das Protokoll zeigte nicht, was geöffnet war.
- **R-02 (mittel):** Der vorbereitete Einwilligungstext zu Gesundheitsangaben sagte zu, die Angaben würden nur für diese eine Veranstaltung verwendet. Das Plugin speichert sie im Profil der Person für die ganze Organisation.
- **R-03 (mittel):** 14 Regeln hielt kein Test des Pakets, darunter, wer die Titel von Formularen in der Liste der Texte liest und dass ein Formular einer anderen Organisation nicht mitzählt. Der Code war an allen 14 Stellen richtig.

R-01 ist als neue Regel 9 in [ADR 320](../specification/adr-320-profilfelder-und-einwilligungstexte.md) geschlossen. Sie ist eine Verschärfung; ob sie für kleine Vereine passt, steht als Frage an den Betreiber in den [Entscheidungen](../ENTSCHEIDUNGEN.md).

### 5.2 Wie geprüft wurde

Ein eigener Prüfer (KI-Assistent in frischer Sitzung) bekam eine Arbeitskopie mit dem Stand des Pakets vor den Korrekturen (28 Dateien, 3884 neue Zeilen gegenüber dem Stand von Paket 0.3-D) und den Auftrag, nur zu berichten, was er selbst gelesen oder ausgeführt hat. Die Ergebnisse der ersten Prüfung kannte er nicht.

Er hat den ganzen Unterschied gelesen, dazu die Berechtigungsprüfung, die Dienste und die Datenzugriffe, auf die sich das Paket stützt. Ausgeführt hat er: die Unit-Tests, Stilprüfung und statische Analyse (ohne Meldung), die ganze Integrationssuite auf MariaDB 10.11 (164 Tests, grün) und auf MySQL 8.0 (in zwei Läufen, zusammen dieselben 164 Tests, grün), 13 eigene Proben auf MariaDB 10.11 und MySQL 8.0 mit gleichem Ergebnis und 120 Gegenproben, bei denen er jeweils eine Regel aus dem Code nahm oder verfälschte.

Aus den Proben, ohne Befund:

- **Grenze der eigenen Schutzstufe:** sechs Arten von Leitung gegen jede Stufe über der eigenen, je 18 Versuche über Seite und Dienst: alle abgelehnt, der Bestand unverändert.
- **Verborgen gegen nicht vorhanden:** zwölf Arten von Konto ohne das Recht, fünf Arten von Ziel, alle Schritte beider Seiten. Auf der Seite der Einwilligungstexte bekommen alle zwölf dieselbe Antwort. Auf der Seite der Profilfelder elf; die Ausnahme ist die Veranstaltungsleitung, die die Liste ohnehin lesen darf (R-16).
- **Versionen:** Der Wortlaut wird Byte für Byte gespeichert und zurückgelesen, auch mit 100.000 Bytes, Emoji, Rückstrichen und Prozentzeichen; die Nummern sind lückenlos, auch nach Archivieren, Zurückholen, Doppelklick und neun verformten Schreibweisen des Standes.
- **Ausgabe:** feindliche Werte direkt in die Tabellen geschrieben, zwölf Ansichten; keine Stelle gibt sie roh aus.
- **Verformte Eingaben:** 35 verformte Formulare und 16 verformte Adressen; keine Meldung von PHP, keine Ausnahme. Jede gefälschte, fremde oder für eine andere Seite ausgestellte Signatur wird abgewiesen.
- **Protokoll und Ereignisse:** keine Bezeichnung, kein Titel, kein Wortlaut, keine Antwort und kein Name in 20 Zeilen des Protokolls und 20 Ereignissen.

Von den 120 Gegenproben waren 103 rot. Von den 17 grünen zeigen 14 eine Lücke der Tests: Der Prüfer hat für sie elf Gegentests geschrieben, die mit der jeweiligen Änderung rot werden (Befund R-03). Drei der 14 fängt außerdem die Stilprüfung. Die übrigen drei sind keine Lücke: Zwei nehmen je eine von zwei Sperren für dieselbe Regel heraus (ein archivierter Text bekommt keine Version), und die andere hält; eine ändert kein Ergebnis, das der Prüfer erzeugen konnte.

Nicht geprüft hat der Prüfer: die Testseite, einen Browser und echtes HTTP, ein Vorleseprogramm, Kontrast und Vergrößerung, die vorbereiteten Texte und Schutzstufen aus rechtlicher Sicht, gleichzeitige Zugriffe außer an einer Stelle (zwei Veröffentlichungen desselben Textes), bei R-01 das Lesen (nur das Schreiben), die Gegenproben auf MySQL 8.0, die Tests des Pakets Behauptung für Behauptung (ihre Stärke ist über die Gegenproben gemessen), Multisite, andere Sprachen als Englisch und Deutsch und die Aktualisierung von einem älteren Stand der Datenbank.

### 5.3 Befunde und Umgang

„Nachgestellt“ heißt: Der Prüfer hat Code ausgeführt und die Ausgabe zitiert.

| Kennung | Schwere | Was falsch war | Nachgestellt | Umgang |
|---|---|---|---|---|
| R-01 | mittel | Wer die Organisation leitet und selbst als Person geführt wird, öffnete ein für die Person geschlossenes Feld über die Festlegung, änderte die eigene Antwort und schloss es wieder. Das Protokoll hielt nur die Schutzstufe fest, nicht, was Person und Vertretung durften. | ja, für das Schreiben | Behoben: Wer als Person der Organisation geführt wird, öffnet kein Feld für die Person; wer jemanden vertritt, keines für die Vertretung. Das tut eine zweite Leitung oder der Administrator der Website (ADR 320 Nummer 9). Schließen darf jede Leitung. Das Protokoll nennt jetzt vorher und nachher, was Person und Vertretung dürfen. Test mit Leitung als Person, Leitung als Vertretung, zweiter Leitung und Administrator. Frage an den Betreiber in den Entscheidungen. |
| R-02 | mittel | Der vorbereitete Text „Verwendung von Gesundheitsangaben“ sagte zu: „Die Angaben werden nur für diese Veranstaltung verwendet.“ Das Plugin speichert sie als Profilangaben für die ganze Organisation und löscht sie nicht. | gelesen; Einschätzung, keine Rechtsprüfung | Text geändert: Die Angaben werden für die Betreuung bei Veranstaltungen des Veranstalters verwendet und im Profil gespeichert, bis sie geändert oder gelöscht werden. Ein Test hält fest, dass kein vorbereiteter Text „nur für diese Veranstaltung“ zusagt. Die juristische Prüfung der Texte bleibt offen (5.5). |
| R-03 | mittel | 14 Regeln hielt kein Test des Pakets: wer die Titel von Formularen in der Liste liest, die Grenze der Organisation beim Hinweis auf Formulare, „eine archivierte Organisation bekommt keinen neuen Text“, der Stand eines Feldes bei geänderter Schutzstufe oder geänderten Rechten, die Stufe der Ausweisnummer, drei maskierte Ausgaben, die angebotenen Stufen, Ablehnung als Fehler gezeigt, zwei Beschriftungen, die Obergrenze von 100.000 Bytes. | ja, Gegenproben | Der Code war richtig, die Tests fehlten. Die elf Gegentests des Prüfers sind als sieben Tests in `tests/Integration/FieldsConsentsTest.php` übernommen. Alle 14 Gegenproben sind jetzt rot (Abschnitt 5.4). |
| R-04 | niedrig | Veröffentlichen zwei Konten wirklich gleichzeitig, bekam das zweite „Speichern fehlgeschlagen, später erneut versuchen“ statt „inzwischen hat jemand anderes eine Version veröffentlicht“. Nichts wurde überschrieben. | ja, beide Datenbanken | Behoben: Die letzte Version wird in der Transaktion mit Sperre gelesen. Test mit einer zweiten Datenbankverbindung, die zwischen Rechteprüfung und Sperre schreibt. |
| R-05 | niedrig | Zeichenfolgen wie `&amp;` oder `&copy;` im Text zeigte die Seite aufgelöst, also anders als gespeichert und unterschrieben. Titel und Bezeichnungen mit solchen Folgen änderten sich beim unveränderten Speichern. | ja | Behoben: Gezeigt wird Zeichen für Zeichen, was gespeichert ist (ADR 320 Nummer 10). Test mit benannten, dezimalen und hexadezimalen Folgen in Wortlaut, Titel, Bezeichnung, Zweck und Auswahl. |
| R-06 | niedrig | Der Hinweis auf Formulare mit älterer Version sah nur die 200 ältesten veröffentlichten Formulare an und sagte das nicht; dieselbe Version zweimal in einem Formular zählte doppelt. | ja | Behoben: Angesehen werden die 200 zuletzt veröffentlichten Formulare; gibt es mehr, steht „mindestens“ vor der Zahl und ein Satz darunter. Jedes Formular zählt je Text einmal. Test mit 201 Formularen. Eine vollständige Zählung bleibt offen (5.5). |
| R-07 | niedrig | Eine Leitung mit der Stufe „öffentlich“ legte `date_of_birth` auf „öffentlich“ an, eine mit „intern“ `allergies` auf „intern“. Im leeren Formular war die niedrigste Stufe vorgewählt. ADR 320 Nummer 7 behauptete, der Dienst lehne das ab. | ja | Teils behoben: Das Geburtsdatum ist mindestens „persönlich“, auch im Dienst. Vorgewählt ist „persönlich“ oder, wer nicht so weit reicht, die höchste eigene Stufe. Der Satz in ADR 320 ist berichtigt. Für frei benannte Felder kann das Plugin nicht wissen, was sie erfragen; ein Hinweis bei einem Schlüssel aus der Auswahl ist offen (5.5). |
| R-08 | niedrig | Die Seite änderte Eingaben still: Aus einem einzelnen `<` wurde `&lt;`, `%ab` verschwand, ein NUL-Zeichen in der Bezeichnung wurde gespeichert. | ja | Behoben: Die Seite nimmt nichts heraus; der Dienst lehnt ab, was keine lesbare Zeile ist (ADR 320 Nummer 10). Test: Eingaben mit spitzen Klammern und Prozentzeichen stehen gespeichert, wie sie geschrieben wurden; Steuerzeichen werden abgelehnt, über Seite und Dienst. |
| R-09 | niedrig | Unsichtbare Texte gingen durch: Versionen, Titel und Bezeichnungen nur aus geschütztem Leerzeichen, Zeichen ohne Breite oder Zeichen, die die Schreibrichtung umkehren. | ja | Behoben: Titel, Bezeichnung, Auswahlmöglichkeit und Zweck sind eine Zeile, die etwas Sichtbares zeigt, ohne Steuerzeichen und ohne Zeichen, die die Schreibrichtung umkehren; ein Wortlaut muss etwas Sichtbares zeigen. Test. Für die Felder eines Formulars gilt die Regel noch nicht (5.5). |
| R-10 | niedrig | Meldungen hatten weder `role` noch `aria-live`, obwohl ADR 320 sagte, sie würden vorgelesen. Die Tabellen hatten keinen Namen; gleichnamige Verweise führten zu verschiedenen Zielen. | ja, ohne Vorleseprogramm | Behoben: Fehler tragen `role="alert"`, Erfolge `role="status"`; beide Tabellen haben eine Überschrift für Vorleseprogramme; der Verweis eines Feldes nennt den Schlüssel. Test. Die Probe mit einem Vorleseprogramm bleibt offen (5.5). |
| R-11 | niedrig | „Sieht und ändert nicht“ war zweideutig; „mindestens 20 Zeichen“ und „höchstens 100 Zeichen“ zählten Bytes; die Kurzanleitung nannte Überschriften als Schaltflächen und eine Meldung, die es so nicht gibt; die Anrede wechselte. | Texte gelesen, Bytes ausgeführt | Berichtigt: „Sieht nichts und ändert nichts“; gezählt werden Zeichen; die deutschen Texte duzen durchgehend; die Kurzanleitung nennt Schaltflächen und Meldungen, wie sie auf der Seite stehen. Die Beschriftung des Wortlauts heißt auch englisch „Text of the consent“. |
| R-12 | niedrig | Nach einer abgelehnten Eingabe war das Eingetragene weg; die Meldung sagte es nicht. | gelesen | Teils behoben: Die Meldung sagt, dass die Seite die Eingabe nicht behält und dass „Zurück“ im Browser sie wieder zeigt. Die Eingabe über die Ablehnung hinweg zu behalten, ist offen (5.5). |
| R-13 | Hinweis | In einer archivierten Organisation ließ sich eine neue Version veröffentlichen. | ja | Behoben: Eine archivierte Organisation bekommt keinen neuen Text und keine neue Version (ADR 320 Nummer 5). Umbenennen, Archivieren und das Senken einer Schutzstufe bleiben erlaubt und stehen so im ADR. Test. |
| R-14 | Hinweis | Die Reihenfolge der Prüfungen verriet Kleinigkeiten: Ein archiviertes Feld über der eigenen Stufe antwortete „nicht verfügbar“, ein ungültiger Eintrag über der eigenen Stufe „ungültig“. | ja | Behoben: Die Reichweite wird vor Zustand und Gültigkeit geprüft; über der eigenen Stufe gibt es genau eine Antwort. Test für jede Leitung gegen jede höhere Stufe. |
| R-15 | Hinweis | Der Dienst nahm an, was die Seite nie schickt: eine leere Schutzstufe führte zu einer Rechte-Antwort, eine leere Befugnis speicherte „ändern ohne sehen“. | ja | Behoben: Ein leerer Wert ist ungültig; „ändern ohne sehen“ wird abgelehnt. Test gegen den Dienst allein. |
| R-16 | Hinweis | Sechs Sätze in ADR 320, Änderungsprotokoll und Kurzanleitung stimmten nicht genau mit dem Code. | gelesen, vier ausgeführt | Berichtigt, darunter: was die Liste der Profilfelder enthält, dass Archivieren die Antworten für alle verbirgt, dass Zeilenenden und Leerraum am Rand angeglichen werden und dass die Veranstaltungsleitung die Liste lesen darf. Diesen Abschnitt gibt es jetzt. |
| R-17 | Hinweis | Anmerkungen zu den anderen vier vorbereiteten Texten. | gelesen, keine Rechtsprüfung | „Fotos und Videos“ sagt jetzt, dass Bilder auf einer Website weltweit abrufbar sind und sich nicht sicher zurückholen lassen. „Schwimmen und Baden“ enthält keine eigene Erklärung zur Schwimmfähigkeit mehr, die mit der Erlaubnis widerrufen würde; der Text verweist auf die Angabe aus der Anmeldung. Dass „Ärztliche Behandlung im Notfall“ eine Ermächtigung und keine Einwilligung in eine Datenverarbeitung ist, steht bei den offenen Punkten (5.5). |

### 5.4 Prüfungen nach den Korrekturen

Auf dem Stand, der gemergt wird, liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request des Pakets.

Gegenproben nach den Korrekturen: 76, jede einzeln gegen `FieldsConsentsTest`, dann die Rechte-Matrix, dann die Unit-Tests, auf MariaDB 10.11. **72 von 76 ließen einen Test fehlschlagen.**

- 17 sind die grünen Gegenproben des Prüfers, auf den Code nach den Korrekturen übertragen. Die 14, die eine Lücke der Tests zeigten (R-03), sind jetzt rot. Die drei, die schon der Prüfer nicht als Lücke gewertet hat, sind weiter grün: zwei nehmen je eine von zwei Sperren für dieselbe Regel heraus, eine ändert kein Ergebnis.
- 59 sind neu und gelten den Korrekturen: die Regel aus R-01 und ihre Ausnahmen, die Angaben im Protokoll, die Reihenfolge der Prüfungen, die Regeln für Zeilen und Texte, das Lesen mit Sperre, die Anzeige Zeichen für Zeichen an sechs Stellen, die Meldungen und ihre Rollen, die vorgewählte Stufe, der Hinweis auf Formulare und der Text zu Gesundheitsangaben. 58 sind rot.
- Die eine grüne neue Gegenprobe schreibt das Zeichen `&` vor der Ausgabe als `&amp;` statt als `&#38;`. Nachgestellt und im Quelltext von WordPress 6.9 und 7.2 nachgelesen: Ab WordPress 6.9, der ältesten Version, die das Plugin unterstützt, ergeben beide Schreibweisen dieselbe Ausgabe. Das ist gleichwertiger Code und keine Lücke. Die Schreibweise `&#38;` bleibt, weil sie nicht von der Reihenfolge abhängt, in der WordPress Zeichenfolgen zurückverwandelt.

Die CI fand danach, was lokal nicht zu sehen war: Auf MariaDB 11.8 schlug der neue Test zu R-04 fehl. Diese Version bricht die Transaktion des zweiten Kontos mit dem Fehler 1020 ab („Record has changed since last read“, Voreinstellung `innodb_snapshot_isolation`), sobald es die Zeile sperren will, die das erste inzwischen geändert hat; die Seite meldete dann wieder „Speichern fehlgeschlagen“. Behoben an der Wurzel: Die Transaktionsverwaltung beginnt nach diesem Fehler von vorn, wie schon nach einer Verklemmung, und der neue Anlauf antwortet „veraltet“. Das gilt für jeden Dienst des Plugins. Lokal ließ sich MariaDB 11.8 nicht starten (das Abbild war nicht zu laden); den Nachweis führt die CI, die diese Version bei jedem Pull Request prüft.

Die 103 Gegenproben, die schon beim Prüfer rot waren, liefen nach den Korrekturen nicht noch einmal. Die Tests, die sie rot machten, gibt es alle noch; wo sich eine Erwartung mit einer Korrektur geändert hat, steht das in Abschnitt 5.3.

**Nicht erneut unabhängig geprüft** sind die Änderungen nach der Zweitprüfung: die Regel aus R-01, die strengeren Regeln für Zeilen und Texte, die Anzeige Zeichen für Zeichen, die Reihenfolge der Prüfungen und die neuen Tests. Sie sind getestet und mit den 59 neuen Gegenproben belegt. Ein Befund „hoch“ oder „kritisch“ war zu diesem Zeitpunkt nicht offen. Einen zweiten Blick bekommen sie mit der Zweitprüfung von Paket 0.3-F, das dieselben Regeln für Texte auf die Felder eines Formulars ausdehnt.

Aus den Proben des Prüfers dauerhaft geworden sind seine elf Gegentests, zusammengefasst zu sieben Tests; dazu kommen acht neue Tests zu den Korrekturen, alle in `tests/Integration/FieldsConsentsTest.php`.

### 5.5 Was für spätere Pakete bleibt

Gesammelt in [Issue 128](https://github.com/orgavela/Orgavela-Plugin/issues/128):

| Punkt | Woher | Gehört zu |
|---|---|---|
| Eine abgelehnte Eingabe behält die Seite nicht; die Meldung sagt es und nennt „Zurück“ im Browser. Die Eingabe über die Ablehnung hinweg behalten, vor allem einen langen Einwilligungstext. | R-12 | 0.3-F (der Formular-Editor braucht dasselbe) |
| Die strenge Regel für Zeilen (kein Steuerzeichen, kein Zeichen, das die Schreibrichtung umkehrt, etwas Sichtbares) gilt für Profilfelder und Einwilligungstexte, noch nicht für die Felder eines Formulars. | R-08, R-09; Issue 123 | 0.3-F |
| Kein Hinweis „dieses Profilfeld wird von veröffentlichten Formularen verwendet“ beim Archivieren. | ADR 320, Grenzen | 0.3-F |
| Eine Leitung mit niedriger Schutzstufe kann ein Feld mit einem Schlüssel wie `allergies` von Hand auf ihrer Stufe anlegen; fest ist nur das Geburtsdatum. Zu prüfen: Hinweis auf der Seite, wenn der Schlüssel einem vorbereiteten Feld mit höherer Stufe entspricht. | R-07 | 0.3-G |
| Die Regel „niemand öffnet ein Feld für das eigene Konto“ fragt nur nach dem eigenen Konto, nicht nach nahestehenden Personen, und gilt nicht für den Administrator der Website. Frage an den Betreiber in den Entscheidungen. | R-01 | nach der Antwort des Betreibers |
| Die fünf vorbereiteten Einwilligungstexte juristisch prüfen lassen. „Ärztliche Behandlung im Notfall“ ist eine Ermächtigung und keine Einwilligung in eine Datenverarbeitung; sie steht in derselben Liste. | R-02, R-17 | vor 1.0.0 |
| Der Hinweis auf Formulare mit älterer Version sieht sich die 200 zuletzt veröffentlichten Formulare an und sagt es, wenn es mehr gibt. Eine vollständige Zählung für große Organisationen. | R-06 | 0.9.0 (Last) |
| Beide Seiten im Browser, mit Tastatur und Vorleseprogramm, und über echtes HTTP. | Prüfbericht, „Nicht geprüft“ | Abnahme von 0.3.0 auf der Testseite |
| Zwei Änderungen desselben Profilfeldes und zwei neue Felder mit demselben Schlüssel wirklich gleichzeitig auf zwei Verbindungen. Für das Veröffentlichen einer Version gibt es den Test. | Prüfbericht, „Nicht geprüft“ | 0.5-C (Schutz bei gleichzeitigen Anfragen) |
| Die Änderungen nach der Zweitprüfung (Regel aus R-01, Textregeln, Anzeige Zeichen für Zeichen, Reihenfolge der Prüfungen) hat kein Unbeteiligter gesehen. | Abschnitt 5.4 | Zweitprüfung von 0.3-F |

### 5.6 Was das für die Stufe heißt

Paket 0.3-E hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald sein Pull Request gemergt ist: Die Zweitprüfung hat keinen hohen oder kritischen Befund hinterlassen. „Auf der Testseite bestätigt“ ist es nicht; das kommt mit dem ersten Release von 0.3.0 auf der Testseite. Die Regel 9 aus ADR 320 und die strengeren Regeln für Texte sind Verschärfungen, die der Assistent im Rahmen der Freigabe getroffen hat; der Betreiber kann sie in den [Entscheidungen](../ENTSCHEIDUNGEN.md) bestätigen oder ändern lassen.

## 6. Paket 0.3-F

### 6.1 Ergebnis

**Kein Befund der Schwere „kritisch“ oder „hoch“.** Ein Befund „mittel“, zehn „niedrig“ und sieben Hinweise. Alle 18 sind im selben Pull Request eingearbeitet oder als Grenze beschrieben (Abschnitt 6.3).

Die Prüfung hat keinen Weg gefunden, auf dem ein Konto ohne das Recht, mit abgelaufener, künftiger oder entzogener Zuständigkeit oder aus einer anderen Organisation ein Formular liest oder ändert, keinen Unterschied zwischen „gibt es nicht“ und „für dieses Konto verborgen“, keinen Schritt, der ohne gültige Signatur wirkt, keine Stelle, an der Markup aus einem Titel, einer Bezeichnung, einer Auswahlmöglichkeit oder einem Wert ausgeführt würde, keine Meldung von PHP bei verformter Eingabe, keinen Inhalt im Protokoll oder in den Ereignissen und keinen Entwurf, der über die Seite oder die REST-Schnittstelle eine Regel bricht.

Gefunden hat sie vor allem:

- **S-01 (mittel):** Ein Entwurf mit zwei Feldern, die je für sich eine Regel verletzen, ließ sich auf der Seite nicht berichtigen. Der Dienst nimmt keinen Entwurf an, der eine Regel verletzt; jeder Schritt an einem der beiden Felder scheiterte am anderen, und geleert werden konnte der Entwurf auch nicht. ADR 321, Kurzanleitung und Änderungsprotokoll sagten das Gegenteil, und der Test des Pakets hatte die Stelle mit einem Eingriff in die Datenbank überbrückt. Solche Entwürfe entstehen nur aus Beständen von vor einer Regel oder an den Regeln vorbei.
- **S-02, S-03 (niedrig):** Die Seite zeigte einfache Bedingungen, die ein anderes Programm geschrieben hatte, als ihre eigenen und schrieb sie beim Speichern um (`"5"` wurde `5`, eine Gruppe mit einem Mitglied wurde ausgepackt) oder sperrte das Feld, weil sie den Wert nicht lesen konnte. Eine Altersregel in einem Formular ohne Veranstaltung ließ sich nicht speichern.
- **S-15 bis S-17 (niedrig, zweiter Blick auf 0.3-E):** Die Regel für Zeilen ließ die Steuerzeichen oberhalb von ASCII, die Zeilentrenner U+2028 und U+2029 und Leerraum am Rand durch, der kein ASCII ist. Ein Titel nur aus einem Füllzeichen galt als sichtbar. Der Wortlaut eines Einwilligungstextes nahm Zeichen an, die die Schreibrichtung umkehren, und unsichtbare „Tag“-Zeichen.

### 6.2 Wie geprüft wurde

Ein unbeteiligter Prüfer (eigener Agent ohne Kenntnis der Entstehung, mit dem Code und den Dokumenten, nicht mit den Ergebnissen der ersten Prüfung) hat in einer eigenen Kopie gearbeitet: WordPress 7.2, PHP 8.3, MariaDB 10.11 und MySQL 8.0, nur erfundene Daten.

- **Teil A, das Paket:** die Seite, die geänderten Regeln, die deutschen Texte, die Tests und die Dokumente.
- **Teil B, zweiter Blick auf 0.3-E:** die vier Änderungen, die nach der Zweitprüfung von 0.3-E entstanden waren und die kein Unbeteiligter gesehen hatte (Abschnitt 5.4): die Regel „niemand öffnet ein Feld für das eigene Konto“ mit der Reihenfolge der Prüfungen, die Regeln für Zeilen und Texte, die Anzeige Zeichen für Zeichen und der neue Anlauf nach Fehler 1020.
- **Eigene Proben:** 22 Probetests mit 244 Prüfungen auf dem gestarteten Plugin und drei Skripte ohne Datenbank, darunter 38 verformte Anfragen, 29 feindliche Zeichenfolgen an jeder Stelle der Seite „Formulare“, 20 an 280 Stellen der Seiten „Profilfelder“ und „Einwilligungstexte“, Protokoll und Ereignisse Zeile für Zeile, die REST-Schnittstelle mit den neuen Gründen, und ein echter Fehler 1020 auf MariaDB 10.11 mit eingeschalteter Einstellung `innodb_snapshot_isolation`.
- **Gegenproben am Quelltext:** 69 gezielte Änderungen, jede einzeln gegen die Unit-Tests, die Tests der Seite und bei Bedarf die ganze Suite. 56 ließen einen Test fehlschlagen, 13 nicht. Von den 13 sind 9 Lücken der Tests (S-07, S-08) und 4 keine: eine zweite Sperre für dieselbe Regel oder gleichwertiger Code.
- **Nicht geprüft** hat der Prüfer: die Seite im Browser, mit Tastatur und Vorleseprogramm und über echtes HTTP; den Menüpunkt im laufenden WordPress; zwei Schritte wirklich gleichzeitig; Multisite; PHP 8.4 und 8.5; MariaDB 11.8; die Testseite.

### 6.3 Befunde und Umgang

| Nr. | Schwere | Befund | Umgang |
|---|---|---|---|
| S-01 | mittel | Zwei Felder, die je für sich eine Regel verletzen, standen einander im Weg; die Dokumente versprachen, der Entwurf lasse sich Feld für Feld berichtigen. | `FormSchema::problems()` nennt jetzt jedes betroffene Feld, auch ein Feld, das etwas Ungültiges liest, neben einem Feld, das für sich ungültig ist. Sind mehrere Felder markiert, bietet die Liste an, alle markierten gemeinsam zu entfernen; ein Feld, das ein entferntes liest, geht mit. Die Meldung „ein anderes Feld“ nennt den Weg. Dokumente und Testkommentar berichtigt; neuer Test ohne Eingriff in die Datenbank für den Ausweg. ADR 321 Nummer 7. |
| S-02 | niedrig | Einfache Bedingungen eines anderen Programms wurden still umgeschrieben oder sperrten das Feld. | Die Seite nennt eine Bedingung nur dann ihre eigene, wenn sie sie aus der gezeigten Wahl genau so wieder schreibt (Gegenprobe im Code). Alles andere wird in Worten gezeigt und behalten. ADR 321 Nummer 5. Test mit elf Schreibweisen. |
| S-03 | niedrig | Altersregel in einem Formular ohne Veranstaltung: keine Wahl angekreuzt, Speichern abgelehnt. | Folgt aus S-02: Die Seite zeigt „Diese Bedingung behalten“. Test mit einer Anfrage, wie der Browser sie schickt. |
| S-04 | niedrig | „Anmeldung und Termine“ zeigte den Titel eines Formulars nicht Zeichen für Zeichen (`&amp;` als `&`). | `FormText::literal()` an den drei Stellen; Test für alle drei. |
| S-05 | niedrig | Ein abgelehnter Schlüssel kam nicht Zeichen für Zeichen zurück. | `FormText::literal()` an beiden Stellen; Test. |
| S-06 | niedrig | Ein Entwurf mit anderer Schemaversion oder weiteren Angaben wurde beim ersten Schritt als Version 1 neu geschrieben. Bei einem Kreis von Bedingungen war kein Feld markiert, und der Hinweis sprach vom „markierten Feld“. | Ein solcher Entwurf gilt als nicht anzeigbar: kein Schritt ändert ihn, die Seite bietet nur den leeren Entwurf an. Ein Kreis wird jedem Feld zugeschrieben, das auf ihm liegt. Der Hinweis hat drei Fassungen: kein, ein oder mehrere markierte Felder. Tests. |
| S-07 | niedrig | Die Namen der neuen Gründe `draft_empty` und `condition_type` und der Weg über die REST-Schnittstelle waren ungetestet. | `RestTest` prüft beide, den unpassenden Vergleich auch in der Tiefe und für ein Profilfeld beim Veröffentlichen, dazu die Zeilenregel für Titel und Bezeichnung. |
| S-08 | niedrig | Sieben weitere Stellen ohne Test: das Recht am Menüpunkt, das Lesen der Eingabe wie vom Browser, die Eingabe eines anderen Schritts, zwei Ausgaben ohne Schutz, die Zahl der Anläufe für einen Schlüssel, die Zeilenregel für den Titel. | Je ein Testfall in `FormScreenTest::test_what_the_second_review_found_without_a_test`. |
| S-09 | Hinweis | Der Name einer Meldung in der Adresse löst die Meldung aus, auch „gespeichert“, ohne dass etwas geschah. Nur feste Texte. | Als Grenze in ADR 321 beschrieben; gilt für alle vier Verwaltungsseiten. Offener Punkt für 0.3-G. |
| S-10 | Hinweis | „1.000“ und „1,000“ werden als 1 gelesen. | Die Meldung an der Eingabe und die Kurzanleitung sagen „ohne Tausendertrennzeichen“. Test für neun Schreibweisen, die abgelehnt werden. |
| S-11 | Hinweis | Der 29. gleiche Titel endete mit „Schlüssel vergeben“ an einem leeren Feld. | Eigene Meldung: Aus dem Titel ließ sich kein freier Schlüssel bilden, bitte einen eintragen. Test. |
| S-12 | Hinweis | Eine Auswahlmöglichkeit lässt sich umbenennen, während eine Bedingung sie nennt. | Bewusst nicht Teil der Regel (ADR 321 Nummer 6). Als Grenze beschrieben, Hinweis in der Kurzanleitung. Offener Punkt für 0.6-E. |
| S-13 | Hinweis | Dokumente und Kommentare, die mehr oder anderes sagten als der Code. | Berichtigt: Verweise in ADR 321, die Zeile „Wer das darf“ der Kurzanleitung, zwei Kommentare in den Tests, der Text unter „Diese Bedingung behalten“, die Angabe zu MariaDB und Fehler 1020. |
| S-14 | Hinweis | Ein unbekannter Feldtyp ohne Schutz der Zeichenreferenzen; eine Meldung zu Auswahlmöglichkeiten ohne Eingabefeld; ein veralteter Schritt ohne Änderung antwortete „nichts geändert“. | Alle drei behoben. Ein veralteter Stand wird jetzt vor allem anderen gemeldet. Tests. |
| S-15 | niedrig | `PlainText::is_line()` ließ Steuerzeichen oberhalb von ASCII, U+2028, U+2029 und Leerraum am Rand durch, der kein ASCII ist. | Regel genauer gefasst; gilt für Profilfelder, Titel von Einwilligungstexten und Formulare. Nachtrag in ADR 320 Nummer 4. Unit-Test mit 23 abgelehnten und 10 angenommenen Zeilen, darunter Persisch, Hebräisch und zusammengesetzte Emoji. |
| S-16 | niedrig | `PlainText::shows()` hielt Füllzeichen und einen Akzent ohne Buchstaben für sichtbar. Gleich aussehende Auswahlmöglichkeiten gelten als verschieden. | Sichtbar ist ein Buchstabe, eine Ziffer, ein Satzzeichen oder ein Symbol, kein Füllzeichen. Unit-Test. Das Gleichsetzen gleich aussehender Texte bleibt offen (Issue 131). |
| S-17 | niedrig | Der Wortlaut eines Einwilligungstextes nahm Zeichen an, die die Schreibrichtung umkehren, Steuerzeichen oberhalb von ASCII, U+2028 und unsichtbare „Tag“-Zeichen. | Abgelehnt; Richtungsmarken bleiben erlaubt. Nachtrag in ADR 320 Nummer 5. Unit-Test. Veröffentlichte Versionen werden nicht neu geprüft. |
| S-18 | Hinweis | Kein Fehler in der Regel „niemand öffnet ein Feld für das eigene Konto“, in der Reihenfolge der Prüfungen und im neuen Anlauf nach Fehler 1020. Vier Beobachtungen, darunter: Ein neues Feld kann offen für die eigene Person angelegt werden. | Als Grenze in ADR 320 beschrieben: Ein neues Feld hat keine Antwort, und die Grenze der Schutzstufe gilt beim Anlegen. Der neue Anlauf ist mit einem echten Fehler 1020 nachgestellt: zwei Anläufe, der erste zurückgerollt, der Rückruf nach dem Abschluss einmal. |

### 6.4 Prüfungen nach den Korrekturen

Auf dem Stand, der gemergt wird, liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request des Pakets.

Gegenproben nach den Korrekturen: 37, jede einzeln gegen die Unit-Tests und die Tests, die die Stelle halten sollen, auf MariaDB 10.11. **Alle 37 lassen einen Test fehlschlagen.**

- 9 sind die Gegenproben des Prüfers, die eine Lücke der Tests gezeigt hatten (S-07, S-08). Sie sind jetzt rot.
- 28 sind neu und gelten den Korrekturen: das gemeinsame Entfernen und seine Grenzen, der veraltete Stand zuerst, Entwürfe anderer Art, die Gegenprobe für eigene Bedingungen, die Zuschreibung eines Kreises und gemeinsam verletzter Regeln, die Regeln für Zeilen, Sichtbares und Einwilligungstexte, die Anzeige Zeichen für Zeichen an fünf Stellen und die neuen Meldungen. Im ersten Lauf waren 26 rot; die zwei grünen (Titel eines Formulars im Lesefeld und als nicht mehr gelisteter Eintrag auf „Anmeldung und Termine“) haben einen Test bekommen und sind im zweiten Lauf rot.

Die 56 Gegenproben, die schon beim Prüfer rot waren, liefen nach den Korrekturen nicht noch einmal. Die Tests, die sie rot machten, gibt es alle noch; wo sich eine Erwartung mit einer Korrektur geändert hat (eine Gruppe mit einem Mitglied wird behalten und nicht mehr als eigene Wahl gezeigt; neben einem für sich ungültigen Feld wird auch das Feld markiert, das etwas Ungültiges liest), steht das in Abschnitt 6.3.

**Nicht erneut unabhängig geprüft** sind die Korrekturen selbst: das gemeinsame Entfernen, die Gegenprobe für Bedingungen, die genauer gefassten Regeln für Texte und die neuen Tests. Sie sind getestet und mit den 28 neuen Gegenproben belegt. Ein Befund „hoch“ oder „kritisch“ war zu diesem Zeitpunkt nicht offen. Einen zweiten Blick bekommen sie mit der Zweitprüfung von Paket 0.3-G.

### 6.5 Was für spätere Pakete bleibt

Gesammelt in [Issue 131](https://github.com/orgavela/Orgavela-Plugin/issues/131):

| Punkt | Woher | Gehört zu |
|---|---|---|
| Ein Formular umbenennen, archivieren, kopieren; ein Feld kopieren. | ADR 321, Grenzen | 0.6-E |
| Bedingungen mit mehreren Teilen auf der Seite schreiben. | ADR 321, Grenzen | 0.6-E |
| Mehrere Felder, die je für sich eine Regel verletzen, gemeinsam berichtigen statt nur gemeinsam entfernen. | S-01 | 0.6-E |
| Warnung, wenn eine umbenannte Auswahlmöglichkeit in einer Bedingung genannt ist. | S-12 | 0.6-E |
| Die Meldung nach einem Schritt nicht allein an die Adresse binden; gilt für alle vier Verwaltungsseiten. | S-09 | 0.3-G |
| Eine abgelehnte Eingabe auch auf den Seiten „Profilfelder“ und „Einwilligungstexte“ behalten. | R-12 | 0.3-G |
| Gleich aussehende Titel und Auswahlmöglichkeiten gleichsetzen. | S-16 | vor 1.0.0 |
| Eine abgelaufene oder künftige Vertretung zählt für „niemand öffnet ein Feld für das eigene Konto“ wie eine laufende; die Meldung erklärt das nicht. | S-18 | 0.3-G |
| Altersregel in einem Formular ohne Veranstaltung im Dienst ablehnen. | ADR 321, Grenzen | 0.4-A |
| Hinweis beim Archivieren eines Profilfeldes, das Formulare lesen. | ADR 320, Grenzen | 0.4-A |
| Formulare einer archivierten Organisation lesen können. | N-13 | mit dem Archivieren von Organisationen |
| Die Seite im Browser, mit Tastatur und Vorleseprogramm, und über echtes HTTP. | Prüfbericht, „Nicht geprüft“ | Abnahme von 0.3.0 auf der Testseite |
| Zwei Bearbeiter desselben Entwurfs wirklich gleichzeitig auf zwei Verbindungen. | Prüfbericht, „Nicht geprüft“ | 0.5-C |
| Die Korrekturen nach dieser Zweitprüfung hat kein Unbeteiligter gesehen. | Abschnitt 6.4 | Zweitprüfung von 0.3-G |

Erledigt sind mit diesem Paket aus den früheren Abschnitten: der Vergleich, der zum Typ passt, und die Altersgrenze über die Altersregel (Abschnitt 1.5, Issue 119); Steuerzeichen in Titeln und Bezeichnungen und der Schutz jeder Ausgabe (Abschnitt 3.5); die strenge Regel für die Felder eines Formulars und das Behalten einer abgelehnten Eingabe im Formular-Editor (Abschnitt 5.5, Issues 123 und 128); der zweite Blick auf die Änderungen nach der Zweitprüfung von 0.3-E (Abschnitt 5.5).

### 6.6 Was das für die Stufe heißt

Paket 0.3-F hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald sein Pull Request gemergt ist: Die Zweitprüfung hat keinen hohen oder kritischen Befund hinterlassen. „Auf der Testseite bestätigt“ ist es nicht; das kommt mit dem ersten Release von 0.3.0 auf der Testseite. Die strengeren Regeln aus ADR 321 Nummer 6 und 7 und die Nachträge in ADR 320 sind Verschärfungen, die der Assistent im Rahmen der Freigabe getroffen hat; die Frage zum Datumsvergleich mit dem Geburtsdatum steht in den [Entscheidungen](../ENTSCHEIDUNGEN.md).

## 7. Paket 0.3-G

### 7.1 Ergebnis

**Ein Befund der Schwere „hoch“, behoben und nachgeprüft.** Dazu zwei Befunde „mittel“, acht „niedrig“ und neun Hinweise. Kein Befund „kritisch“. Die Nachprüfung der Korrekturen fand keinen Befund „hoch“ oder „kritisch“, aber einen „mittel“, sieben „niedrig“ und sechs Hinweise (Abschnitt 7.5).

Die Prüfung hat keinen Weg gefunden, auf dem ein Konto über die Dienste etwas erreicht, wofür ihm das Recht oder die Zuständigkeit fehlt, kein Formular, das ohne gültige Signatur wirkt, kein Siegel, das ein fremdes Konto herstellen oder auf einer anderen Seite oder für eine andere Meldung benutzen kann, keine Stelle, an der Markup aus einer Eingabe ausgeführt würde, und keine Meldung von PHP bei verformter Eingabe (780 verformte Aufrufe der sechs Seiten).

Gefunden hat sie vor allem:

- **T-01 (hoch):** Wer eine Organisation oder eine Veranstaltung leitet, konnte mit diesem Paket keine Veranstaltung mehr anlegen. Die Liste der Veranstaltungen hängt jetzt unter dem Menü „OrgaVela“; für einen so eingehängten Beitragstyp legt WordPress keinen Eintrag zum Anlegen an, und die Zugriffsprüfung des Menüs lehnte die Seite „Veranstaltung hinzufügen“ für Konten ohne das Recht, Beiträge zu schreiben, mit 403 ab. Betroffen waren genau die beiden Leitungsrollen. Die Tests des Pakets bauten das Menü von Hand nach und bemerkten es nicht. Auf `main` war der Fehler nie.
- **T-02 (mittel):** Zuständigkeiten aus der Zeit vor dem Paket wurden bei der Aktualisierung nicht abgeglichen. Eine abgelaufene Zuständigkeit behielt ihre von Hand vergebene Rolle und damit jetzt das Hochladerecht; eine geltende ohne Rolle bekam die Rolle nicht.
- **T-04 (mittel):** Mit dem Hochladerecht allein ließ WordPress eine Leitung ein Bild hochladen und danach weder beschriften noch wieder löschen, auch kein falsches Bild und keines mit Personen darauf.

### 7.2 Wie geprüft wurde

Ein unbeteiligter Prüfer (eigener Agent ohne Kenntnis der Entstehung und der ersten Prüfergebnisse, mit dem Code und den Dokumenten) hat in einer eigenen Kopie gearbeitet: WordPress 7.2, PHP 8.3, MariaDB 10.11 und MySQL 8.0, nur erfundene Daten.

- **Teil A, das Paket:** der eine Commit des Pakets vor den Korrekturen (40 Dateien): der Abgleich der Rollen, das Menü, das Siegel der Meldungen, die Zählung über der Liste der Veranstaltungen, die fünf Seiten mit ihren Rückfragen, das Hochladerecht, ADR 322, die Kurzanleitungen und die deutschen Texte.
- **Teil B, zweiter Blick auf 0.3-F:** die Änderungen, die nach der Zweitprüfung von 0.3-F entstanden waren und die kein Unbeteiligter gesehen hatte (Abschnitt 6.4): das gemeinsame Entfernen markierter Felder, die Gegenprobe für eigene Bedingungen und die genauer gefassten Regeln für Zeilen und Einwilligungstexte.
- **Eigene Proben:** neun Probetests auf dem gestarteten Plugin mit 41 festgehaltenen Beobachtungen, auf beiden Datenbanken gleich, und ein Skript ohne Datenbank. Darunter: das Menü von WordPress selbst (`wp-admin/menu.php`) für ein Konto ohne das Recht, Beiträge zu schreiben; die Rollen an den Rändern (genauer Zeitpunkt, nicht lesbare Tabelle, „Rolle ändern“ auf drei Wegen, Zeilen wie vor dem Paket); was das Hochladerecht bringt, auch über die REST-Schnittstelle von WordPress; jede Zahl über der Liste gegen die Liste für vier Konten; 780 verformte Aufrufe; die behaltene Eingabe mit Markup, Richtungszeichen, NUL und 70.000 Zeichen; das Siegel gegen fremde Konten, andere Seiten, andere Meldungen und nach Ablauf.
- **Gegenproben am Quelltext:** 58 gezielte Änderungen, jede einzeln gegen die Tests des Pakets. 45 ließen einen Test fehlschlagen, 13 nicht. Von den 13 sind elf Lücken der Tests (T-09) und zwei vermutlich gleichwertiger Code (T-20).
- **Nicht geprüft** hat der Prüfer: einen wirklichen Browser, einen wirklichen Datei-Upload und den Editor; Tastatur und Vorleseprogramm für die Rückfragen; Multisite und eine Website mit weiteren Plugins, die Rollen ändern; Gleichzeitigkeit (T-15 ist eine Vermutung); die Aktualisierung einer bestehenden Website als Ganzes (nachgestellt sind die Zeilen von vorher, nicht der Wechsel der Version); die Testseite; PHP 8.4 und 8.5; MariaDB 11.8.

### 7.3 Befunde und Umgang

| Nr. | Schwere | Befund | Umgang |
|---|---|---|---|
| T-01 | hoch | „Veranstaltung hinzufügen“ antwortete den beiden Leitungsrollen mit 403. | Das Menü „OrgaVela“ hat einen eigenen Eintrag „Veranstaltung hinzufügen“ mit dem Recht, Veranstaltungen anzulegen; damit kennt die Zugriffsprüfung von WordPress die Seite. Ein neuer Test lädt das Menü von WordPress selbst für eine Leitung ohne das Recht, Beiträge zu schreiben, und für ein Konto ohne Zuständigkeit. ADR 322 Nummer 1, Kurzanleitung. |
| T-02 | mittel | Zuständigkeiten von vor dem Paket wurden bei der Aktualisierung nicht abgeglichen. | Bei jedem Wechsel des Stands der Rechte gleicht das Plugin einmal jedes Konto mit einer Zuständigkeit ab, bis zu 1.000 Konten; ein Lesefehler bricht dabei nichts ab. Test mit Zeilen, wie sie vor dem Paket entstanden. ADR 322 Nummer 3. |
| T-03 | niedrig | „Rolle ändern“ für das angemeldete Konto über ein anderes Objekt und die Folge „Rolle setzen, dann Rolle dazugeben“ ließen die Rolle der Zuständigkeit verschwinden. | Der Abgleich liest das Konto frisch, zieht das Objekt des angemeldeten Kontos nach und läuft auch, wenn WordPress eine einzelne Rolle gibt oder nimmt. Eine Rolle des Plugins, die jemand gezielt einzeln nimmt, bleibt weiter weg. Tests für beide Fälle und für `wp_update_user()`. |
| T-04 | mittel | Leitungen konnten eigene Uploads weder beschriften noch löschen. | Wer eine der beiden Leitungsrollen hat, darf die Dateien ändern und löschen, die das Konto selbst hochgeladen hat, und keine anderen. Das Plugin beantwortet dafür die Frage von WordPress nach dem Recht an der einzelnen Datei; die Rollen bekommen kein weiteres Recht. Test, auch über die REST-Schnittstelle von WordPress. ADR 322 Nummer 2; als Frage an den Betreiber in den [Entscheidungen](../ENTSCHEIDUNGEN.md). |
| T-05 | niedrig | Ohne ein Recht antwortete WordPress auf die Adresse der Übersicht „Seite gibt es nicht“; der Satz aus ADR 322 war nicht erreichbar. | Die Übersicht ist für ein Konto ohne Recht ohne Menü bekannt gemacht und zeigt den Satz, dass das Konto keine Zuständigkeit hat. Test über die Zugriffsprüfung von WordPress. |
| T-06 | niedrig | „Meine“ über der Liste zählte nach dem Konto, das eine Veranstaltung angelegt hat, an der Bedingung der Liste vorbei. | Die Auswahl „Meine“ gibt es für Veranstaltungen nicht mehr. Test, Änderungsprotokoll. |
| T-07 | niedrig | Ein veraltetes Formular eines Einwilligungstextes behält die Eingabe; ADR 322 und die Entwicklerdoku sagten das Gegenteil. | Das Verhalten bleibt: Ein langer Text ginge sonst verloren, und die Meldung sagt, dass er darunter zu lesen und erneut zu veröffentlichen ist. Beide Dokumente berichtigt, der Fall steht jetzt als Test. |
| T-08 | niedrig | „Rolle ändern“ auf eine Rolle des Plugins, für die das Konto früher eine Zuständigkeit hatte, ließ das Konto ohne jede Rolle zurück. | Zuerst bekam das Konto in diesem Fall die Standardrolle der Website. Nach der Nachprüfung (U-01) bekommt es die Rollen zurück, die es vor dem Schritt hatte, und keine andere. „Keine Rolle für diese Website“, bewusst gewählt, bleibt. Test; in den Entscheidungen bei der offenen Frage zu von Hand geänderten Rollen genannt. |
| T-09 | niedrig | Das Menü von WordPress lief in keinem Test; elf Gegenproben blieben unbemerkt. | Test mit dem Menü von WordPress (T-01). Zu den elf Stellen je ein Testfall; zehn der elf Gegenproben sind jetzt rot. Die elfte (Rückfrage „Entziehen“ ohne das Recht) ist gleichwertiger Code: Die Zuständigkeiten liest die Seite nur für ein Konto, das sie vergeben darf. |
| T-10 | Hinweis | Die Rolle mit dem Hochladerecht bleibt in drei Lagen länger als die Zuständigkeit: nach dem letzten Tag, bis das Konto wiederkommt; solange die Veranstaltung im Papierkorb liegt; wenn das Plugin abgeschaltet ist. | Als Grenze in ADR 322 beschrieben: Das Hochladerecht läuft nicht durch die Berechtigungsprüfung des Plugins. |
| T-11 | Hinweis | Ein NUL-Zeichen in einer behaltenen Eingabe stand roh in der Ausgabe. | Die drei Seiten entfernen NUL aus der behaltenen Eingabe. Test. |
| T-12 | Hinweis | Das Siegel einer Meldung galt für jede Person, jedes Feld und jeden Text derselben Seite; `StepNotice::to()` kodierte weitere Angaben nicht. | Das Siegel gilt für genau die Adresse, für die es geschrieben wurde; weitere Angaben werden kodiert. Tests auf den Seiten „Personen“, „Profilfelder“ und „Einwilligungstexte“. |
| T-13 | Hinweis | „Neu beginnen mit leerem Entwurf“ nahm den ganzen Entwurf mit einem Klick. | Rückfrage wie bei den anderen Schritten, die etwas wegnehmen. Test. |
| T-14 | Hinweis | Ohne Skripte zeigt neu laden die Meldung wieder, solange das Siegel gilt. | ADR 322 Nummer 5 sagt das jetzt so. |
| T-15 | Hinweis, Vermutung | Zwei gleichzeitige Vergaben an dasselbe Konto können eine Rolle verlieren, bis der nächste Abgleich läuft. | Als Grenze in ADR 322 beschrieben; nicht nachgestellt. Offener Punkt für 0.5-C. |
| T-16 | Hinweis | Die Rückfrage hatte keine Überschrift, die ein Vorleseprogramm in der Liste der Überschriften findet. | Der Titel der Rückfrage ist eine Überschrift. Tests auf allen drei Seiten. Mit einem Vorleseprogramm nicht geprüft. |
| T-17 | niedrig | Das gemeinsame Entfernen nahm auch Felder weg, die die Seite nie markiert hatte. | Vor dem Schritt steht eine Rückfrage, die jedes Feld nennt, das dabei geht. Test mit dem Fall des Prüfers. |
| T-18 | niedrig | Eine gespeicherte Bedingung mit Leerraum am Rand, Zeilenumbruch oder Tabulator galt als eigene und wurde beim Speichern umgeschrieben. | Eine solche Bedingung zeigt die Seite in Worten und behält sie. Test mit vier Schreibweisen. |
| T-19 | Hinweis | Drei Ränder der Zeichenregeln: ein Zeichen, das nichts zeigt und als sichtbar zählt; Tag-Zeichen im Titel erlaubt, im Text einer Einwilligung nicht; die Mindestlänge mit unsichtbaren Zeichen erreichbar. | Als Grenze in ADR 322 beschrieben. Offener Punkt vor 1.0.0 (Issue 131). |
| T-20 | Hinweis | Zwei Stellen, deren Änderung kein Test bemerkt, vermutlich gleichwertiger Code. | Nachvollzogen und stehen gelassen: Was die eine Zeile abschneidet, lehnt der Ausdruck dahinter ohnehin ab, und ein Fehler der Gegenprobe lässt auch den Vergleich scheitern. Beide Zeilen bleiben als zweite Sicherung. |

### 7.4 Prüfungen nach den Korrekturen

Auf dem Stand, der gemergt wird, liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request des Pakets.

Gegenproben nach den Korrekturen, jede einzeln gegen die Unit-Tests und die Tests, die die Stelle halten sollen, auf MariaDB 10.11:

- **41 nach der ersten Einarbeitung:** die 13 Gegenproben des Prüfers, die kein Test bemerkt hatte, und 28 neue zu den Korrekturen (Eintrag zum Anlegen, Übersicht ohne Recht, Abgleich bei der Aktualisierung und nach jedem Schritt von WordPress, eigene Uploads, Siegel je Adresse, behaltene Eingabe ohne NUL, Bedingungen, Rückfragen). Im ersten Lauf waren 36 rot und 5 grün. Von den fünf sind drei gleichwertiger Code (T-09, T-20). Zwei waren Lücken in den Tests zu den eigenen Uploads (jedes Konto statt nur der Leitungsrollen; ein Verbot eines anderen Filters wird überstimmt); zu beiden gibt es jetzt einen Fall, und beide sind rot.
- **13 nach der Nachprüfung** zu den Änderungen aus Abschnitt 7.5: alle rot. Darunter sind die vier Gegenproben des zweiten Prüfers, die kein Test bemerkt hatte und die es nach den Änderungen noch gibt.

Vier Tests der Rechtematrix haben mit den Korrekturen eine andere Vorbereitung: Seit das Plugin auf jeden Schritt von WordPress antwortet, der eine Rolle gibt oder nimmt (T-03), lässt sich ein Konto mit Rolle und ohne Zuständigkeit nicht mehr über diese Schritte herstellen. Die Matrix schreibt solche Konten jetzt in den gespeicherten Eintrag selbst, wie es ein Import täte. Geprüft werden weiterhin beide Hälften getrennt. Eine Erwartung hat sich geändert: Eine Rolle des Plugins, die jemand einem Konto ohne Zuständigkeit einzeln gibt, das früher eine hatte, geht sofort wieder (ADR 322 Nummer 3).

### 7.5 Nachprüfung der Korrekturen

Wegen des hohen Befunds hat ein zweiter Prüfer (KI-Assistent in frischer Sitzung, ohne Kenntnis der Entstehung; er kannte die Befunde der ersten Prüfung und die Liste der behaupteten Korrekturen) den Stand mit den Korrekturen geprüft. Er hat die Korrekturen ganz gelesen, eigene Proben auf dem gestarteten Plugin ausgeführt, darunter Anfragen über echtes HTTP gegen das Menü von WordPress 7.2 und eine Aktualisierung vom Stand von `main` auf den Stand des Pakets, die ganze Integrationssuite auf MariaDB 10.11 laufen lassen und 24 eigene Gegenproben gemacht.

**Ergebnis: kein Befund „kritisch“ oder „hoch“.** Ein Befund „mittel“, sieben „niedrig“, sechs Hinweise. T-01 ist geschlossen: Über HTTP öffnet sich die Seite zum Anlegen einer Veranstaltung für Organisationsleitung und Veranstaltungsleitung der Organisation, für die neun anderen geprüften Konten bleibt es bei der Ablehnung. Die Korrekturen zu T-02, T-05, T-06, T-13, T-16, T-17 und T-18 halten; die zu T-03 und T-08, T-04, T-11 und T-12 halten mit den Einschränkungen U-01 bis U-05. Die neue Vorbereitung der Rechtematrix schwächt sie nicht: Ohne das Recht von WordPress und ohne die Zuständigkeit scheitern je 13 ihrer 16 Tests. Von seinen 24 Gegenproben waren 18 rot, fünf grün (U-08) und eine gleichwertig.

| Kennung | Schwere | Was der Prüfer fand | Nachgestellt | Umgang |
|---|---|---|---|---|
| U-01 | mittel | Die mit T-08 eingeführte Standardrolle konnte einem Konto mehr geben, als es hatte und als gewählt wurde: Steht die Standardrolle der Website nicht auf „Abonnent“, wurde aus einem Abonnenten, den ein Administrator auf eine Rolle des Plugins ohne Zuständigkeit setzt, ein Konto mit dieser Standardrolle. | ja | Behoben: Das Konto bekommt die Rollen zurück, die es vor dem Schritt hatte, und keine andere; die Standardrolle wird nicht mehr vergeben, und eine Rolle des Plugins kommt auf diesem Weg nie zurück. Ein Konto ohne Rolle hat danach weiter keine. Test mit drei Einstellungen der Standardrolle, darunter „Administrator“. ADR 322 Nummer 3. |
| U-02 | niedrig | Nach dem Anlegen eines Einwilligungstexts aus einem vorbereiteten Text fehlte die Meldung: Der Name des vorbereiteten Texts kam erst nach dem Siegeln an die Adresse. Neu durch die Korrektur zu T-12. | ja, über HTTP | Behoben: Der Name wird mit gesiegelt. Der Test öffnet jetzt die Adresse, auf die weitergeleitet wird. |
| U-03 | niedrig | Über die Benutzeradressen der REST-Schnittstelle von WordPress endete der Fall von T-08 weiter ohne jede Rolle. | ja | Behoben: Das Plugin merkt sich für die Dauer der Anfrage, was ein Konto hatte, dem alle Rollen genommen werden. Test über diese Adressen, auch für „keine Rolle“ als bewusste Wahl. Die drei Versionen von WordPress, gegen die die CI prüft, gehen hier denselben Weg (am Quelltext verglichen). |
| U-04 | niedrig | Die Antwort zu eigenen Uploads ersetzte die ganze Liste der verlangten Rechte: Eine zusätzliche Anforderung eines anderen Programms entfiel, und einem Konto, das eigene Dateien schon nach WordPress ändern darf, wurde es genommen, wenn der Rolle das Hochladerecht fehlte. | ja | Behoben: Das Hochladerecht steht nur für das Recht ein, Beiträge zu schreiben, und nur, wo es dem Konto fehlt. Tests für beide Fälle. |
| U-05 | niedrig | Eine Leitung kann eine eigene Datei jedem Beitrag zuordnen, auch dem Entwurf einer Veranstaltung der anderen Organisation. Nicht mehr, als WordPress einem Autor erlaubt; kein Lesen fremder Inhalte. | ja, über REST | Nicht geändert. Als Grenze in ADR 322 beschrieben, im Änderungsprotokoll genannt. Offener Punkt (7.6). |
| U-06 | niedrig | Der Satz im Änderungsprotokoll, ein Konto hinter den ersten 1.000 bekomme die Rolle beim nächsten Seitenaufruf, stimmte nicht. | ja | Satz berichtigt; ADR 322 Nummer 3 und die Kurzanleitung nennen die Grenze und den Weg (Zuständigkeit noch einmal vergeben). Offener Punkt (7.6). |
| U-07 | niedrig | „Eine von Hand vergebene Rolle bewirkt allein nichts“ stimmte für die beiden Leitungsrollen nicht: Menü, Mediathek, Hochladen, eigene Dateien ändern und löschen. | ja, über HTTP | Die drei Sätze berichtigt (Änderungsprotokoll, Kurzanleitung „Personen“, Entscheidungen); als Grenze in ADR 322. In der Berechtigungsprüfung des Plugins bewirkt die Rolle weiterhin nichts. |
| U-08 | niedrig | Fünf seiner Gegenproben blieben unbemerkt. | ja | Zu dreien gibt es jetzt einen Test (höherer gespeicherter Stand der Rechte, Rolle ohne Hochladerecht, NUL auf der Seite „Formulare“); zwei betrafen die Standardrolle, die es nicht mehr gibt. |
| U-09 | Hinweis | Der Stand der Rechte ist geschrieben, bevor das Nachholen läuft; ein abgebrochenes Nachholen wird nicht wiederholt. | ja | Als Grenze in ADR 322 Nummer 3. Offener Punkt (7.6). |
| U-10 | Hinweis | Nach Aus- und Einschalten des Plugins gleicht nichts ab. | ja | Als Grenze in ADR 322. |
| U-11 | Hinweis | Mit dem Recht an der eigenen Datei kommen deren Metadaten und fremde Kommentare an ihr dazu, wie bei einem Autor in WordPress. | ja | Als Grenze in ADR 322. |
| U-12 | Hinweis | Die Übersicht für Konten ohne Recht hatte einen leeren Seitentitel. | ja, über HTTP | Behoben: Der Titel des Fensters nennt „OrgaVela“. Test. |
| U-13 | Hinweis | Die frühere Adresse von „Anmeldung und Termine“ antwortet mit einem Fehler statt mit einer Weiterleitung. | ja, über HTTP | Die frühere Adresse gab es nur während der Entwicklung von 0.3.0, in keinem Release. Die Hinweise auf „alte Lesezeichen“ sind aus Änderungsprotokoll und Kurzanleitung entfernt; ADR 322 sagt es so. |
| U-14 | Hinweis | Ein Kommentar beschrieb die Zugriffsprüfung von WordPress kürzer, als sie ist. | gelesen | Kommentare berichtigt. |

Nicht geprüft hat der zweite Prüfer: WordPress 6.9 und 7.1.4, andere PHP-Versionen und Multisite; einen wirklichen Browser mit Editor, Medienfenster, Tastatur und Vorleseprogramm; die Aktualisierung mit einem Besucher als erster Anfrage und mit zwei gleichzeitigen Anfragen; die Dauer des Nachholens mit 1.000 vorhandenen Konten; fremde Plugins außer eigenen kleinen Filtern; die ganze Suite, HTTP und Gegenproben auf MySQL 8.0 (dort liefen seine Proben und die Tests zu Menü und Rollen); die Befunde T-06, T-10, T-14, T-15, T-19 und T-20 über das Genannte hinaus.

**Nicht erneut unabhängig geprüft** sind die Änderungen nach der Nachprüfung: die Rückgabe der früheren Rollen statt der Standardrolle, auch über die Benutzeradressen der REST-Schnittstelle, die engere Antwort zu eigenen Uploads, der mit gesiegelte Name des vorbereiteten Texts, der Titel der Übersicht und die neuen Tests. Sie sind getestet und mit 13 Gegenproben belegt. Ein Befund „hoch“ oder „kritisch“ war zu diesem Zeitpunkt nicht offen. Einen zweiten Blick bekommen sie mit der Zweitprüfung des ersten Pakets von 0.4.0.

### 7.6 Was für spätere Pakete bleibt

| Punkt | Woher | Gehört zu |
|---|---|---|
| Die Seiten im Browser, mit Tastatur und Vorleseprogramm; ein wirklicher Datei-Upload und der Editor; die Rückfragen mit Fokus und Ansage. | Prüfbericht, „Nicht geprüft“; T-16 | Abnahme von 0.3.0 auf der Testseite; 0.8-E |
| Die Aktualisierung einer bestehenden Website als Ganzes, mit Zuständigkeiten von vorher. | Prüfbericht, „Nicht geprüft“; T-02 | erstes Release von 0.3.0 auf der Testseite |
| Zwei gleichzeitige Vergaben an dasselbe Konto. | T-15 | 0.5-C |
| Die Rolle mit dem Hochladerecht bleibt, wenn das Plugin abgeschaltet ist und solange eine Veranstaltung im Papierkorb liegt. | T-10 | vor 1.0.0 |
| Mehr als 1.000 Konten mit einer Zuständigkeit bei der Aktualisierung; ein Nachholen, das mittendrin abbricht, wird nicht wiederholt. | T-02, U-06, U-09 | 0.8-B |
| Eine eigene Datei lässt sich jedem Beitrag zuordnen, auch dem einer anderen Organisation. | U-05, U-11 | vor 1.0.0, zusammen mit der Frage an den Betreiber zu eigenen Uploads |
| Eine Rolle des Plugins ohne Zuständigkeit zeigt das Menü und bringt bei den Leitungsrollen das Hochladerecht mit. | U-07 | vor 1.0.0 |
| Die Änderungen nach der Nachprüfung hat kein Unbeteiligter gesehen. | Abschnitt 7.5 | Zweitprüfung des ersten Pakets von 0.4.0 |
| WordPress 6.9 und 7.1.4 mit dem Menü von WordPress über echtes HTTP. Die CI lässt den Test mit dem Menü von WordPress auf beiden Versionen laufen. | Nachprüfung, „Nicht geprüft“ | CI; Abnahme auf der Testseite |
| Die drei Ränder der Zeichenregeln. | T-19 | vor 1.0.0 (Issue 131) |
| Multisite und Websites mit weiteren Plugins, die Rollen ändern. | Prüfbericht, „Nicht geprüft“ | nach 1.0.0 (D1-4) |

Erledigt sind mit diesem Paket aus den früheren Abschnitten: Leitungen laden Bilder hoch, und „Entfernen“ eines Termins fragt nach (Abschnitt 2.5, P-14 und P-17); die Zahlen über der Liste der Veranstaltungen zählen, was die Liste dem Konto zeigt (Abschnitt 2.5); eine Zuständigkeit mit späterem Beginn nennt ihren ersten Tag, und vor „Beenden“, „Entziehen“ und „Verknüpfung lösen“ steht eine Rückfrage (Abschnitt 4.6, R-13 erster Teil); der Hinweis auf die niedrigere Schutzstufe eines Feldes mit vorbereitetem Schlüssel (Abschnitt 5.5, R-07); die Meldung nach einem Schritt hängt nicht mehr allein an der Adresse (S-09); eine abgelehnte Eingabe bleibt auch auf den Seiten „Profilfelder“ und „Einwilligungstexte“ stehen (R-12); die Meldung zur zweiten Verwaltung erklärt, dass eine Vertretung zählt, bis sie entzogen ist (S-18); und die Korrekturen nach der Zweitprüfung von 0.3-F hat ein Unbeteiligter gesehen (Abschnitt 6.5). Als Grenze entschieden und in ADR 322 beschrieben sind N-07 und N-08 aus Abschnitt 4.6 und Q-15 aus Abschnitt 3.5.

### 7.7 Was das für die Stufe heißt

Paket 0.3-G hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald sein Pull Request gemergt ist: Der hohe Befund ist behoben und von einem Unbeteiligten nachgeprüft, und kein hoher oder kritischer Befund ist offen. „Auf der Testseite bestätigt“ ist es nicht; das kommt mit dem ersten Release von 0.3.0 auf der Testseite, das zugleich die erste wirkliche Aktualisierung einer Website mit dem Plugin ist.

Zwei Entscheidungen hat der Assistent im Rahmen der Freigabe getroffen und dem Betreiber in den [Entscheidungen](../ENTSCHEIDUNGEN.md) als Frage vorgelegt: Leitungen ändern und löschen die Dateien, die sie selbst hochgeladen haben (T-04), und was geschieht, wenn jemand Rollen in WordPress von Hand ändert (ADR 322 Nummer 3).

## Grenzen

Dieser Bericht fasst zusammen. Die Prüfer haben ausführlich berichtet (zu 0.3-A auf Englisch, zu 0.3-B bis 0.3-G auf Deutsch) und ihre Proben als Skripte hinterlassen; beides liegt nicht im Repository, weil es Pfade und Ausgaben der Arbeitsumgebung enthält. Was aus den Proben dauerhaft gebraucht wird, steht als Test in `tests/Unit/M3DomainTest.php`, `tests/Unit/EventDomainTest.php`, `tests/Integration/M3ProfileFormTest.php`, `tests/Integration/M3EventTest.php`, `tests/Integration/RemovalTest.php`, `tests/Integration/PermissionMatrixTest.php`, `tests/Unit/RestContractTest.php`, `tests/Integration/RestTest.php`, `tests/Integration/PeopleTest.php`, `tests/Integration/FieldsConsentsTest.php`, `tests/Integration/FormScreenTest.php`, `tests/Integration/MenuAndRolesTest.php` und `tests/Unit/PlainTextTest.php`.
