# ADR 318 – REST-Schnittstelle: eine Stelle für alle Adressen, ein Fehlervertrag, strenge Anfragen

**Status:** Angenommen mit Roadmap-Paket 0.3-C. Die Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Freigabe getroffen (14. Dezember 2026: alle Stufen der Roadmap freigegeben). Keine davon ändert, was ein Mensch in der Verwaltung sieht oder darf. Jede lässt sich mit einem weiteren ADR ändern.
**Datum:** 15. Dezember 2026
**Scope:** M6-01 (REST-Grundgerüst und Fehlervertrag) nach dem REST-Vertrag der Spezifikation ([Phase 2](phase-2-v1-specification.md), Abschnitt „REST-Vertrag“). Das Datenmodell bleibt unverändert.
**Auslöser:** Evaluation E4: F6-05, F6-06, F6-12 ([Bericht M6](../evaluation/berichte/E4_M6.md), Befunde 5, 6 und 12) und F3-08.

## Kontext

Der frühere Stand hatte eine REST-Schnittstelle. Die Evaluation fand daran vier Fehler, die dieselbe Ursache haben: Jede Route entschied für sich.

- **F6-05 (mittel):** Eine verweigerte Berechtigung kam als 409 „Konflikt“ an. Die Oberfläche meldete dann „Datensatz wurde geändert“. Ein Test schrieb das sogar fest.
- **F6-06 (mittel):** Schreibende Routen prüften an der Route nur das Leserecht oder gar nichts. Die eigentliche Prüfung saß allein im Dienst. Was eine Route annimmt, stand nicht an der Route und war über `OPTIONS` nicht zu sehen.
- **F6-12 (niedrig):** Zwei Familien von Fehlercodes: Kaputtes JSON meldete WordPress mit `rest_invalid_json`, alles andere trug `uop_…`.
- **F3-08 (niedrig):** Fehlercodes waren ungenau. Ein Programm konnte einer Ablehnung nicht ansehen, was es anders machen muss.

Von diesem Stand ist nichts übernommen. Dieses Paket baut das Grundgerüst neu und stellt die ersten Adressen darauf: für das, was das Plugin seit 0.3-A und 0.3-B kann (Formulare, Einstellungen und Termine von Veranstaltungen).

## Entscheidung

### 1. Eine Stelle für alle Adressen

- Alle Adressen liegen unter `/wp-json/uop/v1/`.
- Eine Adresse wird beschrieben, nicht programmiert: Methode, Pfad, wer sie nutzen darf, was sie annimmt, und der Schritt, der einen Dienst aufruft (`Endpoint`). **Wer sie nutzen darf und ob eine Ablehnung verborgen wird, sind Pflichtangaben ohne Vorgabe.** Eine Adresse ohne Prüfung lässt sich nicht hinschreiben.
- Genau eine Klasse (`RestApi`) meldet Adressen bei WordPress an. Sie erledigt für jede Adresse dasselbe: Anmeldung prüfen, Recht prüfen, Anfrage streng lesen, Dienst aufrufen, Ergebnis oder Fehler in die Antwort übersetzen. Ein Test schlägt fehl, wenn irgendeine andere Datei des Plugins eine Route anmeldet.
- Der Schritt einer Adresse ruft einen Dienst der Anwendung auf. Er liest die Anfrage von WordPress nicht selbst, sondern bekommt, was die eine Stelle geprüft hat. An den Diensten vorbei schlägt er nur eines nach: zu welcher Organisation und zu welchem Beitrag eine Veranstaltung gehört. Die Dienste prüfen das Recht weiterhin selbst; die Prüfung an der Adresse kommt dazu, sie ersetzt nichts.

### 2. Wer anfragt, und wann

- Das handelnde Konto ist das Konto, das WordPress angemeldet hat. Wie sich jemand anmeldet, ist Sache von WordPress: im Browser mit Cookie und dem Nonce von WordPress, von außen mit einem Anwendungspasswort.
- **Keine Adresse nimmt ein Konto, eine Organisation oder eine Zeit aus der Anfrage.** Die Organisation ergibt sich aus dem, was adressiert wird (Veranstaltung) oder ist die Organisation der Website (Formulare; Entscheidung D1-2: eine Organisation je Installation). Die Zeit einer Änderung liest das Plugin von der Uhr des Servers. Ein Test verbietet Attribute mit solchen Namen.
- Wer nicht angemeldet ist, bekommt an jeder Adresse 401. Adressen für Besucher gibt es noch nicht; sie kommen mit der Anmeldung (Version 0.4.0) und brauchen dann eine eigene Entscheidung.

### 3. Das Recht wird an der Adresse geprüft (F6-06)

- Vor dem Schritt einer Adresse steht die Frage an die Berechtigungsprüfung des Plugins (ADR 315), und zwar die Frage nach dem Recht, das der Schritt braucht: Wer eine Veranstaltung nicht verwalten darf, erreicht weder das Lesen noch das Ändern ihrer Einstellungen.
- Eine Adresse, die eine bestimmte Sache nennt (eine Veranstaltung, einen Termin, ein Formular), ist **verborgen**: Wer sie nicht verwalten darf, bekommt 404, dieselbe Antwort wie für eine Sache, die es nicht gibt. Ein Test verlangt das für jede Adresse mit einem Teil im Pfad.
- Eine Adresse für eine Sammlung (die Liste der Formulare) antwortet mit 403. Dass es Formulare gibt, ist kein Geheimnis.
- Lässt die Adresse ein Konto ein und der Dienst verweigert danach ein engeres Recht, ist das 403. Beispiel: Wer nur für eine einzelne Veranstaltung zuständig ist, darf ihr Formular nicht wechseln (ADR 315, Nr. 14). **Eine verweigerte Berechtigung ist nie ein Konflikt (F6-05).**
- WordPress fragt die Prüfung je Anfrage mehrmals: einmal vor dem Schritt und danach einmal für jede Methode der Adresse, für die Liste der erlaubten Methoden, die es mitschickt. Bei den Einstellungen einer Veranstaltung (`GET` und `PATCH`) sind das drei Fragen. Die Prüfung ändert nichts; in der Zweitprüfung kostete ein abgelehntes `GET` 12 Abfragen der Datenbank, ein erfolgreiches `GET` der Einstellungen 20. **Die Antwort wird nicht gemerkt.** Eine gemerkte Antwort auf die Frage nach einem Recht kann veraltet sein, und der Preis hier ist klein.

### 4. Eine Anfrage wird streng gelesen (F6-06)

- Jede Adresse nennt, was sie annimmt: die Teile des Pfads, die erlaubten Angaben der Abfrage und die Attribute des JSON-Körpers, jeweils mit Typ und Beschreibung. WordPress zeigt das jedem, der die Adresse mit `OPTIONS` fragt. Die Beschreibungen sind englisch und werden nicht übersetzt; sie richten sich an Entwickler.
- **Der Körper ist ein JSON-Objekt mit genau den genannten Attributen.** Ein Attribut, das die Adresse nicht nennt, führt zur Ablehnung der ganzen Anfrage. Das Schema von WordPress allein ließe unbekannte Attribute durch.
- **Kein Wert wird in den erwarteten Typ umgedeutet.** WordPress liest `"3"` als Zahl und `"false"` als Wahrheitswert; hier ist eine Zahl eine Zahl. `null` ist nur erlaubt, wo die Adresse es nennt, und heißt dort „entfernen“.
- **Jede Angabe wird dort gelesen, wo sie hingehört.** WordPress mischt Körper, Abfrage und Pfad zu einer Liste, in der der Körper zuerst zählt. Das Plugin liest einen Teil des Pfads aus dem Pfad, eine Angabe der Abfrage aus der Abfrage und ein Attribut aus dem Körper. Ein Körper kann so keine andere Veranstaltung nennen als die Adresse, und wo eine Liste weitergeht (`after`), bestimmt allein die Abfrage.
- WordPress prüft davor jede Angabe, die wie ein beschriebenes Attribut heißt, gleich an welchem der drei Orte sie steht. Passt sie dort nicht zur Beschreibung, lehnt WordPress die Anfrage mit 400 ab, auch wenn das Plugin sie an diesem Ort gar nicht lesen würde. Eine Angabe der Abfrage, die die Adresse nicht beschreibt, wird übergangen.
- **Ein Muster gilt für den ganzen Text.** Eine öffentliche Kennung oder ein Schlüssel mit einem Zeilenumbruch am Ende ist 400. Die Musterprüfung von WordPress ließe ihn durch; das Plugin prüft selbst nach.
- Der Körper muss als JSON gesendet sein (`Content-Type: application/json`), ist höchstens 1 MiB groß und höchstens 64 Ebenen tief. Das ist eine Regel des Vertrags und kein Schutz: WordPress hat den ganzen Körper schon gelesen und zerlegt, bevor das Plugin gefragt wird, auch bei einem nicht angemeldeten Aufrufer. Zu große Anfragen abzuweisen ist Sache des Webservers.
- WordPress findet eine Adresse unabhängig von Groß- und Kleinschreibung. Das Plugin kennt jede Adresse nur in Kleinbuchstaben; jede andere Schreibung ist 404. Davor räumt WordPress den Pfad selbst auf: Es entschlüsselt Prozent-Zeichenfolgen und entfernt Schrägstriche am Ende. `/forms/` und `/%66orms` sind deshalb dieselbe Adresse wie `/forms`. Das ist bei jeder Adresse von WordPress so.
- Ein JSON-Körper, der kein Objekt ist (ein Text, eine Zahl, `null`), wird abgelehnt, bevor WordPress ihn liest. WordPress hielte ihn sonst für die Liste der Attribute und stolpert mit einer Warnung von PHP.
- **Die Methode kann WordPress umbenennen.** WordPress erlaubt jeder Anfrage, mit `_method` in der Abfrage oder der Kopfzeile `X-HTTP-Method-Override` eine andere Methode zu nennen; ein `GET` mit `_method=DELETE` wird als `DELETE` bedient. Das Plugin ändert daran nichts. Geprüft werden Anmeldung, Recht und Form immer für die Methode, die bedient wird, und eine Anfrage aus dem Browser braucht in jedem Fall den Nonce von WordPress.

**Reihenfolge.** WordPress prüft die Syntax des JSON und die angemeldeten Attribute, bevor es nach dem Recht fragt. Deshalb bekommt auch ein nicht angemeldeter Aufrufer für eine formal falsche Anfrage 400 statt 401. Er erfährt damit nichts, was `OPTIONS` nicht ohnehin zeigt. Die strenge Prüfung des Plugins (unbekannte Attribute, Typen) kommt nach der Prüfung des Rechts.

### 5. Ein Fehlervertrag (F6-05, F6-12, F3-08)

Jeder Fehler, den das Plugin an einer Adresse unter `/uop/v1` meldet, hat dieselbe Form: ob ihn ein Dienst bemerkt, die Adresse oder das ruhende Plugin. Fehler, die WordPress beim Zustellen einer Anfrage an eine solche Adresse bemerkt, bekommen dieselbe Form, mit den drei Ausnahmen am Ende dieses Abschnitts.

```json
{ "code": "uop_conflict", "message": "…", "data": { "status": 409, "reason": "stale_version" } }
```

| Status | Code | Bedeutung |
|---|---|---|
| 400 | `uop_invalid_request` | Die Anfrage hat nicht die Form, die die Adresse annimmt. |
| 401 | `uop_unauthenticated` | Nicht angemeldet. |
| 403 | `uop_forbidden` | Angemeldet, aber nicht berechtigt. |
| 404 | `uop_not_found` | Nichts unter dieser Adresse, oder für dieses Konto verborgen. |
| 409 | `uop_conflict` | Die Anfrage passt nicht zum Stand: veraltete Version, oder etwas hängt daran. |
| 422 | `uop_unprocessable` | Formal richtig, fachlich nicht möglich. |
| 429 | `uop_rate_limited` | Vorgesehen für Adressen für Besucher; noch nicht benutzt. |
| 500 | `uop_internal` | Unvorhergesehener Fehler. |
| 503 | `uop_unavailable` | Die Datenbank hat versagt, oder das Plugin ruht; später erneut versuchen. |

- `message` ist einer von neun festen Sätzen, übersetzt in die Sprache der Website. **Der Text einer Ablehnung aus dem Inneren des Plugins verlässt die Website nie**, auch nicht der einer Ausnahme.
- `data.reason` nennt, wo ein Aufrufer etwas tun kann, den Grund aus einer festen Liste, etwa `stale_version`, `timezone_has_dates`, `date_in_use`, `key_taken`, `time_not_in_timezone`, `draft_envelope`. Die Gründe sind für Programme gedacht und werden nicht übersetzt. Die vollständige Liste steht in `ErrorContract::REFUSALS`. Dazu gehören die Ablehnungen der Regeln, mit denen ein Dienst entscheidet: Ein Entwurf eines Formulars mit einer Auswahl ohne Optionen ist 422 mit `field_options`, eine Bedingung mit zu vielen Ebenen 422 mit `condition_too_complex`.
- `data.params` nennt bei 400 die betroffenen Attribute, aber nur solche, die die Adresse kennt. Namen, die der Aufrufer erfunden hat, werden nicht wiederholt.
- **Jede Ablehnung, die ein bedienter Dienst aussprechen kann, hat ihren Platz in der Liste.** Ein Test liest die Dienste und die Regeln, mit denen sie entscheiden, und schlägt fehl, wenn eine Ablehnung ohne Platz dazukommt, wenn die Liste eine nennt, die es nicht mehr gibt, wenn die Art des Fehlers nicht zur Ausnahme passt (ein Konflikt bleibt ein Konflikt) oder wenn eine bediente Datei mit Regeln einer Datei entscheidet, die der Test nicht liest.
- An einer Adresse kann dieselbe Ablehnung etwas anderes bedeuten: „Formular nicht verfügbar“ ist an der Adresse eines Formulars 404, beim Speichern der Einstellungen einer Veranstaltung 422 mit dem Grund `form_unavailable`, weil dort das Formular im Körper steht.
- Was niemand vorhergesehen hat, ist 500 ohne ein Wort dazu. Das Plugin schreibt dafür eine Zeile in das Fehlerprotokoll des Servers: die Klasse des Fehlers, Datei und Zeile, sonst nichts. Das ist die einzige Stelle, an der das Plugin dorthin schreibt.
- Fehler, die WordPress selbst an einer Adresse des Plugins bemerkt (kaputtes JSON, fehlendes Attribut, unbekannte Adresse, abgelaufener Nonce), bekommen auf dem Weg nach draußen den Code des Plugins. Ein abgelaufener Nonce ist 403 mit dem Grund `nonce`. Adressen anderer Plugins und von WordPress bleiben unberührt.
- **Das ruhende Plugin antwortet 503.** Solange das Plugin nicht gestartet ist (eine Migration steht aus, die Tabellen sind neuer als der Code, die Umgebung passt nicht), beantwortet es jede Anfrage unter `/uop/v1` mit 503 `uop_unavailable`, für jeden Aufrufer und ohne etwas zu lesen. So sieht es die Spezifikation für „migration/queue/system prerequisite unavailable“ vor. Ein Programm kann damit „später noch einmal“ von „falsche Adresse“ unterscheiden.

**Drei Ausnahmen.** Sie liegen bei WordPress und sind bewusst so gelassen:

1. Einen ungültigen Rückruf für JSONP (`_jsonp`) beantwortet WordPress mit `rest_callback_invalid`, bevor irgendein Plugin die Antwort sieht.
2. Die Adressen nehmen nicht an Sammelanfragen (`/batch/v1`) teil. WordPress lehnt jede Teilanfrage ab und führt sie nicht aus; die Ablehnung trägt den Code des Plugins mit dem Grund `batch`, die Hülle der Sammelantwort ist die von WordPress.
3. Ein Fehler, den ein anderes Plugin oder WordPress an einer Adresse des Plugins meldet und dessen Status der Vertrag nicht kennt (405, 413, 502 und andere), bleibt, wie er kam: Status, Code, Satz und Kopfzeilen. Der Vertrag gibt keinem Status eine andere Bedeutung. Hat der Status eine Bedeutung im Vertrag, bekommt der Fehler den Code des Plugins und den festen Satz.

### 6. Adressierung

- Eine Veranstaltung, ein Termin und ein Formular werden über ihre **öffentliche Kennung** adressiert, wie es die Spezifikation verlangt. Interne Nummern der Tabellen des Plugins stehen in keiner Adresse und in keiner Antwort.
- WordPress kennt eine Veranstaltung unter der Nummer ihres Beitrags. Die Adresse `/posts/{post}/event` nennt zu dieser Nummer die öffentliche Kennung der Veranstaltung, für Konten, die die Veranstaltung verwalten dürfen. Die Antwort auf die Einstellungen nennt umgekehrt die Nummer des Beitrags. **Das ist die eine Abweichung vom Satz der Spezifikation, nach dem nur öffentliche Kennungen adressieren.** Die Nummer eines Beitrags ist keine interne Nummer des Plugins, sondern die Kennung, unter der WordPress den Beitrag selbst öffentlich adressiert (`/wp/v2/uop_event/{id}`); ohne diese Brücke käme niemand vom Beitrag zur Veranstaltung.
- Eine Veranstaltung im Papierkorb und ein Beitrag ohne Einstellungen sind unter keiner Adresse zu finden, auch nicht für den Administrator. Das entspricht der Seite „Anmeldung und Termine“ (ADR 317).

### 7. Die ersten Adressen

| Methode | Adresse | Körper | Antwort |
|---|---|---|---|
| GET | `/posts/{post}/event` | – | Öffentliche Kennung der Veranstaltung dieses Beitrags |
| GET | `/events/{event}/settings` | – | Einstellungen, Zeiten in UTC und als Ortszeit mit Versatz |
| PATCH | `/events/{event}/settings` | `version` (Pflicht), `timezone`, `registration_open_at`, `registration_close_at`, `form` | Einstellungen danach |
| GET | `/events/{event}/occurrences` | – (`after` in der Abfrage) | Eine Seite Termine, höchstens 100, mit `next_cursor` |
| POST | `/events/{event}/occurrences` | `start`, `end` | 201, Kennung des Termins |
| PATCH | `/events/{event}/occurrences/{occurrence}` | `start`, `end` | Kennung, `changed` |
| DELETE | `/events/{event}/occurrences/{occurrence}` | – | Kennung, `removed` |
| GET | `/forms` | – (`after` in der Abfrage) | Eine Seite Formulare |
| POST | `/forms` | `key`, `title`, `context`, `draft` | 201, das Formular |
| GET | `/forms/{form}` | – | Formular mit Entwurf und veröffentlichter Version |
| PATCH | `/forms/{form}/draft` | `revision`, `draft` | Das Formular danach |
| POST | `/forms/{form}/publish` | `revision` | Das Formular danach |

- **Ändern heißt: nur das Genannte.** `PATCH` auf die Einstellungen ändert, was der Körper nennt; alles andere bleibt. Ein Anmeldezeitraum, der bleibt, ist danach derselbe Zeitpunkt, auch wenn die Zeitzone wechselt.
- **Schutz vor gleichzeitigem Überschreiben.** Einstellungen tragen eine Version, Entwürfe eine Revision. Wer ändert, nennt, was er zuletzt gelesen hat; passt es nicht mehr, ist das 409 mit `stale_version` oder `stale_revision`. Bei den Einstellungen wird das zuerst geprüft, vor allem, was den Inhalt betrifft: Wer von einem alten Stand ausgeht, soll erst neu lesen, denn jede andere Antwort könnte sich auf etwas beziehen, das es so nicht mehr gibt.
- **Eine Änderung, die nichts ändert, speichert nichts.** Ein `PATCH` auf die Einstellungen, das nur nennt, was schon gilt, antwortet mit den Einstellungen, wie sie sind. Die Version bleibt, und im Protokoll steht kein Eintrag. Das gilt auch für die Seite „Anmeldung und Termine“.
- Zeiten kommen und gehen als Ortszeit der Veranstaltung mit Versatz (`2027-05-01T08:00:00+02:00`), wie in ADR 317.
- Veranstaltungen anlegen, ihren Text ändern und sie auflisten bleibt Sache von WordPress (`/wp/v2/uop_event`), mit den Rechten aus ADR 317.

## Grenzen

- **Keine Wiederholungssicherheit über `command_id`.** Die Spezifikation sieht sie für `POST /forms` und `POST /forms/{form}/publish` vor. Das Schema hat dafür keine Tabelle, und dieses Paket ändert das Schema nicht. Erneutes Veröffentlichen ohne Änderung legt keine zweite Version an (0.3-A), und ein zweites Anlegen mit demselben Schlüssel ist 409. Ein zweimal gesendetes `POST` auf die Termine legt zwei Termine an. Die Lücke ist als offener Punkt vermerkt.
- **Kein Ratenlimit.** Der Code für 429 ist vergeben, aber keine Adresse begrenzt Anfragen. Alle Adressen verlangen ein angemeldetes Konto mit Rechten; das Limit gehört zu den Adressen für Besucher.
- **Solange das Plugin ruht**, zeigt WordPress die Adressen nicht in seiner Liste und beantwortet `OPTIONS` nicht mit ihrer Beschreibung. Jede Anfrage bekommt 503 (Abschnitt 5).
- **Termine tragen keine Version.** Die Spezifikation nennt für Änderungen „command/version“. Zwei Konten, die denselben Termin gleichzeitig verschieben, überschreiben einander ohne Meldung; der letzte gewinnt. Das Schema hat keine Spalte dafür, und dieses Paket ändert das Schema nicht. Offener Punkt.
- **Blättern durch Termine kann einen Termin auslassen.** Die Liste ist nach Beginn geordnet und geht nach dem Termin weiter, den `after` nennt. Wird genau dieser Termin zwischen zwei Seiten verschoben, fehlen die Termine zwischen seinem alten und seinem neuen Platz oder kommen doppelt. Wird er entfernt, ist die nächste Seite 422 mit dem Grund `cursor`, und der Aufrufer beginnt von vorn. Das liegt am Dienst aus 0.3-B. Offener Punkt.
- **201 ohne `Location`, und kein Lesen eines einzelnen Termins.** Die Antwort auf ein Anlegen nennt die Kennung; die Adresse dazu baut der Aufrufer selbst. Einen Termin kann man ändern und entfernen, lesen nur in der Liste.
- **Titel und Beschriftungen nehmen jeden Text an**, auch Steuerzeichen und Markup. Die Regeln dafür stammen aus 0.3-A und gelten für die Verwaltung genauso. Die Schnittstelle ist aber der erste Eingang von außen für diese Texte. Wer sie später ausgibt, muss sie für die Ausgabe schützen; ob Steuerzeichen schon bei der Eingabe abgelehnt werden, ist ein offener Punkt für das Paket, das die Formulare anzeigt.
- **Eine Liste verbotener Namen ist keine vollständige Sicherung.** Der Test verbietet Attribute, die wie ein Konto, eine Organisation oder eine Zeit heißen. Ein anders benanntes Attribut mit derselben Wirkung fände er nicht; dagegen steht die Zweitprüfung jedes Pakets.
- **Formulare nur der Organisation der Website.** Das Schema kennt mehrere Organisationen, die Schnittstelle erreicht die Formulare der einen (D1-2).
- **Die automatischen Tests laufen nicht über echtes HTTP.** Sie übergeben Anfragen dem Server von WordPress im selben Prozess und wenden die Filter für die fertige Antwort an, wie WordPress es beim Ausliefern tut. Cookie, Nonce und Anwendungspasswort prüft WordPress davor. Die Zweitprüfung hat einmal eine Runde über echtes HTTP gefahren, mit Anwendungspasswort und mit Cookie und Nonce ([Bericht](../operations/zweitpruefung-0.3.0.md)); auf der Testseite läuft dieser Teil mit der Abnahme von 0.3.0.
- **Die Liste der Adressen** unter `/wp-json/uop/v1` zeigt WordPress jedem, wie bei jedem Plugin mit REST-Adressen. Sie verrät, dass das Plugin installiert ist.
- Antworten tragen keine Verweise (`_links`) und keine eigenen Kopfzeilen. Für angemeldete Anfragen verbietet WordPress das Zwischenspeichern selbst.

## Folgen

- Eine neue Adresse entsteht, indem eine Klasse von Routen sie beschreibt. Rechteprüfung, strenges Lesen und Fehler bekommt sie ohne weiteres Zutun. Der Test der Rechtematrix schlägt fehl, solange niemand die neue Adresse als jede Art von Konto gefragt hat.
- Ein Dienst, der eine neue Ablehnung ausspricht, lässt den Test des Vertrags fehlschlagen, bis die Ablehnung ihren Platz hat.
- Spätere Pakete setzen ihre Adressen auf dieses Gerüst: die Anmeldung (ab 0.4.0) und die Listen für Personen und Anmeldungen (0.6-A). Die Verwaltung der Personen (0.3-D) arbeitet wie die Seite „Anmeldung und Termine“ mit einfachen Formularen und braucht keine Adresse; dasselbe gilt für den Formular-Editor (0.3-F, ADR 321), der zwei Gründe ergänzt hat: `draft_empty` und `condition_type`.
- Solange die Version mit 0 beginnt, kann sich die Schnittstelle ändern. Jede Änderung steht im Änderungsprotokoll.

## Was die Tests festhalten

- `tests/Unit/RestContractTest.php` (ohne WordPress): die neun Arten von Fehlern; die Einordnung jeder Ausnahme; jede Ablehnung der bedienten Dienste und der Regeln, mit denen sie entscheiden, hat ihren Platz; die Routen benutzen nur die bedienten Dienste und lesen die Anfrage nicht selbst; jede Adresse ist vollständig beschrieben; strenge Typen; die Übersetzung der Fehler von WordPress und welche unverändert bleiben.
- `tests/Integration/RestTest.php` (gestartetes Plugin, echte Rollen, zweite Organisation, echte Datenbank): jede Adresse mit jeder Methode als zwölf Arten von Konto, verglichen mit der Berechtigungsprüfung, und nach jeder Anfrage unveränderte Daten. Der Test hält dabei fest, ob die Prüfung an der Adresse selbst abgelehnt hat oder erst der Dienst dahinter: Eine Adresse ohne eigene Prüfung fällt auf, auch wenn der Dienst richtig ablehnt. Außerdem: jede Adresse hat ihre Prüfung und zeigt über `OPTIONS`, was sie annimmt; Anfragen in falscher Form; Ablehnungen der Dienste mit Status und Grund; unvorhergesehene Fehler; ein Recht, das zwischen der Prüfung an der Adresse und dem Schritt auf einer zweiten Datenbankverbindung entzogen wird; das ruhende Plugin; die Adressen im Erfolgsfall; deutsche Sätze.
- `tests/Integration/PermissionMatrixTest.php`: Der Wächter über neue Zugangswege kennt die eine Stelle, die Adressen anmeldet.
