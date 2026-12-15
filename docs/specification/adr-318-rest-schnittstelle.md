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
- WordPress fragt die Prüfung einer Adresse je Anfrage zweimal: einmal vor dem Schritt und einmal für die Liste der erlaubten Methoden, die es mitschickt. Die Prüfung ändert nichts und kostet wenige Abfragen.

### 4. Eine Anfrage wird streng gelesen (F6-06)

- Jede Adresse nennt, was sie annimmt: die Teile des Pfads, die erlaubten Angaben der Abfrage und die Attribute des JSON-Körpers, jeweils mit Typ und Beschreibung. WordPress zeigt das jedem, der die Adresse mit `OPTIONS` fragt. Die Beschreibungen sind englisch und werden nicht übersetzt; sie richten sich an Entwickler.
- **Der Körper ist ein JSON-Objekt mit genau den genannten Attributen.** Ein Attribut, das die Adresse nicht nennt, führt zur Ablehnung der ganzen Anfrage. Das Schema von WordPress allein ließe unbekannte Attribute durch.
- **Kein Wert wird in den erwarteten Typ umgedeutet.** WordPress liest `"3"` als Zahl und `"false"` als Wahrheitswert; hier ist eine Zahl eine Zahl. `null` ist nur erlaubt, wo die Adresse es nennt, und heißt dort „entfernen“.
- **Ein Teil des Pfads wird aus dem Pfad gelesen.** WordPress mischt Körper, Abfrage und Pfad zu einer Liste, in der der Körper zuerst zählt. Ein Körper kann so keine andere Veranstaltung nennen als die Adresse.
- Der Körper muss als JSON gesendet sein (`Content-Type: application/json`), ist höchstens 1 MiB groß und höchstens 64 Ebenen tief.
- WordPress findet eine Adresse unabhängig von Groß- und Kleinschreibung. Das Plugin kennt jede Adresse in genau einer Schreibweise; jede andere ist 404.
- Ein JSON-Körper, der kein Objekt ist (ein Text, eine Zahl, `null`), wird abgelehnt, bevor WordPress ihn liest. WordPress hielte ihn sonst für die Liste der Attribute und stolpert mit einer Warnung von PHP.

**Reihenfolge.** WordPress prüft die Syntax des JSON und die angemeldeten Attribute, bevor es nach dem Recht fragt. Deshalb bekommt auch ein nicht angemeldeter Aufrufer für eine formal falsche Anfrage 400 statt 401. Er erfährt damit nichts, was `OPTIONS` nicht ohnehin zeigt. Die strenge Prüfung des Plugins (unbekannte Attribute, Typen) kommt nach der Prüfung des Rechts.

### 5. Ein Fehlervertrag (F6-05, F6-12, F3-08)

Jeder Fehler unter `/uop/v1` hat dieselbe Form, wer ihn auch bemerkt: ein Dienst, die Adresse oder WordPress selbst.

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
| 503 | `uop_unavailable` | Die Datenbank hat versagt; später erneut versuchen. |

- `message` ist einer von neun festen Sätzen, übersetzt in die Sprache der Website. **Der Text einer Ablehnung aus dem Inneren des Plugins verlässt die Website nie**, auch nicht der einer Ausnahme.
- `data.reason` nennt, wo ein Aufrufer etwas tun kann, den Grund aus einer festen Liste, etwa `stale_version`, `timezone_has_dates`, `date_in_use`, `key_taken`, `time_not_in_timezone`, `draft_envelope`. Die Gründe sind für Programme gedacht und werden nicht übersetzt. Die vollständige Liste steht in `ErrorContract::REFUSALS`.
- `data.params` nennt bei 400 die betroffenen Attribute, aber nur solche, die die Adresse kennt. Namen, die der Aufrufer erfunden hat, werden nicht wiederholt.
- **Jede Ablehnung, die ein bedienter Dienst aussprechen kann, hat ihren Platz in der Liste.** Ein Test liest die Dienste und schlägt fehl, wenn eine Ablehnung ohne Platz dazukommt, wenn die Liste eine nennt, die es nicht mehr gibt, oder wenn die Art des Fehlers nicht zur Ausnahme passt (ein Konflikt bleibt ein Konflikt).
- An einer Adresse kann dieselbe Ablehnung etwas anderes bedeuten: „Formular nicht verfügbar“ ist an der Adresse eines Formulars 404, beim Speichern der Einstellungen einer Veranstaltung 422 mit dem Grund `form_unavailable`, weil dort das Formular im Körper steht.
- Was niemand vorhergesehen hat, ist 500 ohne ein Wort dazu. Das Plugin schreibt dafür eine Zeile in das Fehlerprotokoll des Servers: die Klasse des Fehlers, Datei und Zeile, sonst nichts. Das ist die einzige Stelle, an der das Plugin dorthin schreibt.
- Fehler, die WordPress selbst an einer Adresse des Plugins bemerkt (kaputtes JSON, fehlendes Attribut, unbekannte Adresse, abgelaufener Nonce), bekommen auf dem Weg nach draußen den Code des Plugins. Ein abgelaufener Nonce ist 403 mit dem Grund `nonce`. Adressen anderer Plugins und von WordPress bleiben unberührt.

### 6. Adressierung

- Eine Veranstaltung, ein Termin und ein Formular werden über ihre **öffentliche Kennung** adressiert, wie es die Spezifikation verlangt. Interne Nummern der Tabellen des Plugins stehen in keiner Adresse und in keiner Antwort.
- WordPress kennt eine Veranstaltung unter der Nummer ihres Beitrags. Die Adresse `/posts/{post}/event` nennt zu dieser Nummer die öffentliche Kennung der Veranstaltung, für Konten, die die Veranstaltung verwalten dürfen. Die Antwort auf die Einstellungen nennt umgekehrt die Nummer des Beitrags.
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
- **Schutz vor gleichzeitigem Überschreiben.** Einstellungen tragen eine Version, Entwürfe eine Revision. Wer ändert, nennt, was er zuletzt gelesen hat; passt es nicht mehr, ist das 409 mit `stale_version` oder `stale_revision`.
- Zeiten kommen und gehen als Ortszeit der Veranstaltung mit Versatz (`2027-05-01T08:00:00+02:00`), wie in ADR 317.
- Veranstaltungen anlegen, ihren Text ändern und sie auflisten bleibt Sache von WordPress (`/wp/v2/uop_event`), mit den Rechten aus ADR 317.

## Grenzen

- **Keine Wiederholungssicherheit über `command_id`.** Die Spezifikation sieht sie für `POST /forms` und `POST /forms/{form}/publish` vor. Das Schema hat dafür keine Tabelle, und dieses Paket ändert das Schema nicht. Erneutes Veröffentlichen ohne Änderung legt keine zweite Version an (0.3-A), und ein zweites Anlegen mit demselben Schlüssel ist 409. Ein zweimal gesendetes `POST` auf die Termine legt zwei Termine an. Die Lücke ist als offener Punkt vermerkt.
- **Kein Ratenlimit.** Der Code für 429 ist vergeben, aber keine Adresse begrenzt Anfragen. Alle Adressen verlangen ein angemeldetes Konto mit Rechten; das Limit gehört zu den Adressen für Besucher.
- **Solange das Plugin ruht** (Migration steht aus, Umgebung passt nicht), gibt es seine Adressen nicht. WordPress antwortet dann mit seinem eigenen 404.
- **Formulare nur der Organisation der Website.** Das Schema kennt mehrere Organisationen, die Schnittstelle erreicht die Formulare der einen (D1-2).
- **Keine Prüfung über echtes HTTP.** Die Tests übergeben Anfragen dem Server von WordPress im selben Prozess und wenden die Filter für die fertige Antwort an, wie WordPress es beim Ausliefern tut. Cookie, Nonce und Anwendungspasswort prüft WordPress davor; dieser Teil läuft erst auf der Testseite mit.
- **Die Liste der Adressen** unter `/wp-json/uop/v1` zeigt WordPress jedem, wie bei jedem Plugin mit REST-Adressen. Sie verrät, dass das Plugin installiert ist.
- Antworten tragen keine Verweise (`_links`) und keine eigenen Kopfzeilen. Für angemeldete Anfragen verbietet WordPress das Zwischenspeichern selbst.

## Folgen

- Eine neue Adresse entsteht, indem eine Klasse von Routen sie beschreibt. Rechteprüfung, strenges Lesen und Fehler bekommt sie ohne weiteres Zutun. Der Test der Rechtematrix schlägt fehl, solange niemand die neue Adresse als jede Art von Konto gefragt hat.
- Ein Dienst, der eine neue Ablehnung ausspricht, lässt den Test des Vertrags fehlschlagen, bis die Ablehnung ihren Platz hat.
- Die Pakete 0.3-D bis 0.3-F (Personen, Profilfelder, Einwilligungstexte) setzen ihre Adressen auf dieses Gerüst.
- Solange die Version mit 0 beginnt, kann sich die Schnittstelle ändern. Jede Änderung steht im Änderungsprotokoll.

## Was die Tests festhalten

- `tests/Unit/RestContractTest.php` (ohne WordPress): die neun Arten von Fehlern; die Einordnung jeder Ausnahme; jede Ablehnung der bedienten Dienste hat ihren Platz; die Routen benutzen nur die bedienten Dienste und lesen die Anfrage nicht selbst; jede Adresse ist vollständig beschrieben; strenge Typen; die Übersetzung der Fehler von WordPress.
- `tests/Integration/RestTest.php` (gestartetes Plugin, echte Rollen, zweite Organisation, echte Datenbank): jede Adresse mit jeder Methode als zwölf Arten von Konto, verglichen mit der Berechtigungsprüfung, und nach jeder Anfrage unveränderte Daten; jede Adresse hat ihre Prüfung und zeigt über `OPTIONS`, was sie annimmt; Anfragen in falscher Form; Ablehnungen der Dienste mit Status und Grund; unvorhergesehene Fehler; die Adressen im Erfolgsfall; deutsche Sätze.
- `tests/Integration/PermissionMatrixTest.php`: Der Wächter über neue Zugangswege kennt die eine Stelle, die Adressen anmeldet.
