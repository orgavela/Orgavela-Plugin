# Prüfung von 0.3.0 auf der Testseite

**Stand:** 23.12.2026 (Abschnitte 1 bis 8: 16.12.2026) · **Fassung:** UOP Core `0.3.0-alpha.1`, seit 23.12.2026 `0.3.0-alpha.2` (Abschnitt 10) · **Seite:** `orgavela.com` (Testseite, nur erfundene Daten)

Dieser Bericht hält fest, was beim ersten Release von 0.3.0 auf der Testseite getan und abgelesen wurde. Es war zugleich die erste Aktualisierung einer Website, auf der das Plugin schon lief. Eine Abnahme ist der Bericht nicht. Am 16.12.2026 hatte die Seiten der Verwaltung auf der Testseite noch niemand geöffnet (Abschnitt 6); der Gang vom 23.12.2026 steht in Abschnitt 9.

Alles Folgende hat der Assistent über den Connector „Orgavela WordPress“ ausgeführt, wie es die [Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 1, seit dem 15.12.2026 erlauben. Im Backend hat dabei niemand zugesehen. Zeiten sind UTC; mitteleuropäische Zeit ist eine Stunde später.

## 1. Ergebnis

| Was | Ergebnis |
|---|---|
| Release `v0.3.0-alpha.1` aus `main`, Paket vom Workflow gebaut | erfüllt |
| Prüfsumme des installierten Pakets gleich der des Release | erfüllt |
| Aktualisierung von `0.2.0-alpha.2` bei aktivem Plugin | erfüllt, ohne Fehlermeldung; Tabellen „aktuell“, Stand der Rechte von 2 auf 3 |
| REST-Schnittstelle: alle zwölf Adressen mit erfundenen Daten | erfüllt, als Administrator über den Connector (Abschnitt 4) |
| Ereignisse laufen durch die Warteschlange (Prüfpunkt, der von 0.2.0 hierher gewandert ist) | erfüllt, nach einem von Hand angestoßenen Lauf (Abschnitt 4) |
| Öffentliche Seite einer Veranstaltung; Entwurf für Besucher unsichtbar | erfüllt, über HTTP ohne Anmeldung |
| Seiten der Verwaltung, Rollen aus Zuständigkeiten, Hochladen | **nicht geprüft**: braucht eine Anmeldung im Browser (Abschnitt 6) |

Ein Befund der Schwere „niedrig“ (Abschnitt 5). Kein Befund „hoch“ oder „kritisch“.

## 2. Release

| Zeit | Schritt | Ergebnis |
|---|---|---|
| 02:04 | PR 134 (Paket 0.3-G) gemergt, `main` auf `37737dd` | – |
| 02:35 | CI auf `main` für `37737dd` abgelesen (Lauf 49698185145) | alle acht Datenbankzellen, Stilprüfung, Paketprobe und „CI-Ergebnis“ grün |
| 02:37 | PR 136 gemergt, `main` auf `1145b95`: nur der Abschnitt `0.3.0-alpha.1` im Änderungsprotokoll | CI auf dem Pull Request grün |
| 02:41 | CI auf `main` für `1145b95` abgelesen (Lauf 49703124697) | erfolgreich. Weil sich nur Dokumentation geändert hat, liefen Stilprüfung, Analyse und Unit-Tests, aber keine Datenbankzelle (Regel „Actions-Minuten sparsam“). Die Dateien des Pakets sind dieselben wie auf `37737dd`. |
| 02:41 | Workflow „Release (Tag und GitHub-Release)“ mit `0.3.0-alpha.1` auf `main` gestartet (Lauf 49703735793) | `check`, `package / build` und `publish` erfolgreich; Release um 02:42 veröffentlicht, als Vorabversion; Tag `v0.3.0-alpha.1` auf `1145b95` |
| 02:42 | Paket und Prüfsummendatei aus dem Release geladen, Prüfsumme selbst berechnet | gleich |

**Paket:** `uop-core-0.3.0-alpha.1.zip`, 543 851 Byte, SHA-256 `abdcc213d7e0b3e9d3a01253423c1f51307ceb7a67cc7e2be345513abd64cc7e`.

## 3. Aktualisierung

**Stand davor (02:25 und 02:42):** UOP Core `0.2.0-alpha.2` aktiv, Mail-Abfang aktiv. Website-Zustand: 18 gut, 4 Empfehlungen, 1 kritisch; der kritische Eintrag betraf die wartende Aktualisierung eines anderen Plugins, nicht UOP Core. Vermerke des Plugins: Datenbank 1, Daten 1, Rechte 2, Migration abgeschlossen. Drei Konten, alle Administratoren. Die Rolle der Organisationsleitung hatte kein Hochladerecht. Kein Fehlerprotokoll auf dem Server vorhanden. Veranstaltungen und Formulare: keine.

**Sicherung:** keine. Der Connector lehnt den Export der Datenbank ab, und einen anderen Weg zum Server gibt es nicht. Das Paket hat keine Migration: Unter `schema/` hat sich seit `v0.2.0-alpha.2` nichts geändert. Die Regel „vor einer Aktualisierung, die vorhandene Daten migriert: Sicherung und Rückspielprobe“ (VP3) greift deshalb hier nicht, und Inhalte des Plugins gab es auf der Seite noch nicht. Vor der ersten Aktualisierung mit Migration braucht es einen Weg zur Sicherung; das steht als offene Frage in den [Entscheidungen](../ENTSCHEIDUNGEN.md).

| Zeit | Schritt | Ergebnis |
|---|---|---|
| 02:42 | Paket über den Connector direkt aus dem Release installiert, die vorhandene Fassung ersetzt | „Plugin installed successfully“, Version `0.3.0-alpha.1`, weiter aktiv; die vom Server gemeldete Prüfsumme und Größe sind die des Release |
| 02:43 | Stand danach abgelesen | Website-Zustand 19 gut, 4 Empfehlungen, 0 kritisch; „Die Datenbanktabellen von UOP Core sind aktuell“; Vermerke: Datenbank 1, Daten 1, **Rechte 3**, Migration abgeschlossen; die Rollen der Organisationsleitung und der Veranstaltungsleitung haben jetzt das Hochladerecht (`upload_files`), sonst sind ihre Rechte unverändert |

Dass der Website-Zustand danach keinen kritischen Eintrag mehr zeigt, liegt nicht am Plugin: WordPress hat beim Installieren seine Liste wartender Aktualisierungen neu gelesen.

Zuständigkeiten gab es vor der Aktualisierung keine. Der Abgleich der Rollen mit Zuständigkeiten von vorher (ADR 322 Nummer 3, „Bestehende Websites“) hatte deshalb nichts zu tun und ist auf der Testseite nicht bestätigt.

## 4. Abläufe mit erfundenen Daten

Als Administrator über den Connector. Der Connector stellt Anfragen an die REST-Schnittstelle innerhalb der Website zu, nicht über das Netz; über echtes HTTP liefen nur die drei Aufrufe ohne Anmeldung am Ende der Tabelle.

| Schritt | Ergebnis |
|---|---|
| Liste der Adressen unter `/uop/v1` | zwölf Adressen, wie in [ADR 318](../specification/adr-318-rest-schnittstelle.md) Nummer 7 |
| Veranstaltung „Testfreizeit 2027 (erfunden)“ als Entwurf angelegt (über WordPress) | Die Veranstaltung hat sofort Einstellungen: Zeitzone `Europe/Berlin`, Version 1 |
| `GET /posts/{post}/event`, `GET …/settings` | öffentliche Kennung und Einstellungen |
| `PATCH …/settings`: Anmeldezeitraum 1.3.2027 bis 30.6.2027 | Version 2; Zeiten in UTC und als Ortszeit mit Versatz, Winter- und Sommerzeit richtig |
| `PATCH …/settings` mit der alten Version 1 | 409, „Die Anfrage passt nicht zum aktuellen Stand. Es wurde nichts geändert.“ |
| `PATCH …/settings` mit einem Attribut, das die Adresse nicht nennt | 400, „Die Anfrage hat nicht die Form, die diese Adresse annimmt.“ |
| `POST …/occurrences`: 17. bis 24.7.2027 | 201 |
| `POST …/occurrences` mit einer Zeit, die es nicht gibt (28.3.2027, 2:30 Uhr) | 422, „Der Inhalt der Anfrage ist so nicht möglich. Es wurde nichts geändert.“ |
| `PATCH …/occurrences/{occurrence}`, ein zweiter Termin angelegt und mit `DELETE` entfernt, `GET …/occurrences` | geändert, entfernt, ein Termin in der Liste |
| `POST /forms`: Formular mit einem Textfeld und einer Auswahl | 201, Entwurf mit Revision 1 |
| `POST /forms/{form}/publish` | veröffentlicht als Version 1 mit Prüfsumme |
| Noch einmal veröffentlichen ohne Änderung | keine zweite Version, dieselbe Prüfsumme |
| `PATCH /forms/{form}/draft` mit einem Feldtyp, den es nicht gibt | 422 |
| `PATCH /forms/{form}/draft` mit einem dritten Feld, `GET /forms/{form}`, `GET /forms` | Revision 2; die veröffentlichte Version 1 bleibt unverändert |
| `PATCH …/settings`: das Formular als Anmeldeformular der Veranstaltung | Version 3, die Einstellungen nennen das Formular |
| Website-Zustand nach diesen Schritten | „Ereignisse, die auf Zustellung warten: 6“ |
| Lauf der Warteschlange von Hand angestoßen (`action_scheduler_run_queue`) | ohne Fehler; danach „Die Hintergrund-Warteschlange von UOP Core arbeitet“, Website-Zustand 20 gut, 3 Empfehlungen, 0 kritisch |
| Erfundenes Konto angelegt (Adresse auf `@example.invalid`, Rolle „Abonnent“), über WordPress auf die Rolle der Organisationsleitung gesetzt | Die Rolle bleibt stehen: Das Konto hatte nie eine Zuständigkeit, und eine solche Rolle rührt das Plugin nicht an (ADR 322 Nummer 3). Danach wieder auf „Abonnent“ gesetzt. |
| Ohne Anmeldung über HTTP: `GET /wp-json/uop/v1/forms` | 401, „Diese Adresse erfordert eine Anmeldung.“ |
| Ohne Anmeldung über HTTP: Liste der Veranstaltungen von WordPress, solange die Veranstaltung ein Entwurf war | leer |
| Veranstaltung veröffentlicht; ohne Anmeldung über HTTP ihre Adresse `/event/<Name>/` geöffnet | Die Seite zeigt Titel und Text der Veranstaltung |

Die Liste des Mail-Abfangs enthält weiter nur die Testmail vom Einrichten. Beim Anlegen des erfundenen Kontos über den Connector ist keine Mail entstanden.

Der Lauf der Warteschlange musste von Hand angestoßen werden, weil der Hoster geplante Aufgaben noch nicht regelmäßig startet; der fällige Lauf war zu dem Zeitpunkt über eine Stunde überfällig. Das ist der bekannte Blocker aus dem [Status](../STATUS.md), kein neuer Befund.

## 5. Befund

| Nr. | Schwere | Befund | Umgang |
|---|---|---|---|
| TS-01 | niedrig | Nach der Aktualisierung steht der Vermerk zu den Adressregeln auf „unbekannt“ (`uop_rewrite_version` = `1:unknown`), obwohl die gespeicherten Adressregeln der Website die Veranstaltungen kennen und ihre Adresse ans Ziel führt. Ursache: Das Plugin lässt die Adressregeln erneuern und sieht sofort nach, ob sie die Veranstaltungen kennen. WordPress verschiebt die Erneuerung aber ans Ende des Starts, wenn sie davor verlangt wird (in 6.9, 7.1.4 und 7.2 am Quelltext nachgelesen). Das Plugin sieht also die alten Regeln und merkt sich „unbekannt“. Die Tests bemerken das nicht, weil in ihnen der Start von WordPress schon vorbei ist. | Die Adressen funktionieren. Was nicht mehr geschieht: Mit dem Vermerk „unbekannt“ prüft das Plugin die Regeln nie wieder; die in ADR 317 beschriebene spätere Reparatur in der Verwaltung bleibt aus, bis das Plugin aus- und wieder eingeschaltet wird. Korrektur mit der nächsten Änderung am Paket (`0.3.0-alpha.2`): erst nach dem Start nachsehen, und ein Test, der den Start nachstellt. [Issue 135](https://github.com/orgavela/Orgavela-Plugin/issues/135). |

## 6. Nicht geprüft

- **Die Seiten der Verwaltung:** das Menü „OrgaVela“ mit der Übersicht, „Veranstaltungen“ mit „Anmeldung und Termine“, „Personen“, „Profilfelder“, „Einwilligungstexte“ und „Formulare“. Dafür braucht es eine Anmeldung im Browser; der Connector öffnet keine Seiten der Verwaltung. Damit fehlen auf der Testseite auch: eine Zuständigkeit vergeben und die Rolle daraus, Kind und Vertretung, die Rückfragen, das Hochladen eines Bildes durch eine Leitung, die englische Oberfläche, Tastatur und Vorleseprogramm.
- **Die REST-Schnittstelle über das Netz** mit einem Anwendungspasswort und mit Konten, die keine Administratoren sind. Die Rechte an jeder Adresse prüft die CI mit der Rechtematrix.
- **Der Abgleich der Rollen bei der Aktualisierung** mit Zuständigkeiten von vorher (es gab keine).
- **Der Dialog des Backends beim Hochladen von Hand** und der Rückweg auf die ältere Fassung.
- **PHP-Fehler:** Die Seite schreibt kein Fehlerprotokoll. Aufgefallen ist kein Fehler; ausschließen lässt er sich so nicht.

## 7. Was auf der Testseite verändert wurde

- UOP Core `0.3.0-alpha.1` ist installiert und aktiv; der Mail-Abfang ist aktiv.
- Eine veröffentlichte Veranstaltung „Testfreizeit 2027 (erfunden)“ mit Anmeldezeitraum, einem Termin und dem Anmeldeformular.
- Ein veröffentlichtes Formular „Anmeldung Testfreizeit (erfunden)“ (Schlüssel `testseite_anmeldung`), Version 1, mit einem geänderten Entwurf (Revision 2).
- Ein erfundenes Konto `testleitung-erfunden` mit der Rolle „Abonnent“, ohne Person und ohne Zuständigkeit. Es ist für die Prüfung der Seite „Personen“ gedacht.
- Zwei Ereignisse (Termin geändert, Termin entfernt) warten in der Warteschlange auf den nächsten Lauf.
- Sonst nichts: keine Einstellungen der Website, keine anderen Plugins, keine weiteren Konten.

## 8. Was das für die Stufen heißt

- **0.2-F (Warteschlange):** auf der Testseite bestätigt. Sechs Ereignisse wurden in die Warteschlange gelegt und in einem Lauf zugestellt. Der regelmäßige Anstoß durch den Hoster fehlt weiter.
- **0.3-C (REST-Grundgerüst):** auf der Testseite bestätigt, mit der Einschränkung aus Abschnitt 6: als Administrator und innerhalb der Website.
- **0.3-A und 0.3-B:** Formulare, Einstellungen und Termine sind über die REST-Schnittstelle ausgeführt, die Adresse einer Veranstaltung über HTTP. Profilfelder, Profilwerte, Altersregeln und die Seite „Anmeldung und Termine“ nicht. Beide bleiben „gegengeprüft“.
- **0.3-D bis 0.3-G, 0.2-G:** auf der Testseite nicht ausgeführt, bleiben „gegengeprüft“. 0.2-H läuft in der CI, nicht auf der Testseite.

Für die Abnahme von 0.2.0 und 0.3.0 fehlt damit der Gang durch die Verwaltung im Browser, nach den [Kurzanleitungen](kurzanleitung-uebersicht.md).

## 9. Gang durch die Verwaltung am 23.12.2026

Der Betreiber hat sich in seinem Browser (Chrome) als Administrator angemeldet und den Gang freigegeben. Der Assistent hat die Seiten dort bedient, von 10:31 bis 10:46 UTC, mit `0.3.0-alpha.1`, in deutscher Oberfläche und nur mit erfundenen Angaben, nach den [Kurzanleitungen](kurzanleitung-uebersicht.md). Den Website-Zustand und die Rollen des erfundenen Kontos hat er danach über den Connector abgelesen.

| Seite | Was geschehen ist | Ergebnis |
|---|---|---|
| Übersicht | Menü mit allen Einträgen, Tabelle der Seiten, Reihenfolge für das erste Einrichten | wie beschrieben |
| Profilfelder | Eigenes Auswahlfeld angelegt; die vorbereiteten Felder für Geburtsdatum und Allergien übernommen; Auswahlmöglichkeiten ergänzt und umgestellt; archiviert und wiederhergestellt | wie beschrieben. Abgelehnt mit Meldung: ungültiger und doppelter Schlüssel, Auswahl ohne Möglichkeiten, eine Möglichkeit entfernen, das Geburtsdatum für Vertretungen zum Ändern öffnen |
| Einwilligungstexte | Vorbereiteten Text „Fotos und Videos“ übernommen, drei Versionen veröffentlicht, archiviert und wiederhergestellt | wie beschrieben. Abgelehnt: zu kurzer Text (er blieb stehen), derselbe Text noch einmal. Liste und Seite nennen das Formular, das noch eine ältere Version zeigt |
| Formulare | Formular mit fünf Feldern angelegt; Felder verschoben, entfernt, mit Bedingung auf eine Antwort und auf das Alter versehen; zwei Versionen veröffentlicht | wie beschrieben. Eine Ablehnung steht am Feld, das sie betrifft, und der Tastaturfokus liegt dort. Ein Feld, von dem andere abhängen, lässt sich nicht entfernen |
| Veranstaltungen, Anmeldung und Termine | Veranstaltung im Block-Editor als Entwurf geschrieben, von dort auf die Seite; Anmeldezeitraum, Formular und zwei Termine gespeichert, einer geändert, einer nach Rückfrage entfernt | wie beschrieben. Abgelehnt: Schluss vor Beginn, Ende vor Beginn, eine bei der Zeitumstellung übersprungene Uhrzeit. Mit Terminen ist die Zeitzone gesperrt |
| Personen | Zwei Personen angelegt; Konto verknüpft; Veranstaltungsleitung für eine Veranstaltung mit letztem Tag vergeben und wieder entzogen; Vertretung mit zwei Befugnissen eingerichtet, eine nach Rückfrage entzogen; Suche nach Namen | wie beschrieben. Mit der Zuständigkeit bekam das Konto die Rolle der Veranstaltungsleitung in WordPress, mit dem Entzug verlor es sie (über den Connector abgelesen). Abgelehnt: ungültige Adresse, unbekanntes Konto, „medizinisch“ für die Mitarbeit, Verknüpfung lösen, solange eine Zuständigkeit besteht |
| Website-Zustand danach | über den Connector | 20 gut, 3 Empfehlungen, 0 kritisch; keine der drei betrifft UOP Core |

### Befunde

Keiner der Schwere „hoch“ oder „kritisch“.

| Nr. | Schwere | Befund | Umgang |
|---|---|---|---|
| G-1 | mittel | „Anmeldung und Termine“ und „Personen“ verloren eine abgelehnte Eingabe; man musste alles noch einmal eintragen. Die Kurzanleitung verspricht das Gegenteil, und die anderen drei Seiten halten es ein | behoben in `0.3.0-alpha.2` ([ADR 322](../specification/adr-322-menue-rollen-und-rueckfragen.md) Nummer 5, Nachtrag) |
| G-2 | niedrig | Die Seite eines Formulars sagte nicht, dass der Entwurf Änderungen enthält, die noch nicht veröffentlicht sind | behoben in `0.3.0-alpha.2` |
| G-3 | niedrig | Das Kästchen im Editor bat auch nach dem Speichern darum, die Veranstaltung zuerst zu speichern. Der Block-Editor baut das Kästchen nach dem Speichern nicht neu auf | behoben in `0.3.0-alpha.2` mit einem Satz, der vorher und nachher stimmt |
| G-4 | niedrig | Lehnte der Browser einen Schlüssel ab, nannte er das erwartete Format nicht | behoben in `0.3.0-alpha.2` |
| G-5 | niedrig | Bei einem abgelehnten Feld eines Formulars stand ein rotes Ausrufezeichen an der falschen Stelle | behoben in `0.3.0-alpha.2` |
| G-6 | niedrig | In dem Satz, warum sich ein Feld nicht entfernen lässt, waren die Namen der abhängigen Felder nicht als Namen zu erkennen | behoben in `0.3.0-alpha.2` |
| G-7 | niedrig | Auf einem schmalen Bildschirm (375 Punkte) sind die Tabellen auf „Personen“, „Profilfelder“ und einem Formular breiter als der Bildschirm; die Seite lässt sich dann seitlich schieben. Alles bleibt bedienbar. Gefunden in der eigenen Installation (unten), nicht auf der Testseite | offen; gehört zur Prüfung der Bedienbarkeit in 0.8-E |

Zwei Fehler in den Anleitungen sind berichtigt: „Beenden“ und „Entziehen“ fragen nach (Personen), und die Übersicht ist seit 0.3.0 in einem Release.

Die Korrekturen hat am selben Tag eine zweite Stelle unabhängig gegengeprüft: kein Befund „hoch“ oder „kritisch“, zwei „mittel“, sechs „niedrig“. Behoben ist davon vor allem dies: Steht eine gewählte Veranstaltung oder Vertretung nicht mehr zur Wahl, wählt das Formular nach einer Ablehnung nicht mehr still den ersten Eintrag (das wäre „Ganze Organisation“ oder eine andere Person). Offen bleiben zwei kleine Punkte: „Personen“ entfernt aus einem Namen Teile in spitzen Klammern, statt ihn abzulehnen, und der Hinweis auf unveröffentlichte Änderungen vergleicht auch die Reihenfolge der Angaben, so wie das Veröffentlichen selbst.

### Ergänzend in einer eigenen Installation

Englische Oberfläche, schmales Fenster und Tastatur hat der Assistent am 23.12.2026 in einer eigenen, danach gelöschten Installation (WordPress 7.2, PHP 8.3, MariaDB 10.11) mit einem automatisch gesteuerten Browser geprüft, mit dem Stand von `0.3.0-alpha.2`: Auf keiner Seite des Plugins stand ein deutscher Text. Jedes Bedienelement ist mit der Tabulatortaste erreichbar und zeigt den Fokus. Bei 782 Punkten Breite passt jede Seite, bei 375 Punkten gilt G-7. Die Testseite blieb dafür auf Deutsch, weil die Konten der Administratoren nicht verändert werden.

### Weiter nicht geprüft

- Der Blick mit dem Konto einer Leitung oder des Lesezugriffs und das Hochladen eines Bildes durch eine Leitung, auf der Testseite. Das braucht dort eine Anmeldung mit diesem Konto. In einer eigenen Installation ist es durchgespielt (Abschnitt 11), und was welche Rolle sieht und darf, prüft die CI mit der Rechtematrix.
- Ein Vorleseprogramm (Checkliste in 0.8-E) und der Dialog des Backends beim Hochladen von Hand.

### Was dabei auf der Testseite dazugekommen ist

- Drei Profilfelder, ein Einwilligungstext mit drei Versionen, das Formular „Anmeldung Musikwochenende (erfunden)“ mit zwei Versionen.
- Die Veranstaltung „Musikwochenende 2027 (erfunden)“ als Entwurf, mit Anmeldezeitraum und einem Termin.
- Die Personen „Robin Beispiel (erfunden)“ und „Kim Beispiel (erfunden)“ mit einer Vertretung und einer Befugnis. Das Konto `testleitung-erfunden` ist mit Robin verknüpft und hat keine Zuständigkeit.

## 10. Release und Installation von `0.3.0-alpha.2` am 23.12.2026

| Zeit (UTC) | Schritt | Ergebnis |
|---|---|---|
| 11:25 | PR 141 bei grüner CI gemergt, `main` auf `5a33a74` | – |
| 11:51 | CI auf `main` für `5a33a74` abgelesen (Lauf 51320476234) | alle acht Datenbankzellen, Stilprüfung, Paketprobe und „CI-Ergebnis“ grün |
| 11:51 | Release-Workflow mit `0.3.0-alpha.2` auf `main` gestartet (Lauf 51325324398) | erfolgreich; Release um 11:52 als Vorabversion veröffentlicht, Tag `v0.3.0-alpha.2` auf `5a33a74` |
| 11:52 | Paket und Prüfsummendatei geladen, Prüfsumme selbst berechnet | gleich |
| 11:52 | Stand davor: `0.3.0-alpha.1` aktiv, Mail-Abfang aktiv, Vermerk zu den Adressregeln `1:unknown`; Website-Zustand 19 gut, 4 Empfehlungen, 0 kritisch | Die vierte Empfehlung war die verspätete Warteschlange (bekannter Blocker, der Hoster stößt Aufgaben unregelmäßig an) |
| 11:53 | Paket über den Connector direkt aus dem Release installiert, die vorhandene Fassung ersetzt | Version `0.3.0-alpha.2`, weiter aktiv; die vom Server gemeldete Prüfsumme und Größe sind die des Release |
| 11:53 | Vermerk zu den Adressregeln | `2`: Das Plugin hat nach der Erneuerung nachgesehen und die Veranstaltungen gefunden. **TS-01 ist auf der Testseite behoben** |
| 11:54 | Website-Zustand | 20 gut, 3 Empfehlungen, 0 kritisch; Tabellen „aktuell“, Warteschlange „arbeitet“ |

**Paket:** `uop-core-0.3.0-alpha.2.zip`, 547 314 Byte, SHA-256 `9bb7566ad5292ba9c25793cce258f7fb32df8ce80ce3c40a7b699168d04da94b`. Keine Migration, deshalb ohne Sicherung (Abschnitt 3).

Danach hat der Assistent die Korrekturen im Browser des Betreibers nachgesehen:

| Nr. | Abgelesen auf der Testseite |
|---|---|
| G-1 | „Anmeldung und Termine“: ein Anmeldeschluss vor der Öffnung und ein Termin, der vor seinem Beginn endet, werden abgelehnt; beide Eingaben stehen noch im Formular, gespeichert ist der alte Stand. „Personen“: ungültige Adresse und unbekanntes Konto abgelehnt, die Eingabe steht noch da, keine Person ist entstanden |
| G-2 | Das Formular mit geändertem Entwurf nennt die unveröffentlichten Änderungen; das ohne Änderung zeigt keine Zeile |
| G-3 | Das Kästchen einer neuen Veranstaltung sagt: „Speichere die Veranstaltung, bevor du diese Seite öffnest.“ |
| G-4 | Das Schlüsselfeld trägt das erwartete Format als Hinweis für die Meldung des Browsers |
| G-5 | Ein abgelehntes Feld hat den roten Rand und kein verrutschtes Ausrufezeichen |
| G-6 | Die Namen abhängiger Felder stehen in Anführungszeichen |

Der neue Verweis von einem Einwilligungstext auf ein Formular mit älterer Version war nicht zu sehen, weil das Formular dort aktuell ist. Gespeichert wurde bei diesem Durchgang nichts; WordPress hat beim Öffnen des Editors einen leeren automatischen Entwurf angelegt, den es selbst wieder entfernt.

## 11. Der Ablauf der Abnahme mit den Rollen des Plugins

Die [Roadmap](../ROADMAP.md) verlangt für 0.3.0, dass eine Organisationsleitung ohne Administratorrecht alles einrichtet und ein Lesezugriff sieht, aber nichts ändert. Auf der Testseite lief der Gang als Administrator (Abschnitt 9). Mit den Rollen selbst hat der Assistent den Ablauf am 23.12.2026 in einer eigenen, danach gelöschten Installation durchgespielt: das Paket dieses Release, WordPress 7.2, PHP 8.3, MariaDB 10.11, ein automatisch gesteuerter Browser, erfundene Konten mit eigener Anmeldung.

| Wer | Was | Ergebnis |
|---|---|---|
| Administrator | Zwei Personen angelegt, mit Konten verknüpft, Organisationsleitung (bis „medizinisch“) und Lesezugriff vergeben | Beide Konten bekamen die Rolle in WordPress von selbst |
| Organisationsleitung | Zwei Erwachsene und ein Kind angelegt, ein Konto verknüpft, die Vertretung für das Kind eingerichtet | erfüllt |
| Organisationsleitung | Profilfeld, Einwilligungstext mit erster Version, Formular mit einem Textfeld und dieser Einwilligung, veröffentlicht | erfüllt |
| Organisationsleitung | Veranstaltung im Block-Editor geschrieben, Anmeldezeitraum und Formular gespeichert, Termin hinzugefügt, ein Bild hochgeladen | erfüllt |
| Lesezugriff | Menü | nur „Übersicht“ und „Personen“ |
| Lesezugriff | Liste der Personen und die Seite des Kindes | sichtbar, ohne Formular und ohne Schaltfläche |
| Lesezugriff | „Formulare“, „Anmeldung und Termine“, „Einwilligungstexte“, „Profilfelder“ über die Adresse; ein selbst gebautes Formular ohne gültige Signatur | jeweils 403; der Name des Kindes blieb, wie er war |

## 12. Was das für die Stufen heißt (Stand 23.12.2026)

- **0.3-B, 0.3-D, 0.3-E, 0.3-F, 0.3-G und 0.2-G:** auf der Testseite bestätigt, als Administrator, mit den Rollen des Plugins nur in der eigenen Installation (Abschnitt 11).
- **0.3-A:** Formulare, Profilfelder, Bedingungen und eine Altersregel sind auf der Testseite angelegt. Profilwerte und das Auswerten einer Altersregel haben dort noch keinen Bedienweg; er kommt mit der Anmeldung (0.4.0). Bis dahin prüfen das die Tests der CI. Das Paket bleibt „gegengeprüft“.
- **0.2-A und 0.2-H** wirken im Repository und in der CI, nicht auf einer Website. Sie bleiben „gegengeprüft“; mehr ist für sie nicht vorgesehen.

Damit liegt für die Abnahme von 0.2.0 und 0.3.0 alles vor, was ohne den Betreiber geht. Offen ist seine Entscheidung, ob ihm der Nachweis aus Abschnitt 11 für die Rollen genügt oder ob der Ablauf auch auf der Testseite mit einem Konto der Organisationsleitung laufen soll.

## 13. Abnahme

Der Betreiber hat 0.2.0 und 0.3.0 am 23.12.2026 abgenommen. Der Nachweis aus Abschnitt 11 genügt ihm für die Rollen. Für 0.3-A holt die Prüfung von 0.4.0 nach, was heute noch keinen Bedienweg hat: Profilwerte eintragen und eine Altersregel im Formular auswerten.
