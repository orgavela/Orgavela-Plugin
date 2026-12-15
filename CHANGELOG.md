# Änderungsprotokoll

Alle nennenswerten Änderungen an UOP Core (OrgaVela) stehen in dieser Datei. Der Aufbau folgt [Keep a Changelog](https://keepachangelog.com/de/1.1.0/), die Versionsnummern folgen [Semantic Versioning](https://semver.org/lang/de/).

## Regeln

- Die Versionsnummer steht an genau einer Stelle, in `package.json`. `node bin/version.mjs --set <Version>` trägt sie in Plugin-Kopf, Konstante `UOP_CORE_VERSION`, `readme.txt` und `package-lock.json` ein; `node bin/version.mjs --check` läuft in der CI und schlägt fehl, wenn die Stellen voneinander abweichen.
- Erlaubte Formen: `X.Y.Z`, `X.Y.Z-alpha.N`, `X.Y.Z-beta.N`, `X.Y.Z-rc.N`.
- Eine Versionsnummer wird genau einmal veröffentlicht. Ein veröffentlichtes Paket wird nie ersetzt; eine Korrektur bekommt eine neue Nummer.
- Eine Veröffentlichung besteht aus dem Abschnitt in dieser Datei, dem Tag `v<Version>` und einem GitHub-Release mit ZIP-Datei und Prüfsumme. Das erledigt der Workflow [release.yml](.github/workflows/release.yml); er wird von Hand auf `main` gestartet und verweigert die Arbeit, wenn die CI für den Commit nicht grün ist, der Abschnitt fehlt oder das Tag schon existiert.
- Vor einer Veröffentlichung wird die Überschrift „Unveröffentlicht“ per Pull Request in `## [<Version>] – <Datum>` umbenannt und darüber ein neuer, leerer Abschnitt „Unveröffentlicht“ angelegt.
- Der Abschnitt einer Version wird zum Text des GitHub-Release. Verweise auf Dateien dieses Repositorys stehen deshalb als Pfad ab dem Hauptverzeichnis (`docs/...`); `node bin/version.mjs --notes` schlägt fehl, wenn eine verlinkte Datei fehlt, und der Workflow macht aus den Pfaden feste Adressen auf den veröffentlichten Commit.
- Nach einer Veröffentlichung erhöht die erste Änderung an einer Datei des Installationspakets die Versionsnummer. So trägt `main` nie die Nummer eines veröffentlichten Pakets mit anderem Inhalt.
- Ein Release hier ist ein nachvollziehbares Paket, keine Abnahme. Ob eine Version auf der Testseite geprüft oder fachlich abgenommen ist, steht im Status (`docs/STATUS.md`) und im Abnahmebericht der Version unter `docs/operations/`.

## [Unveröffentlicht]

Die ersten fünf Pakete der Version 0.3.0 „Einrichten“ (Roadmap-Pakete 0.3-A bis 0.3-E). Das Plugin kann jetzt Profilfelder, Profilwerte und Formulare speichern und prüfen; die Bedienoberfläche für Formulare folgt mit dem nächsten Paket. Veranstaltungen lassen sich in der Verwaltung anlegen und einrichten, ebenso Personen, Konten, Zuständigkeiten und Vertretungen, Profilfelder und Einwilligungstexte. Für Programme gibt es eine REST-Schnittstelle. Am Datenmodell ändert sich nichts, eine Migration gibt es nicht.

### Hinzugefügt

- Profilfelder: Eine Organisation legt eigene Felder in zehn Typen an, jeweils mit Schutzstufe, Zweck und der Angabe, ob die Person selbst und eine Vertretung das Feld sehen und ändern dürfen. Anlegen darf nur, wer die Organisation verwaltet.
- Profilwerte: Werte werden nach ihrem Typ gespeichert und geprüft. „Nichts eingetragen“, ein leerer Text und „nein“ bleiben drei verschiedene Dinge. Wer ein Feld ändern und sehen darf, entscheidet die Berechtigungsprüfung je Feld; das Protokoll nennt das geänderte Feld, nie den Wert.
- Formulare: Entwurf mit Schutz vor gleichzeitigem Überschreiben, Veröffentlichen als unveränderliche Version mit Prüfsumme. Ein veröffentlichtes Formular nennt für jede Einwilligung die genaue Fassung des Einwilligungstexts. Erneutes Veröffentlichen ohne Änderung legt keine weitere Version an.
- Bedingungen: Ein Feld eines Formulars kann davon abhängen, was in anderen Feldern oder im Profil steht, auch vom Alter zu Beginn der Veranstaltung.
- Für Erweiterungen: Über den vorhandenen Hook `uop_domain_event` kommen fünf neue Ereignisse an: `form.created`, `form.draft_saved`, `form.published`, `profile.field_created` und `profile.value_changed`. Sie tragen nur eine öffentliche Kennung, nie einen Wert.
- Veranstaltungen (ADR 317, `docs/specification/adr-317-veranstaltungen.md`): ein eigener Menüpunkt „Veranstaltungen“. Titel, Text und Bild einer Veranstaltung werden mit dem Editor von WordPress bearbeitet; ihre Adresse ist `/event/<Name>/`. Ein Bild hochladen kann nur ein Konto, das in WordPress Dateien hochladen darf.
- Seite „Anmeldung und Termine“ unter „Veranstaltungen“: Zeitzone, Anmeldezeitraum und Anmeldeformular einer Veranstaltung festlegen, Termine hinzufügen, ändern und entfernen. Zeiten werden in der Zeitzone der Veranstaltung eingegeben und angezeigt. Die Seite kommt ohne Skripte aus und ist mit der Tastatur bedienbar. Anmelden kann man sich noch nicht; das folgt mit Version 0.4.0. Anleitung: `docs/operations/kurzanleitung-veranstaltungen.md`.
- Für Erweiterungen: fünf weitere Ereignisse über `uop_domain_event`: `event.configured`, `event.settings_saved`, `event.occurrence_created`, `event.occurrence_rescheduled` und `event.occurrence_removed`.
- REST-Schnittstelle unter `/wp-json/uop/v1/` (ADR 318, `docs/specification/adr-318-rest-schnittstelle.md`): Einstellungen und Termine einer Veranstaltung lesen und ändern, Formulare auflisten, anlegen, ihren Entwurf speichern und veröffentlichen. Jede Adresse verlangt ein angemeldetes Konto mit dem passenden Recht; Adressen für Besucher gibt es noch nicht. Was eine Adresse annimmt, zeigt WordPress auf eine Anfrage mit `OPTIONS`. Solange die Version mit 0 beginnt, kann sich die Schnittstelle ändern.
- Fehler der Schnittstelle haben eine Form: ein Code des Plugins (`uop_…`), ein fester Satz in der Sprache der Website und, wo ein Programm etwas tun kann, ein Grund aus einer festen Liste, etwa `stale_version`. Das gilt auch für Fehler, die WordPress selbst an einer Adresse des Plugins bemerkt. Ausnahmen nennt ADR 318, Abschnitt 5: ein ungültiger JSONP-Rückruf, die Hülle einer Sammelanfrage und Fehler anderer Plugins mit einem Status, den der Vertrag nicht kennt.
- Solange das Plugin ruht (eine Migration steht aus, oder die Umgebung passt nicht), beantwortet es jede Anfrage an seine REST-Adressen mit 503 `uop_unavailable`. Ein Programm kann so „später noch einmal“ von „falsche Adresse“ unterscheiden.
- Personen (ADR 319, `docs/specification/adr-319-verwaltung-von-personen.md`): ein eigener Menüpunkt „Personen“. Personen anlegen, Name und Kontaktadresse ändern, eine Person mit einem WordPress-Konto verknüpfen und die Verknüpfung lösen. Die Liste lässt sich nach Namen durchsuchen. Die Seite kommt ohne Skripte aus und ist mit der Tastatur bedienbar. Anleitung: `docs/operations/kurzanleitung-personen.md`.
- Zuständigkeiten: Auf der Seite einer Person bekommt ihr Konto eine Rolle des Plugins, für die ganze Organisation oder für eine einzelne Veranstaltung, mit höchster Schutzstufe und wahlweise einem letzten Tag. Damit arbeitet eine Organisationsleitung mit dem Plugin, ohne Administrator der Website zu sein. Das Konto braucht zusätzlich die gleichnamige Rolle in WordPress; die Seite zeigt, ob sie fehlt.
- Kind und Vertretung: Ein Kind wird als Person ohne Konto angelegt. „Vertretung einrichten“ hält in einem Schritt die Beziehung fest und erteilt dem Konto des Elternteils, was es für das Kind tun darf. Beziehungen lassen sich beenden, einzelne Befugnisse entziehen.
- Für Erweiterungen: ein weiteres Ereignis über `uop_domain_event`: `person.updated`. `person.account_unlinked` kommt jetzt auch, wenn ein Verwalter eine Verknüpfung löst.
- Seite „Profilfelder“ (ADR 320, `docs/specification/adr-320-profilfelder-und-einwilligungstexte.md`): Die Organisationsleitung legt fest, wonach die Organisation fragt, ändert Bezeichnung, Schutzstufe, Zweck und Auswahlmöglichkeiten eines Feldes, archiviert es und holt es zurück. Schlüssel und Typ eines Feldes bleiben, eine Auswahlmöglichkeit wird nicht entfernt, gelöscht wird nichts. Anleitung: `docs/operations/kurzanleitung-profilfelder-einwilligungen.md`.
- Seite „Einwilligungstexte“ (E4: M5-01): Einwilligungstexte anlegen und als Versionen veröffentlichen. Eine veröffentlichte Version wird nie geändert und nie gelöscht; zu jeder stehen Datum, der Benutzername des Kontos und ein Fingerabdruck des Wortlauts da. Der Wortlaut ist reiner Text mit Absätzen, mindestens 20 Zeichen und höchstens 100.000 Bytes.
- Hinweis auf veröffentlichte Formulare, die noch eine ältere Version eines Einwilligungstextes zeigen (E4: F5-12): in der Liste als Zahl, auf der Seite des Textes mit Namen. Angesehen werden die 200 zuletzt veröffentlichten Formulare; gibt es mehr, sagt die Seite das.
- Vorbereitete Auswahl: 13 häufige Profilfelder (darunter Geburtsdatum, Notfallkontakt, Allergien, Medikamente, Krankenkasse, Ausweisnummer) und 5 Einwilligungstexte (Fotos, Gesundheitsangaben, Behandlung im Notfall, Schwimmen, Kleingruppen), auf Deutsch und Englisch. Ein vorbereiteter Eintrag füllt nur das Formular; gespeichert wird, was jemand prüft und speichert. Die Texte sind ein Ausgangspunkt und keine Rechtsberatung. Der Text zu Gesundheitsangaben sagt, dass die Angaben im Profil der Person gespeichert bleiben, bis sie geändert oder gelöscht werden.
- Beide Seiten zeigen Gespeichertes Zeichen für Zeichen, auch Folgen wie `&amp;`, lesen Meldungen vor (eine Ablehnung sofort) und sagen nach einer abgelehnten Eingabe, dass sie nicht behalten wurde.
- Für Erweiterungen: acht weitere Ereignisse über `uop_domain_event`: `profile.field_changed`, `profile.field_archived`, `profile.field_restored`, `consent.definition_created`, `consent.definition_renamed`, `consent.version_published`, `consent.definition_archived` und `consent.definition_restored`.

### Geändert

- Ändern zwei Konten dasselbe im selben Augenblick, bricht MariaDB ab Version 11.8 die Transaktion des zweiten ab und verlangt einen neuen Anlauf (Fehler 1020). Das Plugin macht diesen Anlauf jetzt von selbst, wie schon bei einer Verklemmung; das zweite Konto bekommt dann die Meldung, dass inzwischen jemand anderes gespeichert hat, statt „Speichern fehlgeschlagen“.
- Einstellungen einer Veranstaltung speichern: Eine veraltete Version wird zuerst gemeldet, vor jeder anderen Ablehnung. Speichern ohne Änderung legt keine neue Version an und schreibt keinen Eintrag ins Protokoll; das gilt für die Seite „Anmeldung und Termine“ wie für die REST-Schnittstelle.
- Die vollständige Entfernung des Plugins löscht jetzt auch die Veranstaltungen mit ihren Texten und früheren Fassungen, auch solche mit Anmeldungen; der Hinweis vor der Bestätigung nennt sie. Hochgeladene Bilder bleiben in der Mediathek. Löschen ohne vorbereitete Entfernung behält weiterhin alles (ADR 316, Nachtrag).
- Ein neues Profilfeld der Schutzstufe „intern“ ist in der Voreinstellung für die Person weder sichtbar noch änderbar (Entscheidung des Betreibers vom 15.12.2026). Bisher war es offen, wenn die Festlegung nichts dazu sagte. Felder, die es gibt, bleiben, wie sie sind.
- Beim Ausschalten des Plugins werden die gespeicherten Adressregeln der Website gelöscht; WordPress baut sie beim nächsten Aufruf neu. Nach dem Einschalten führen die Adressen der Veranstaltungen wieder ans Ziel, ohne dass jemand die Permalinks neu speichern muss.

### Sicherheit

- REST-Schnittstelle (E4: F6-05, F6-06, F6-12): Das Recht wird an jeder Adresse geprüft, bevor etwas geschieht, für das Lesen wie für das Ändern. Wer eine Veranstaltung oder ein Formular nicht verwalten darf, bekommt dieselbe Antwort wie für etwas, das es nicht gibt. Eine Anfrage wird streng gelesen: Ein Attribut, das die Adresse nicht nennt, führt zur Ablehnung, und kein Wert wird umgedeutet. Konto, Organisation und Zeit kommen nie aus der Anfrage. Der Text eines inneren Fehlers verlässt die Website nicht; ein unvorhergesehener Fehler hinterlässt eine Zeile im Fehlerprotokoll des Servers mit Klasse, Datei und Zeile. Eine Kennung oder ein Schlüssel mit einem Zeilenumbruch am Ende wird abgelehnt; die Musterprüfung von WordPress allein ließe ihn durch.
- Veranstaltungen haben eigene Rechte (E4: F3-01, Z4-01): Wer eine Veranstaltung ändern, veröffentlichen oder löschen darf und wer eine nicht veröffentlichte sieht, entscheidet die Berechtigungsprüfung des Plugins für genau diese Veranstaltung, auch im Editor und über die REST-Schnittstelle von WordPress. Redakteure und Autoren der Website ohne Recht des Plugins erreichen keine Veranstaltung, auch keine, die sie selbst angelegt haben. Organisationsleitung und Veranstaltungsleitung arbeiten mit Veranstaltungen, ohne Administrator der Website zu sein.
- Eine Veranstaltung, die nicht veröffentlicht ist, erscheint in Listen, in der Suche, in Feeds und in der REST-Schnittstelle von WordPress nur für Konten, die sie verwalten dürfen; auch die Zahl der Treffer verrät sie nicht. Die Zahlen über der Liste der Verwaltung zählen weiterhin alle Veranstaltungen.
- Eine Veranstaltung, für die sich jemand angemeldet hat, wird weder in den Papierkorb gelegt noch gelöscht, auch nicht über den Status „Papierkorb“ beim Speichern; ein Termin, den eine Anmeldung nennt, lässt sich nicht entfernen.
- Wird eine Veranstaltung endgültig gelöscht, enden die Zuständigkeiten und Vertretungen, die für genau sie erteilt waren.
- Ob eine Veranstaltung öffentlich ist, entscheidet allein der Status des Beitrags in WordPress (E4: F3-11). Eine zweite Angabe dazu wertet das Plugin nicht mehr aus.
- Zeiten, die es in der Zeitzone der Veranstaltung nicht gibt (übersprungene Stunde, 31. Februar), werden abgelehnt, bei Terminen und beim Anmeldezeitraum. Die Zeitzone lässt sich nicht mehr ändern, sobald die Veranstaltung Termine hat. Erneutes Speichern eines unveränderten Formulars verschiebt keine Zeit.
- Speichern zwei Personen gleichzeitig die Einstellungen einer Veranstaltung, wird die zweite abgelehnt und nichts überschrieben.
- Altersregeln lehnen im Zweifel ab (ADR 311 und 312, `docs/specification/adr-311-altersregeln-sicher-ablehnen.md`, `docs/specification/adr-312-dreiwertige-bedingungen.md`): Fehlt das Geburtsdatum, der Beginn oder die Zeitzone der Veranstaltung, gilt die Regel als nicht erfüllt, auch unter einer Verneinung. Das Alter wird am örtlichen Tag der Veranstaltung gezählt. Das Geburtsdatum, auf das sich Altersregeln stützen, kann weder die Person noch eine Vertretung ändern.
- Jede Bedingung über einen fehlenden Wert gilt als nicht erfüllt, nicht nur die über das Alter.
- Formulare und Profilfelder einer anderen Organisation sind nicht erreichbar, auch nicht über die Speicherschicht (E4: F3-04). Wer das Recht für eine Aktion nicht hat, bekommt immer dieselbe Ablehnung und erfährt nicht, ob es etwas gibt.
- Was ein Profilfeld für die Person selbst und für eine Vertretung schließt, ändern beide auch dann nicht, wenn sie zugleich Mitarbeiter der Organisation sind (ADR 315 Nummer 15). Ein Mitarbeiter trägt weder das eigene Geburtsdatum noch das seines Kindes ein.
- Als Geburtsdatum wird nur ein Datum gespeichert, das höchstens 150 Jahre zurück und nicht in der Zukunft liegt. Ein unmögliches Alter erfüllt keine Altersregel.
- Bedingungen, die Werte verschiedener Art vergleichen (Text mit Zahl, Ja/Nein mit Text), gelten als nicht erfüllt, auch unter einer Verneinung. Text, der nur wie eine Zahl aussieht, wird nicht mehr als Zahl verglichen.
- Eine archivierte Organisation bekommt keine neuen Profilfelder.
- Text, der kein gültiges UTF-8 ist, wird abgelehnt und nicht mehr von der Datenbank verändert gespeichert. Zahlen werden mit allen angegebenen Stellen gespeichert oder abgelehnt.
- Belegen zwei Anfragen im selben Augenblick denselben Schlüssel für ein Feld oder ein Formular, bekommt die zweite die Meldung „gibt es schon“ statt eines Datenbankfehlers.
- Ein Formular hat eine Obergrenze von 256 Kilobyte (gemessen an der gespeicherten Form, in der ein Umlaut sechs Byte zählt) und 100 Feldern (E4: F3-06). Ein beschädigter gespeicherter Entwurf sperrt das Formular nicht mehr: Er wird als beschädigt angezeigt und lässt sich ersetzen (E4: F3-07).
- Personen (ADR 319): Wer die Liste der Personen sieht und was er an einer Person ändern darf, entscheidet die Berechtigungsprüfung für genau diese Person. Wer eine Person nicht sehen darf, bekommt bei jedem Schritt dieselbe Antwort wie für eine Person, die es nicht gibt. Eine Zuständigkeit, die nicht bis zu persönlichen Daten reicht, sieht weder Namen noch Adressen und kann nicht nach Namen suchen.
- Name und Kontaktadresse ändert nur, wer für die Organisation zuständig ist, und nicht bei sich selbst oder bei jemandem, den er vertritt, gleich mit welcher Befugnis (ADR 315 Nummer 15 und 18). Die Kontaktadresse einer Person verknüpft nie von selbst mit einem Konto. Ein Name ist eine Zeile Text ohne Steuerzeichen.
- Wird die Verknüpfung einer Person mit ihrem Konto gelöst, endet auch, was das Konto wegen einer Beziehung dieser Person für andere tun durfte. Ein Konto lässt sich in einer Organisation nur mit einer Person verknüpfen; der zweite Versuch wird mit eigener Meldung abgelehnt. Solange das Konto eine Zuständigkeit in der Organisation hat, wird die Verknüpfung nicht gelöst.
- Ein Konto mit einer Person verknüpfen und eine Vertretung einrichten kann nur, wer selbst Daten bis zur höchsten Schutzstufe erreicht: der Administrator der Website oder eine Organisationsleitung mit der Schutzstufe „medizinisch“ (ADR 315 Nummer 17). Das gilt auch für den Dienst, der einzelne Befugnisse erteilt. Lösen, Entziehen und Beenden bleiben wie bisher möglich. Wo jemand wählt oder liest, wer eine Person vertritt, steht neben dem Namen der Benutzername des Kontos, das den Zugang bekommt.
- Niemand löst die Verknüpfung des eigenen Kontos, entzieht sich selbst eine Befugnis oder beendet die Beziehung, an der eine eigene Befugnis hängt; das macht ein zweiter Verwalter oder der Administrator der Website (ADR 315 Nummer 18). Wer eine Person vertritt oder diese Person ist, richtet für sie auch keine weitere Vertretung ein und verknüpft ihr kein Konto (Nummer 17).
- Wer die Organisation nur befristet verwaltet, vergibt keine Zuständigkeit, die länger gilt als die eigene (ADR 315 Nummer 19).
- Verformte Angaben eines Formulars der Seite „Personen“ (eine Zahl mit Buchstaben, ein Feld als Gruppe) werden abgelehnt und nie als „ganze Organisation“ oder „unbefristet“ gelesen.
- Ändern zwei Personen gleichzeitig Name oder Adresse derselben Person, wird die zweite abgelehnt und nichts überschrieben.
- Profilfelder (ADR 320 Nummer 2): Ein Feld festlegen, ändern, archivieren oder zurückholen kann nur, wer dessen Schutzstufe selbst erreicht. Eine Organisationsleitung mit der Stufe „persönlich“ legt kein medizinisches Feld an und senkt die Stufe eines solchen Feldes nicht. Bisher konnte jede Organisationsleitung ein Feld jeder Stufe festlegen.
- Niemand öffnet ein Profilfeld für das eigene Konto (ADR 320 Nummer 9): Wer selbst als Person der Organisation geführt wird, öffnet kein Feld für die Person, und wer jemanden vertritt, keines für die Vertretung. Das macht eine zweite Leitung oder der Administrator der Website. Das Protokoll hält bei jeder Änderung eines Feldes fest, was Person und Vertretung vorher und nachher durften.
- Das Geburtsdatum (`date_of_birth`) hat mindestens die Schutzstufe „persönlich“. „Ändern ohne sehen“ gibt es für kein Profilfeld.
- Wer Einwilligungstexte nicht verwalten darf, bekommt bei jedem Schritt dieselbe Antwort wie für einen Text, den es nicht gibt. Für Profilfelder gilt dasselbe, mit einer Ausnahme: Die Veranstaltungsleitung darf die Liste der Felder lesen und bekommt für ein vorhandenes Feld die Antwort „nicht erlaubt“. Wer ein Feld verwalten darf, dessen Schutzstufe aber nicht erreicht, bekommt immer dieselbe Antwort, wie auch immer das Feld und die Eingabe aussehen. Ändern zwei Personen gleichzeitig dasselbe Feld oder veröffentlichen gleichzeitig eine Version desselben Textes, wird die zweite als veraltet abgelehnt und nichts überschrieben.
- Titel, Bezeichnungen, Auswahlmöglichkeiten und Einwilligungstexte werden gespeichert, wie sie eingegeben wurden, bis auf die Zeilenenden des Browsers und Leerraum am Rand, oder abgelehnt: keine Steuerzeichen außer Zeilenumbrüchen im Wortlaut, keine Zeichen, die die Schreibrichtung umkehren, nichts ohne sichtbares Zeichen; im Wortlaut einer Einwilligung außerdem keine spitzen Klammern und höchstens 100.000 Bytes. Jede Ausgabe beider Seiten ist maskiert.
- Eine archivierte Organisation bekommt auch keinen neuen Einwilligungstext und keine neue Version eines Textes.
- Eine Organisation hat höchstens 500 Profilfelder und 200 Einwilligungstexte, archivierte mitgezählt; das nächste wird mit eigener Meldung abgelehnt.

## [0.2.0-alpha.2] – 2026-12-15

Korrekturen aus der unabhängigen Zweitprüfung von 0.2.0 ([Bericht](docs/operations/zweitpruefung-0.2.0.md)). Die Prüfung hat keinen Befund der Schwere „hoch“ oder „kritisch“ ergeben; behoben sind die mittleren Befunde, die das Paket betreffen, und einige kleine. Am Datenmodell ändert sich nichts, eine Migration gibt es nicht. Eine Bedienoberfläche hat auch dieses Paket noch nicht; es ist für die Testseite gedacht, nicht für echte Daten.

Aktualisieren: [Installation von Hand](docs/operations/installation-von-hand.md), Abschnitt 3.

### Behoben

- Rechte: Niemand erteilt dem eigenen Konto eine Zuständigkeit. Ein Org Manager konnte bisher die Befristung der eigenen Zuständigkeit aufheben. Ausgenommen ist wie bei Vertretung und Verknüpfung der Site Admin (ZS-02, ADR 315 Nummer 9).
- Netzwerk aus mehreren Websites: Wird ein Konto von einer anderen Website des Netzwerks entfernt, bleiben Verknüpfung, Vertretungen und Zuständigkeiten auf der eigenen Website bestehen. Bisher wurden sie fälschlich entzogen (ZS-01).
- Vollständige Entfernung: Eine Vorbereitung gilt höchstens 30 Minuten ab jetzt; ein gespeicherter Zeitpunkt, der weiter in der Zukunft liegt, zählt nicht (ZS-03).
- Vollständige Entfernung: Wird sie mittendrin unterbrochen, lässt sich das Plugin danach wieder aktivieren und baut Fehlendes neu auf. Bisher scheiterte die Aktivierung dauerhaft (ZS-12, ZD-03). Die Einstellung `as_has_wp_comment_logs` der Warteschlangen-Bibliothek wird mit entfernt (ZD-07).
- Warteschlange: Ein Ereignis, dessen Zustellung fünfmal gescheitert ist, bekommt danach einmal täglich einen weiteren Versuch, solange es nicht zugestellt ist. Bisher blieb es für immer liegen (ZD-01).
- Warteschlange: Ereignisse einer Organisation, die nicht aktiv ist, zählt der Website-Zustand getrennt und nicht mehr als wartend; sie werden zugestellt, sobald die Organisation wieder aktiv ist (ZD-02). Eine Zeile mit unlesbarer Kennung bricht den Nachlauf nicht mehr ab (ZD-05).
- Website-Zustand: Der Hinweis auf verspätete Hintergrundläufe sagt, ob WordPress sie bei Seitenaufrufen startet oder ob das auf der Website abgeschaltet ist und ein Zeitgeber des Hosters nötig ist (ZR-05).
- Migration: Ein beschädigter Fortschrittswert zählt wie „kein Fortschritt“ und blockiert die Migration nicht mehr (ZD-11).
- Voraussetzungen: MariaDB wird auch erkannt, wenn die Versionsangabe des Servers den Zusatz „MariaDB“ nicht trägt (ZR-17).
- Versionswerkzeug: Versionsnummern mit führenden Nullen werden abgelehnt (ZR-16). Die CI wird rot, wenn Dateien des Installationspakets von einem veröffentlichten Stand abweichen, ohne dass die Versionsnummer erhöht wurde (ZR-14).

### Geändert

- Planung: Die Roadmap bis 1.0.0 ist freigegeben und liegt unter `docs/ROADMAP.md`. Der Stand jedes Pakets steht in `docs/status.json`; `node bin/status.mjs` erzeugt daraus `docs/STATUS.md`, und die CI prüft, dass beide zur Roadmap passen. Die früheren Plandateien und das Arbeitsprotokoll liegen unter `docs/archive/2026/`. Am Installationspaket ändert sich dadurch nichts.
- Zweitprüfung von 0.2.0: Bericht unter `docs/operations/zweitpruefung-0.2.0.md`. Die Anleitungen zur Installation und zur Testseite nennen jetzt die Voraussetzungen, das Verhalten bei abgelehnter Aktivierung, die Prüfsumme als festen Schritt und die Zeitsteuerung des Hosters. Die Anleitung für die frühere Umgebung bei WordPress.com liegt im Archiv. Am Installationspaket ändert sich dadurch nichts.

## [0.2.0-alpha.1] – 2026-12-14

Erstes Paket von UOP Core mit Tag und GitHub-Release, gedacht für die Testseite. Es enthält die Grundlagen: Installation und Migration der Datenbank, die Warteschlange für Hintergrundaufgaben, Rollen und Rechte, die deutsche Übersetzung und die Deinstallation. Eine Bedienoberfläche für Veranstaltungen, Personen oder Anmeldungen hat es noch nicht. Es ist auf keiner öffentlichen Website geprüft und nicht für echte Daten gedacht.

Einrichten und installieren: [Testseite nach dem Reset einrichten](docs/operations/testseite-einrichten.md), [Installation von Hand](docs/operations/installation-von-hand.md).

### Hinzugefügt

- Versionswerkzeug `bin/version.mjs`: eine Quelle für die Versionsnummer, Prüfung in der CI.
- Wiederverwendbarer Workflow `build-package.yml`: baut das installierbare Paket zweimal aus demselben Commit, vergleicht beide und gibt Version und SHA-256 aus.
- Workflow `release.yml` für Tag und GitHub-Release. Dieses Release ist sein erster Lauf. Der Text eines Release entsteht aus dem Abschnitt dieser Datei; Verweise auf Dateien des Repositorys führen dabei auf den veröffentlichten Commit.
- Standarddateien des Repositorys: `SECURITY.md`, `CONTRIBUTING.md`, Dependabot, Vorlagen für Fehler und Aufgaben.
- Der Systemzustand (Werkzeuge → Website-Zustand) nennt nach einer gescheiterten Migration den Schritt, die betroffene Tabelle, den Grund, die Fehlerart, die Zahl der Versuche, den Zeitpunkt und wann der nächste automatische Versuch erlaubt ist; dazu die installierte und die verlangte Datenbankversion.
- Die Schemaprüfung vergleicht zusätzlich Zeichensatz und Sortierung jeder einzelnen Spalte und die Sortierrichtung jeder Indexspalte.
- Die CI prüft zusätzlich MySQL 8.4 und MariaDB 11.8, jeweils mit der am Tag des Laufs aktuellen WordPress-Version.
- Zwölf Regressionstests für Installation und Migration; Architekturtests für die Zeitquelle und für den Schutz vor Direktaufrufen.
- Die Warteschlange läuft: Das Plugin lädt den mitgelieferten Action Scheduler. Vorher war die Bibliothek beigelegt, wurde aber nie geladen; gespeicherte Ereignisse wurden auf einer echten Installation nie zugestellt.
- Zweiter Eintrag im Website-Zustand, „UOP Core“ (Warteschlange): welche Kopie der Bibliothek läuft, wann der nächste Nachzügler-Lauf fällig ist, wie viele Ereignisse warten und seit wann, wie viele nach fünf Fehlversuchen zurückgestellt wurden und der letzte Fehler einer Erweiterung nach dem Speichern.
- Acht Tests mit der echten Warteschlange statt einer Ersatzfunktion, darunter ein Lasttest; die CI prüft den Zustand der Warteschlange am aktivierten Plugin und am gebauten Paket.
- Zwei neue Rechte ([ADR 315](docs/specification/adr-315-rechte-und-zugangswege.md)): `uop_edit_registrations` für das Anlegen und Stornieren von Anmeldungen (Org Manager, Event Manager, Staff) und `uop_record_consents` für das Festhalten und Widerrufen von Einwilligungen für andere (Org Manager). Bestehende Installationen bekommen sie beim nächsten Start einmalig in die Rollen eingetragen.
- Vertretungen und Zuständigkeiten können befristet werden („gültig ab“, „gültig bis“). Die Angaben werden geprüft; wer erneut erteilt, legt den Zeitraum neu fest.
- Dienst für Beziehungen zwischen Personen: anlegen und beenden mit Rechteprüfung, Protokolleintrag und Ereignis. Endet eine Beziehung, werden die Vertretungen widerrufen, die sich auf sie berufen.
- Täglicher Hintergrundlauf `uop_daily_maintenance`. Erste Aufgabe: Verknüpfungen und Rechte von Konten entfernen, die es nicht mehr gibt. Derselbe Abgleich läuft bei jeder Aktivierung.
- 27 neue Tests für die Rechteregeln, zwölf davon am gestarteten Plugin mit echten WordPress-Rollen und echter Datenbank.
- Rechte-Testmatrix: Das gestartete Plugin wird für 30 Arten von Konten, 20 Objekte und 21 Aktionen nach jeder Entscheidung gefragt (12.600 Entscheidungen), dazu für jede Schutzstufe eines Feldes und über jeden Dienst, der einen Handelnden entgegennimmt. Das erwartete Ergebnis steht als lesbare Tabelle in `tests/Integration/permission-matrix.txt`; jede Änderung an einem Recht zeigt sich dort als geänderter Buchstabe. Die Matrix schlägt fehl, sobald eine Aktion, ein Recht, eine Rolle, ein Dienst oder ein Zugang von außen dazukommt, der in ihr fehlt.
- Deutsche Übersetzung ([ADR 316](docs/specification/adr-316-sprache-deinstallation-hintergrundlaeufe.md)): Alle Texte des Plugins sind übersetzbar; das Paket bringt die deutsche Fassung für jede deutsche Sprachvariante mit, auch für die Namen der fünf Rollen. Andere Sprachen sehen die englischen Texte. Ein Test schlägt fehl, sobald einem Text die deutsche Entsprechung fehlt.
- Vollständige Entfernung: Auf der Seite „Plugins“ kann, wer Plugins löschen darf, die Entfernung aller Daten für 30 Minuten vorbereiten. Wird das Plugin in dieser Zeit deaktiviert und gelöscht, verschwinden seine Tabellen, Einstellungen, Rollen, Rechte und Hintergrundaufgaben. Konten werden nie gelöscht. Ohne Vorbereitung behält das Löschen des Plugins wie bisher alle Daten. Anleitung: [Installation von Hand](docs/operations/installation-von-hand.md), Abschnitt 6.
- Regel „richtig ohne pünktliche Hintergrundläufe“ mit Test: Das Plugin wird ohne jeden Hintergrundlauf betrieben; jede Entscheidung bleibt richtig, Ereignisse warten und werden später genau einmal zugestellt. Jede Stelle, die einen Hintergrundlauf plant, steht in einer geprüften Liste mit dem Satz, was ohne den Lauf geschieht.
- Die CI prüft am gebauten Paket: deutsche Texte aus dem Paket, Löschen behält alle Daten, erneute Installation arbeitet weiter, vorbereitete Entfernung hinterlässt nichts; dazu die Entfernung je Website in einem Netzwerk.
- Anleitung [Testseite nach dem Reset einrichten](docs/operations/testseite-einrichten.md) und das Hilfs-Plugin `tools/testseite-mailabfang` dazu: Es hält auf einer Testseite jede E-Mail von WordPress zurück und zeigt sie im Backend. Es gehört nicht zum Installationspaket.

### Geändert

- Versionsnummer `0.1.0-alpha.2` → `0.2.0-alpha.1` (Begründung im Änderungsprotokoll unter „Frühere Stände ohne Release“).
- Alle GitHub Actions sind auf Commits festgelegt und auf dem Stand der aktuellen Hauptversionen (`checkout` 7, `setup-node` 7, `upload-artifact` 7, `download-artifact` 8).
- Entwicklungswerkzeuge aktualisiert: PHPUnit 11.5.58, PHPStan 2.4.0, phpstan-wordpress 2.0.5, Playwright 1.66.0. Laufzeit-Abhängigkeiten des Plugins sind unverändert.
- Tabellen werden nur noch bei der Aktivierung, über WP-CLI, in einem WP-Cron-Lauf oder beim Seitenaufruf eines Administrators im Adminbereich angelegt oder angepasst. Der Seitenaufruf eines Besuchers ändert nie etwas an der Datenbank; solange die Datenbank nicht auf dem Stand der Plugin-Dateien ist, tut das Plugin nichts.
- Nach einer gescheiterten Migration wartet der nächste automatische Versuch: 30 Sekunden nach dem ersten Fehlschlag, danach jeweils doppelt so lange, höchstens eine Stunde. Vorher lief der Versuch bei jedem Seitenaufruf erneut. Deaktivieren und Aktivieren versucht es sofort.
- Ist die Datenbank neuer als die Plugin-Dateien, bleibt sie unangetastet. Das Plugin arbeitet nicht und sagt dem Administrator, dass die neuere Plugin-Version nötig ist.
- Das Ergebnis der Umgebungsprüfung wird gemerkt. Ein gewöhnlicher Seitenaufruf kostet dafür keine Datenbankabfrage mehr; geprüft wird wieder, sobald sich PHP-, WordPress-, Datenbank- oder Plugin-Version ändern.
- Vor jeder Datenbankabfrage wurde die Verbindung eigens geprüft. Das entfällt; eine verlorene Verbindung wird an der Abfrage selbst erkannt.
- Hinweise des Plugins im Adminbereich sehen nur noch Administratoren.
- Jede Zeitangabe kommt aus einer austauschbaren Uhr statt direkt vom Server oder von der Datenbank.
- Action Scheduler von 3.9.3 auf 4.2.0 aktualisiert. Die neue Hauptversion vergleicht bei „eindeutigen“ Aufträgen auch die Argumente und härtet das Einlesen gespeicherter Zeitpläne. Läuft durch ein anderes Plugin eine ältere Kopie als 4.0.0, reiht UOP Core nichts ein und meldet das im Website-Zustand.
- Ein Ereignis wird sofort nach dem Speichern eingereiht, in der Reihenfolge der Spezifikation: Speichern, öffentliche Hooks, Einreihen. Der Nachzügler-Lauf alle fünf Minuten holt nur noch nach, was dabei nicht geklappt hat.
- Ein Zustellversuch zählt, bevor die Empfänger laufen. Bricht ein Lauf mitten in einem Empfänger ab, ist der Versuch trotzdem verbraucht.
- Beim Deaktivieren werden der geplante Nachzügler-Lauf und wartende Aufträge des Plugins entfernt. Gespeicherte Ereignisse bleiben erhalten.
- Beim Deaktivieren wird jetzt jede geplante Aufgabe des Plugins abgesagt, gleich wie sie heißt; vorher galt eine feste Liste von drei Namen. Zusätzlich wird der Zeitgeber der Warteschlangen-Bibliothek entfernt, der nach dem Deaktivieren sonst unbegrenzt weitergelaufen wäre. Aufgaben anderer Plugins bleiben unberührt.
- Meldungen im Adminbereich werden erst formuliert, wenn sie angezeigt werden. Beim Start fragt das Plugin keine Übersetzung ab; WordPress protokolliert eine so frühe Abfrage sonst als Fehler.
- Das Installationspaket enthält nur noch, was das Plugin zur Laufzeit braucht, und die Lizenztexte. `composer.json`, `composer.lock`, `package.json` und `package-lock.json` werden nicht mehr mitgeliefert, ebenso wenig Tests, Dokumentation oder Repository-Daten mitgelieferter Bibliotheken. Die Paketprüfung lässt nur ausdrücklich erlaubte Dateien zu.
- Plugin-Kopf und `readme.txt` vervollständigt: „Tested up to: 7.2“, Autor, Lizenzadresse, Schlagwörter, Installationshinweis, Verweis auf dieses Änderungsprotokoll. `Update URI: false` verhindert, dass WordPress ein fremdes Plugin gleichen Namens als Update anbietet.
- Lizenzhinweise: Der eigene Code steht weiter unter „GPL 2 oder später“. `readme.txt` und `THIRD-PARTY-NOTICES.md` sagen jetzt ausdrücklich, dass das Paket wegen des mitgelieferten Action Scheduler als Ganzes nur unter „GPL 3 oder später“ weitergegeben werden kann, und nennen auch den Composer-Autoloader und `cron-expression` (beide MIT).
- Die Berechtigungsprüfung liest selbst aus der Datenbank, ob es die Organisation gibt und ob sie aktiv ist, zu welcher Person und Veranstaltung eine Anmeldung gehört und ob etwas archiviert ist. Angaben des Aufrufers können die Prüfung nur noch verschärfen.
- Archivierte Organisationen, Personen und Anmeldungen lassen sich nur noch lesen. Erlaubt bleiben Auskunft, Export, Löschung, die Verwaltung der Organisation und das Entziehen von Zugriff.
- Wer für eine einzelne Veranstaltung zuständig ist, erreicht nur noch die Personen, die für diese Veranstaltung angemeldet sind.
- Das eigene Konto als Vertretung einer Person eintragen oder mit einer Person verknüpfen kann nur noch ein zweiter Verwalter. Ausgenommen ist der Administrator der Website.
- Sensible und medizinische Angaben erreicht über eine Zuständigkeit nur, wer in derselben Organisation Org Manager oder Event Manager ist. Für Staff und Viewer endet die Obergrenze bei „persönlich“. Niemand vergibt eine höhere Obergrenze, als er selbst hat.
- Wer zugleich Mitarbeiter und Vertretung einer Person ist, sieht die Felder beider Wege. Vorher gingen im Vertretungsweg die internen Felder verloren.
- Das Recht `uop_manage_settings` allein öffnet nichts mehr. Der Administrator braucht das Recht der jeweiligen Aktion, und das Objekt muss existieren.
- Ein Protokolleintrag nimmt nur noch Kennungen und Zustände unter festgelegten Schlüsseln an. Einträge zu Zuständigkeiten nennen jetzt Zielkonto, Rolle, Bereich und Obergrenze; beim Löschen eines Kontos bekommt jeder einzelne Widerruf einen Eintrag.
- Die Aktivierung für ein ganzes WordPress-Netzwerk wird abgelehnt. Auf einer einzelnen Website eines Netzwerks läuft das Plugin weiter.
- Die Rechte eines Objekts mit vielen Feldern werden einmal berechnet statt je Feld. Das spart bei Listen und Exporten bis zu vier Datenbankabfragen je Feld.

### Behoben

- Das Verknüpfen eines Kontos mit einer Person und das Erteilen einer Vertretung meldeten „unbekanntes Konto“, bevor die Berechtigung geprüft war. Wer nicht handeln darf, bekommt jetzt immer dieselbe Ablehnung, gleichgültig, welches Konto oder welche Person er nennt ([ADR 315](docs/specification/adr-315-rechte-und-zugangswege.md), Nummer 13). Gefunden mit der Rechte-Testmatrix; ohne Zugang von außen war es nicht ausnutzbar.
- Abfragen mit binären Kennungen scheiterten, wenn die erste Tabelle der Abfrage keine Binärspalte hat. Binärwerte werden jetzt unabhängig vom Zeichensatz der Tabelle übergeben.
- Die Prüfung der Standardorganisation hing an deren Kürzel, das geändert werden kann. Sie hängt jetzt an der gespeicherten Kennung.
- Alle Klassendateien enden sofort, wenn sie direkt über den Webserver aufgerufen werden.
- Tabellenzahl und Schemaversion standen fest im Code und zusätzlich im Schema-Verzeichnis. Sie werden jetzt nur noch aus dem Verzeichnis und der Liste der Migrationen gelesen.
- Je Nachzügler-Lauf wurde nur ein einziges Ereignis der ganzen Installation eingereiht (rund 288 am Tag). Jetzt sind es bis zu 200 je Organisation und Lauf, und jedes Ereignis wird genau einmal eingereiht. Lasttest: 5.000 Ereignisse werden vollständig und ohne Doppelzustellung verarbeitet.
- Nach einem Fehler in einem Empfänger hielt WordPress den Hook weiter für „laufend“. Der Zustand wird jetzt zurückgesetzt.
- Wer Anmeldungen nur ansehen durfte, durfte sie auch anlegen und stornieren und Einwilligungen festhalten. Dafür gibt es jetzt eigene Rechte.
- Eine Vertretung mit dem Recht „Anmeldungen verwalten“ durfte Anmeldungen anlegen und stornieren, aber nicht ansehen.
- Schreibende Aktionen außer „Person anlegen“ und „Person ändern“ prüften das Leserecht eines Feldes statt des Änderungsrechts.
- Wurde ein Konto gelöscht, während das Plugin nicht lief, blieben Verknüpfung, Vertretungen und Zuständigkeiten bestehen. Ein nicht mehr vorhandenes Konto wird jetzt sofort abgelehnt, und der Abgleich räumt auf. Scheitert das Aufräumen in einer Organisation, werden die übrigen trotzdem bereinigt.
- Eine fehlende E-Mail-Adresse wurde als leerer Text gespeichert, und Adressen wurden nicht geprüft.
- Der Beginn einer Transaktion schloss stillschweigend eine offene Transaktion eines anderen Plugins auf derselben Datenbankverbindung ab. Das wird jetzt erkannt und abgelehnt, ohne die fremde Transaktion anzufassen.
- Nachdem WordPress die Datenbankverbindung neu aufgebaut hatte, war die Verbindung des Plugins für den Rest des Prozesses unbrauchbar. Lange Hintergrundläufe arbeiten jetzt auf der neuen Verbindung weiter, aber nie mitten in einer Transaktion.
- Zwei Dienste lasen das Tabellenpräfix erst zur Laufzeit und konnten dadurch in die Tabellen einer anderen Website eines Netzwerks schreiben. Ihre Abfragen liegen jetzt in der Datenbankschicht.
- Nur Tests: Jeder Integrationstest lief mit den Hooks aller Plugin-Starts der Tests vor ihm. Mit jedem weiteren Test wurde die Suite langsamer, und ein Nachzügler-Lauf eines früheren Starts konnte den Lasttest der Warteschlange stören. Jeder Test beginnt jetzt ohne Hooks früherer Starts; die Integrationstests laufen in 13 statt 50 Sekunden.

### Entfernt

- Die Installations-Workflows über SSH und SFTP, die tägliche Server-Prüfung über SSH und die zugehörigen Skripte, Tests und Anleitungen. Das Paket wird von Hand im WordPress-Backend hochgeladen ([Anleitung](docs/operations/installation-von-hand.md)); das Repository braucht keine Zugangsdaten zum Server mehr.
- CircleCI. Die Prüfungen laufen vollständig in GitHub Actions.
- Die eigene Backup-Pipeline (Skripte, Workflows, Dokumente). Für die Testseite ersetzt der vollständige Reset durch den Betreiber das Backup. Letzter Stand mit diesen Dateien: Commit `3464b48`.

## Frühere Stände ohne Release

Vor `0.2.0-alpha.1` gab es weder Versions-Tags noch Releases.

- **`0.1.0-alpha.2`** stand seit Oktober 2026 im Plugin-Kopf von `main`. Das Paket, das im Oktober 2026 für die Testseite gebaut wurde, stammte aber aus Commit `4f2c4df800caf1e5708f05cce9536a7afb34aaa0` auf dem Branch `feat/p4-age-evidence` und nicht aus `main`. Dieselbe Nummer bezeichnete also zwei verschiedene Inhalte. Deshalb zählt `main` seit dem 14.12.2026 mit `0.2.0-alpha.1` neu, und `0.1.0-alpha.2` wird nicht mehr vergeben.
- Der Code der Arbeitspakete M3 bis M6 und P4 liegt auf Branches außerhalb von `main` und kommt versionsweise nach `main` (siehe [Roadmap-Entwurf](docs/evaluation/E7_ROADMAP_1.0.0_ENTWURF.md)).
