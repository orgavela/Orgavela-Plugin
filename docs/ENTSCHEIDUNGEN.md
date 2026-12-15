# Entscheidungen des Betreibers

Diese Datei hält fest, was der Betreiber entschieden hat: Datum, ein bis zwei Sätze, und wo die Einzelheiten stehen. Neue Entscheidungen kommen oben in die Tabelle ihres Abschnitts. Eine Entscheidung wird nicht umgeschrieben; ändert der Betreiber sie, kommt ein neuer Eintrag dazu, der den alten nennt.

Die Datei ist öffentlich. Sie gibt Entscheidungen sinngemäß wieder und enthält keine Chatverläufe, Adressen oder Zugangsdaten.

## 1. Dauerhafte Regeln

| Datum | Regel | Einzelheiten |
|---|---|---|
| 14.12.2026 | **Testseite über den Connector.** `orgavela.com` ist eine Testseite. Ein Assistent darf sie über den vom Betreiber eingerichteten Connector lesen und zum Testen des Plugins benutzen. | [AGENTS.md](../AGENTS.md); [Bestandsaufnahme](evaluation/E6_TESTSEITE.md) |
| 15.12.2026 | **Releases und Testseite durch den Assistenten.** Der Assistent darf den Workflow „Release (Tag und GitHub-Release)“ selbst starten und das Paket eines GitHub-Release über den Connector auf der Testseite installieren und aktivieren. Es bleibt dabei: nur ein Paket aus einem Release, die Prüfsumme muss gleich sein, und jede Aktion wird festgehalten. Alles, was öffentlich hinausgeht (WordPress.org), braucht weiterhin die Zustimmung des Betreibers. | [AGENTS.md](../AGENTS.md), Abschnitt 4; [Abnahmebericht](operations/abnahme-0.2.0-testseite.md), Abschnitt 9 |
| 14.12.2026 | **Installation von Hand.** Das Plugin kommt als Paket eines GitHub-Release auf die Testseite; der Betreiber lädt es im Backend hoch (seit 15.12.2026 auch der Assistent über den Connector, siehe oben). Es gibt keinen Zugang per SSH oder SFTP mehr und keinen Workflow, der auf den Server zugreift. | [Installation von Hand](operations/installation-von-hand.md) |
| Stand 14.12.2026 | **Zusammenführen nur bei grüner CI.** Ein Pull Request wird erst gemergt, wenn alle Prüfungen auf dem neuesten Commit grün sind und es keinen Konflikt gibt. | [AGENTS.md](../AGENTS.md) |
| Stand 14.12.2026 | **Dependabot.** Pull Requests von Dependabot ohne Sprung auf eine neue Hauptversion und ohne Bezug zum Installationsweg dürfen bei grüner CI ohne Rückfrage gemergt werden. Alle anderen bekommt der Betreiber mit einer kurzen Einschätzung vorgelegt. | [AGENTS.md](../AGENTS.md) |
| 14.12.2026 | **Ziel.** Nahziel ist Version 1.0.0. Langfristig soll das Plugin im Plugin-Verzeichnis von WordPress.org stehen und Geld einbringen. Entscheidungen sollen dazu passen. | [Roadmap](ROADMAP.md), „Nach 1.0.0“ |
| 06.12.2026 | **Sicherungen nur über IONOS.** Dateien und Datenbank der Seite sichert ausschließlich der Hoster. Die eigene Sicherungs-Pipeline wird nicht weiterentwickelt und ist aus dem Repository entfernt. | [D2](evaluation/D2_UMSETZUNG.md); Roadmap 0.9-C |
| 04.11.2026 | **Kostenlose Werkzeuge.** Der Assistent darf selbstständig entwickeln und dafür kostenlose Werkzeuge und das kostenlose Kontingent von GitHub benutzen. Bezahlte Stufen, Abos, Guthaben und Testangebote mit späterer Zahlung bleiben ausgeschlossen. | [AGENTS.md](../AGENTS.md); früher nur im nicht gemergten Pull Request 35 |
| 12.10.2026 | **Schutzregeln.** Kein Zugriff auf Dreamloud. Keine Kosten und keine Verträge ohne gesonderte Zustimmung. Keine echten Daten von Teilnehmenden in Entwicklung und Test. Keine Geheimnisse im öffentlichen Repository. | [AGENTS.md](../AGENTS.md) |

## 2. Entscheidungspunkte der Evaluation

| Datum | Punkt | Entscheidung | Einzelheiten |
|---|---|---|---|
| 14.12.2026 | **Prüfpunkt „Testereignis“** | Der Prüfpunkt „ein Testereignis läuft durch die Warteschlange“ wandert von 0.2.0 zur Abnahme von 0.3.0, weil 0.2.0 von außen kein Ereignis auslösen kann. 0.2.0 braucht auf der Testseite damit keine weitere Prüfung. | [Abnahmebericht](operations/abnahme-0.2.0-testseite.md), Abschnitt 5; [Roadmap](ROADMAP.md), 0.2.0 und 0.3.0 |
| 14.12.2026 | **D3 – Roadmap** | Die Roadmap bis 1.0.0 ist ohne Änderungen freigegeben. Damit sind auch die Ablösung der bisherigen Planquellen, das neue Zählmodell und die Neufassung von `AGENTS.md` beschlossen, ebenso die beiden angepassten Freigabeprüfungen R09 und R13. Zu den Fragen U-1 bis U-4 und W-1 bis W-6 hat der Betreiber sich noch nicht geäußert (Abschnitt 3). | [Roadmap](ROADMAP.md) |
| 14.12.2026 | **D2 – Aufräumen und Integrationsweg** | Wie vorgeschlagen: Die alten Pull Requests werden nicht gemergt, brauchbarer Code wird versionsweise übertragen; die Aufräumliste wird umgesetzt. | [D2](evaluation/D2_UMSETZUNG.md) |
| 14.12.2026 | **D1-3, ergänzt** | Die Einreichung bei WordPress.org ist ein fester Schritt direkt nach 1.0.0. | [Roadmap](ROADMAP.md), „Nach 1.0.0“ |
| 14.12.2026 | **D1 – Umfang von 1.0.0** | Empfehlungen angenommen, mit einer Änderung bei D1-7. Im Einzelnen: | [E2](evaluation/E2_SCOPE.md), Abschnitt 5 |
| | D1-1 | Eltern melden ihre Kinder über das eigene Konto an; ein Verwalter richtet die Vertretung ein oder bestätigt sie. Kein Altersnachweis, keine Doppel-Einwilligung, kein Selbstbedienungs-Claim in 1.0.0. | |
| | D1-2 | Eine Organisation je Installation. | |
| | D1-3 | 1.0.0 wird als Paket über GitHub verteilt und nicht bei WordPress.org eingereicht; das Paket bleibt dafür geeignet. | |
| | D1-4 | Kein Multisite in 1.0.0. | |
| | D1-5 | Gastanmeldung je Veranstaltung einschaltbar, nur mit Bestätigung per E-Mail. | |
| | D1-6 | Oberfläche in Deutsch und Englisch; mitgelieferte Mailvorlagen zuerst nur in Deutsch. | |
| | D1-7 | Die Datenschutztexte schreibt der Assistent. Ob sie juristisch geprüft werden, entscheidet der Betreiber. | |
| 14.12.2026 | **Evaluation** | Der Plan für die vollständige Prüfung des Projekts ist freigegeben. | [Evaluationsplan](project/EVALUATION_PLAN_1.0.0.md) |

## 3. Offen

Was der Betreiber noch entscheiden muss. Bis dahin wird mit der Empfehlung aus der Roadmap geplant und das Ergebnis als Annahme gekennzeichnet.

| Frage | Kurz | Gebraucht vor | Einzelheiten |
|---|---|---|---|
| U-4 | Formular-Editor mit Ziehen und Ablegen? | 0.3.0 | Roadmap 8.2 |
| Eigene Angaben von Mitarbeitern | Seit Paket 0.3-A gilt: Was ein Profilfeld für die Person und ihre Vertretung schließt, ändert ein Mitarbeiter bei sich selbst und beim eigenen Kind auch über seine Zuständigkeit nicht; das macht ein zweiter Verwalter oder der Site Admin. Als Verschärfung ohne Rückfrage eingeführt. Passt das für kleine Vereine, oder soll es nur für das Geburtsdatum gelten? | 0.3-D (Personen verwalten) | [ADR 315](specification/adr-315-rechte-und-zugangswege.md) Nummer 15 |
| Schutzstufe „intern“ | Soll ein internes Profilfeld in der Voreinstellung für die Person unsichtbar und nicht änderbar sein? Heute gilt die allgemeine Voreinstellung „die Person darf sehen und ändern“. Empfehlung: ja, verbergen. | 0.3-E (Profilfelder verwalten) | [Zweitprüfung 0.3.0](operations/zweitpruefung-0.3.0.md), Abschnitt 1.5 |
| Veranstaltung mit Anmeldungen löschen | Seit Paket 0.3-B gilt: Sobald sich jemand angemeldet hat, lässt sich die Veranstaltung weder in den Papierkorb legen noch löschen, auch wenn alle Anmeldungen storniert sind. Die Roadmap verlangt das nur bei aktiven Anmeldungen. Als strengere Fassung ohne Rückfrage eingeführt. Soll das so bleiben, bis Aufbewahrung und Löschung geregelt sind (0.7.0)? Empfehlung: ja. | 0.4.0 | [ADR 317](specification/adr-317-veranstaltungen.md) Nummer 3 |
| „Öffentlich“ bei Veranstaltungen | Ob Besucher eine Veranstaltung sehen, entscheidet allein der Status des Beitrags in WordPress (veröffentlicht, privat, Entwurf). Eine eigene Einstellung „Sichtbarkeit“ gibt es nicht. Passt das, oder braucht es etwas wie „nur für angemeldete Mitglieder“? Empfehlung: so lassen. | 0.4.0 | ADR 317 Nummer 4 |
| Vollständige Entfernung und Veranstaltungen | Die vollständige Entfernung des Plugins löscht jetzt auch die Texte der Veranstaltungen, auch von Veranstaltungen mit Anmeldungen; Bilder bleiben in der Mediathek. Ohne vorbereitete Entfernung bleibt weiterhin alles erhalten. Als Folge aus ADR 316 ohne Rückfrage eingeführt. | vor der Einreichung bei WordPress.org | [ADR 316](specification/adr-316-sprache-deinstallation-hintergrundlaeufe.md), Nachtrag |
| Bilder für Veranstaltungen | Organisationsleitung und Veranstaltungsleitung können einer Veranstaltung kein Bild geben: Den Rollen fehlt das Recht von WordPress, Dateien hochzuladen (`upload_files`). Mit dem Recht sähen sie auch die übrige Mediathek der Website. Sollen beide Rollen es bekommen? Empfehlung: ja; ohne Bild ist eine Veranstaltungsseite für Besucher unvollständig, und die Mediathek einer Vereinswebsite ist in der Regel nicht vertraulich. | 0.3-G | [Zweitprüfung 0.3.0](operations/zweitpruefung-0.3.0.md), P-14 |
| Leitung einer einzelnen Veranstaltung | Wer nur für eine einzelne Veranstaltung zuständig ist, kann sie ändern und, solange sich niemand angemeldet hat, auch in den Papierkorb legen und löschen. Passt das, oder soll Löschen der Organisationsleitung vorbehalten sein? Empfehlung: so lassen. | 0.3-D | [ADR 315](specification/adr-315-rechte-und-zugangswege.md) Nummer 16 |
| Zahlen über der Liste der Veranstaltungen | Die Liste zeigt jedem Konto nur die Veranstaltungen, die es verwaltet, und die veröffentlichten. Die Zahlen darüber („Alle“, „Entwürfe“, „Privat“) zählt WordPress über alle Veranstaltungen; sie nennen keine Titel. Genügt das für die erste Version? Empfehlung: ja; eigene Zahlen kommen mit dem Menü in 0.3-G. | 0.3-G | ADR 317 Nummer 2 |
| W-1 | Wirkung des Widerrufs einer Pflichteinwilligung | 0.4.0 | Roadmap 8.3 |
| U-2 | Warteliste mit Angeboten und Fristen? | 0.5.0 | Roadmap 8.2 |
| U-1 | Export großer Datenmengen im Hintergrund? | 0.6.0 | Roadmap 8.2 |
| U-3, W-2, W-3 | Aufbewahrungsfristen, Umfang einer Löschung, juristische Prüfung der Texte | 0.7.0 | Roadmap 8.2 und 8.3 |
| W-4 | Wer prüft mit einem Screenreader? | 0.8.0 | Roadmap 8.3 |
| W-5 | Zehn Fragen zum tatsächlichen Einsatz | so früh wie möglich | [E2](evaluation/E2_SCOPE.md), Abschnitt 6 |
| W-6 | Erlösmodell | vor der Einreichung bei WordPress.org | Roadmap 8.3 |
| Adresse der Testseite | Die Seite meldet noch eine vorläufige Adresse des Hosters. | 0.4.0 | [E6](evaluation/E6_TESTSEITE.md), Abschnitt 5 |
| Testmail vom Einrichten | Bestätigung, dass sie nicht im Postfach ankam; Gegenprobe mit „Passwort vergessen?“ | 0.4.0 | [Abnahmebericht](operations/abnahme-0.2.0-testseite.md), Abschnitt 7 |
| Frühere Zugangsdaten zum Server | Environment `orgavela-ionos` samt Secrets unter Settings → Environments löschen; Passwort des Zugangs beim Hoster ändern | sofort | [Zweitprüfung](operations/zweitpruefung-0.2.0.md), ZR-03 |
| Alte Branches | 21 Branches neben `main`, zum Teil mit alten Workflows: löschen oder dem Assistenten das Löschen nach einem Archiv-Tag erlauben | Abnahme von 0.2.0 | Zweitprüfung, ZR-01 und ZR-07 |
| CircleCI | Anbindung des Repositorys an CircleCI lösen | Abnahme von 0.2.0 | Zweitprüfung, ZR-02 |
| Schutz der Versions-Tags | Regel einrichten: Tags `v*` nicht ändern und nicht löschen; „Immutable releases“ einschalten | nächstes Release | Zweitprüfung, ZR-04 |
| Zeitsteuerung beim Hoster | Zeitgeber, der `wp-cron.php` mindestens alle fünf Minuten aufruft | 0.4.0, spätestens 0.9-A | Zweitprüfung, ZR-05 |
| Umgebungstyp der Testseite | In der Konfiguration auf „staging“ setzen | 0.4.0 | Zweitprüfung, ZR-18 |
