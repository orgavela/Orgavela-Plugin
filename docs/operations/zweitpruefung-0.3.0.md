# Zweitprüfung von 0.3.0

**Stand:** 15.12.2026. Dieser Bericht wächst mit jedem Paket der Version 0.3.0 „Einrichten“. Bisher geprüft: Paket 0.3-A (Profilfelder, Profilwerte, Bedingungen, Formulare, ADR 311 und 312).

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

## Grenzen

Dieser Bericht fasst zusammen. Der Prüfer hat auf Englisch berichtet und seine Proben als Skripte hinterlassen; beides liegt nicht im Repository, weil es Pfade und Ausgaben der Arbeitsumgebung enthält. Was aus den Proben dauerhaft gebraucht wird, steht als Test in `tests/Unit/M3DomainTest.php`, `tests/Integration/M3ProfileFormTest.php` und `tests/Integration/PermissionMatrixTest.php`.
