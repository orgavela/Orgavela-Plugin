# ADR 311 – Altersregeln lehnen im Zweifel ab

**Status:** Angenommen am 12. Oktober 2026 als technische Sicherheitskorrektur; mit Roadmap-Paket 0.3-A am 15. Dezember 2026 nach `main` übernommen und dabei in zwei Punkten geschärft (Abschnitt „Stand der Übernahme“). Eine Prüfung von Altersnachweisen ist das nicht.
**Datum dieser Fassung:** 15. Dezember 2026, nach der Zweitprüfung des Pakets ergänzt
**Scope:** Bedingungen in Formularen und später in Veranstaltungen, die das Alter einer Person abfragen (`age_lt_at`, `age_gte_at`). Das Datenmodell bleibt unverändert.
**Auslöser:** Prüfbericht zu P4 und Evaluation E4 (F3-03, F3-13, P4-F04, P4-F11), Roadmap K-15.

## Kontext

Eine Bedingung kann fragen, ob eine Person zu Beginn einer Veranstaltung ein bestimmtes Alter hat. Zwei Dinge machten solche Regeln unsicher:

- Ein Profilfeld darf in der Voreinstellung von der Person selbst geändert werden. Ein Geburtsdatum, das die Person oder ein Elternteil frei ändern kann, taugt nicht als Grundlage einer Altersgrenze.
- Fehlte das Geburtsdatum, ergab „jünger als 18“ den Wert „falsch“. Die Verneinung „nicht jünger als 18“ wurde damit „wahr“, und eine Person ohne Geburtsdatum galt als volljährig.

## Entscheidung

1. Die beiden Altersoperatoren lesen ausschließlich das Profilfeld mit dem Schlüssel `date_of_birth` und rechnen ausschließlich auf den Beginn der Veranstaltung (`event.start`). Ein anderes Feld, ein Feld der Anmeldung oder ein anderer Zeitpunkt wird schon beim Speichern der Bedingung abgelehnt.
2. Das Geburtsdatum, das eine Altersregel liest, darf weder die Person selbst noch eine Vertretung ändern. Eingetragen wird es von der Organisation. Die übliche Berechtigungsprüfung für Person und Feld gilt daneben unverändert.
3. Fehlt das Geburtsdatum, ist es leer, kein gültiges Datum oder liegt es nach dem Tag der Veranstaltung, ist das Ergebnis der Altersregel „unbekannt“. Unbekannt gibt nie Zugang, auch nicht unter einer Verneinung oder in einer „eines von“-Gruppe. Wie die Verknüpfungen mit „unbekannt“ rechnen, legt [ADR 312](adr-312-dreiwertige-bedingungen.md) fest.
4. Dieselbe Prüfung gilt überall, wo eine Altersregel ausgewertet wird: bei der Anmeldung und bei jeder späteren erneuten Prüfung, etwa wenn ein Platz von der Warteliste angeboten wird. Die Berechtigung, eine Person anzumelden, folgt nie aus den Daten der Anfrage, einer gemeinsam genutzten E-Mail-Adresse oder allein aus einer eingetragenen Beziehung.
5. Am Datenmodell, an den öffentlichen Kennungen und an gespeicherten Anmeldungen oder Einwilligungen ändert sich nichts. Eine vorhandene Altersregel, deren Geburtsdatum die Person selbst ändern kann, wird nicht mehr als erfüllt gewertet, bis das Feld geschützt ist.
6. Ohne Altersregel gibt es keine Altersgrenze. Das Plugin leitet aus dem Alter keine gesetzlichen Vorgaben ab.

## Grenzen

Ein Geburtsdatum, das nur die Organisation eintragen darf, ist kein geprüfter Altersnachweis. Diese Entscheidung verhindert, dass sich jemand selbst älter macht oder dass eine fehlende Angabe als erfüllte Bedingung zählt. Sie ersetzt keine Prüfung von Nachweisen und keinen gespeicherten Prüfstatus. Solche Funktionen (früher als P4-01 bis P4-04 geplant, ADR 313) gehören nach der Betreiberentscheidung D1-1 nicht zu 1.0.0.

## Stand der Übernahme nach `main` (Paket 0.3-A)

Umgesetzt und getestet sind die Teile, die ohne Anmeldungen auskommen:

- Nummer 1: Die Prüfung der Bedingung lehnt jede andere Quelle, jedes andere Feld und jeden anderen Zeitpunkt ab.
- Nummer 2: Ein Profilfeld `date_of_birth` lässt sich nur als Datum anlegen, das Person und Vertretung ausdrücklich nicht ändern dürfen (ADR 312 Nummer 4). Ein Formular mit Altersregel wird nur veröffentlicht, wenn die Organisation dieses Feld in genau dieser Form hat. Ein Feld, das an der Prüfung vorbei gespeichert oder nachträglich geöffnet wurde, trägt keine Altersregel.
- Nummer 3: Die Auswertung selbst liefert „unbekannt“ und gibt damit keinen Zugang.

Gegenüber der Fassung vom Oktober geschärft:

- **Zeitzone der Veranstaltung.** Das Alter wird am örtlichen Tag der Veranstaltung gezählt, nicht nach koordinierter Weltzeit. Wer am Veranstaltungstag 18 wird, ist an diesem Tag 18, auch wenn die Veranstaltung kurz nach Mitternacht beginnt. Dazu braucht die Auswertung den Beginn als festen Zeitpunkt und die Zeitzone der Veranstaltung als gültigen Namen (zum Beispiel `Europe/Berlin`). Fehlt eines von beiden oder ist es ungültig, ist das Ergebnis „unbekannt“. Angaben wie „morgen“ zählen nicht als Zeitpunkt (F3-03).
- **Prüfung beim Veröffentlichen.** Eine Bedingung, die ein Profilfeld liest, das die Organisation nicht hat, wird beim Veröffentlichen des Formulars abgelehnt. Das gilt für jede Bedingung auf das Profil, nicht nur für Altersregeln.

Nach der unabhängigen Zweitprüfung des Pakets geschärft (Bericht: [`docs/operations/zweitpruefung-0.3.0.md`](../operations/zweitpruefung-0.3.0.md), Befunde N-01, N-02 und N-11):

- **Auch eine eigene Zuständigkeit öffnet das Geburtsdatum nicht.** Nummer 2 galt zunächst nur für die Wege „selbst“ und „Vertretung“. Ein Konto, das zugleich Mitarbeiter der Organisation und die Person selbst ist, hätte das eigene Geburtsdatum über seine Zuständigkeit ändern können, ebenso ein Elternteil mit Zuständigkeit das Geburtsdatum des eigenen Kindes. Jetzt gilt allgemein: Was ein Feld für die Person und für eine Vertretung schließt, ändern beide auch über eine eigene Zuständigkeit nicht ([ADR 315](adr-315-rechte-und-zugangswege.md) Nummer 15). Das Geburtsdatum trägt in diesem Fall jemand anderes aus der Organisation ein.
- **Das Geburtsdatum muss möglich sein.** Als Wert von `date_of_birth` wird nur ein Datum gespeichert, das höchstens 150 Jahre zurückliegt und nicht in der Zukunft liegt (ein Tag Spielraum für die Zeitzonen). Eine Jahreszahl wie „0014“ statt „2014“ wird abgelehnt und macht niemanden mehr zu einem Erwachsenen. Für alle Datumsfelder gilt daneben: Daten vor dem Jahr 1000 werden nicht gespeichert.
- **Ein unmögliches Alter ist kein Nachweis.** Ergibt die Rechnung ein Alter über 150 Jahre, ist das Ergebnis der Altersregel „unbekannt“, auch wenn ein solcher Wert an der Prüfung vorbei in die Datenbank gelangt ist.
- **Beginn und Zeitzone werden wörtlich genommen.** Der Beginn darf höchstens 14 Stunden von der koordinierten Weltzeit abweichen; mehr gibt es auf der Erde nicht. Als Zeitzone gilt jeder Name, den der Server kennt, auch ein älterer wie `Europe/Kiev`. Ist eine der Angaben kein Text, ist das Ergebnis „unbekannt“ und kein Programmfehler.

Noch offen, weil es erst mit Anmeldungen entsteht (Version 0.4.0):

- Nummer 4: die Prüfung des tatsächlich gespeicherten Feldes und Wertes bei jeder Auswertung für eine Anmeldung und bei jeder erneuten Prüfung.

Nicht übernommen: die Operatoren `age_verified_*` des alten Entwicklungszweigs. Sie gehören zu ADR 313 und damit nicht zu 1.0.0.

## Kompatibilität

Eine Migration gibt es nicht. Auf `main` gab es vor diesem Paket weder Formulare noch Profilfelder; eine Website kann deshalb keine alten Altersregeln mitbringen.

## Umkehr

Die Entscheidung lässt sich mit einem weiteren ADR ändern. Eine Lockerung von Nummer 2 oder 3 wäre eine Änderung an den Regeln zu Einwilligung und Vertretung und braucht die Zustimmung des Betreibers (AGENTS.md, Schutzregel 5).
