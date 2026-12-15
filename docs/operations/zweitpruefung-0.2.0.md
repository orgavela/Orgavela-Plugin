# Zweitprüfung von 0.2.0

**Stand:** 15.12.2026, mit den Korrekturen aus Abschnitt 7. Geprüft: Tag `v0.2.0-alpha.1` (Commit `1b87639`), der Hauptzweig auf Commit `5ff09c7`, das GitHub-Release mit Paket und Prüfsumme, die Einstellungen des Repositorys und die Testseite (nur lesend).

Die [Roadmap](../ROADMAP.md) verlangt in Regel 6.1 Nummer 3 für jedes Paket eine unabhängige Prüfung ohne Kenntnis der ersten Ergebnisse. Dieser Bericht fasst sie für die neun Pakete von 0.2.0 zusammen.

## 1. Ergebnis

**Kein Befund der Schwere „kritisch“ oder „hoch“.** Zwölf Befunde „mittel“, 36 „niedrig“.

| Teil | Pakete | kritisch | hoch | mittel | niedrig |
|---|---|---:|---:|---:|---:|
| Rechte und Sicherheit (ZS) | 0.2-G, 0.2-H, 0.2-I | 0 | 0 | 3 | 10 |
| Daten und Betrieb (ZD) | 0.2-E, 0.2-F, 0.2-I | 0 | 0 | 4 | 13 |
| Repository, Installationsweg, Testseite, Release (ZR) | 0.2-A bis 0.2-D | 0 | 0 | 5 | 13 |

Urteil je Paket:

| Paket | Urteil der Zweitprüfung |
|---|---|
| 0.2-A Repository | **Nicht vollständig geliefert.** `main` ist sauber und geschützt, Geheimnis-Scan mit Push-Schutz und Dependabot sind aktiv. Außerhalb von `main` ist nicht aufgeräumt (ZR-01 bis ZR-04, ZR-07). |
| 0.2-B Installationsweg | Brauchbar und im Kern richtig. Keine Stelle, an der ein Betreiber beim Befolgen Daten verliert oder Mails an Dritte verschickt. Veraltete und zu absolute Aussagen sind mit diesem Stand berichtigt. |
| 0.2-C Testseite | Die Testseite erfüllt alle ablesbaren Mindestanforderungen. Offen ist die Zeitsteuerung des Hosters (ZR-05). |
| 0.2-D Release | Geliefert. Tag, Commit und Paket stimmen nachweislich überein, die Prüfsumme stimmt, das Paket enthält nur Laufzeitdateien. |
| 0.2-E Installation und Migration | Trägt. Zwei mittlere Befunde zu Randfällen (ZD-03, ZD-04). |
| 0.2-F Warteschlange | Trägt für 0.2.0, in der es noch keinen Empfänger für Ereignisse gibt. Zwei mittlere Befunde müssen vor dem ersten echten Empfänger behoben sein (ZD-01, ZD-02). |
| 0.2-G Rechte | Trägt. Die zwanzig Aktionen hängen je an genau einem Recht, die Grenzen zwischen Organisationen, Objekten und Feldern halten. Zwei mittlere Befunde (ZS-01, ZS-02). |
| 0.2-H Rechte-Testmatrix | Trägt; Lücken sind benannt (ZS-13). |
| 0.2-I Sprache, Deinstallation, Hintergrundläufe | Trägt. Ein mittlerer Befund zur Vorbereitung der vollständigen Entfernung (ZS-03). |

## 2. Wie geprüft wurde

Drei getrennte Prüfungen durch je einen eigenen Prüfer (KI-Assistent in frischer Sitzung), der weder die Evaluation noch den Abnahmebericht noch die Ergebnisse der anderen kannte. Die Prüfer bekamen eine Arbeitskopie, aus der Planungs-, Status- und Prüfdokumente entfernt waren, und den Auftrag, nur zu berichten, was sie selbst gelesen oder ausgeführt haben. Der Assistent, der die Pakete umgesetzt hat, hat die mittleren Befunde danach am Code nachvollzogen (Abschnitt 3, Spalte „Nachgeprüft“).

Ausgeführt wurden unter anderem: die Unit-Tests (44 Tests, grün), der Abgleich von Schema-Manifest und erzeugten Tabellen (28 Tabellen, keine Abweichung), der Abgleich der 48 Texte mit der deutschen Übersetzung, eigene Proben gegen die Rechteprüfung, der Vergleich des heruntergeladenen Release-Pakets mit dem Tag (alle 69 eigenen Dateien bytegleich, alle 102 Dateien der Warteschlangen-Bibliothek bytegleich mit dem Stand des Herausgebers, Prüfsumme gleich der des Release, Nachbau des Archivs mit gleicher Prüfsumme) und Abfragen der Repository-Einstellungen und der Testseite.

Nicht prüfbar waren: die Integrationstests (laufen nur in der CI; dort grün auf dem Release-Commit), eine echte Datenbank und ein Netzwerk aus mehreren Websites, die Geheimnisse und Environments des Repositorys (Abfrage gesperrt) und die Wirksamkeit des Mail-Abfangs (es durfte keine Mail ausgelöst werden).

## 3. Befunde der Schwere „mittel“

„Nachgeprüft“ heißt: Der umsetzende Assistent hat die Stelle am Code oder an der Einstellung selbst nachvollzogen.

| Kennung | Paket | Was falsch ist | Nachgeprüft | Umgang |
|---|---|---|---|---|
| ZS-01 | 0.2-G | In einem Netzwerk aus mehreren Websites räumt das Entfernen eines Kontos von einer **anderen** Website die Verknüpfungen und Rechte der eigenen Website ab. Betrifft nur Netzwerke; dort wäre der Befund „hoch“. Die Testseite ist kein Netzwerk. | ja, am Code | [Issue 112](https://github.com/orgavela/Orgavela-Plugin/issues/112) |
| ZS-02 | 0.2-G | Ein Org Manager kann sich die eigene Zuständigkeit erneut erteilen und so ihre Befristung aufheben. Die Regel „eigenes Konto nur mit einem zweiten Verwalter“ (ADR 315 Nr. 9) gilt bisher nur für Vertretung und Verknüpfung. | ja, am Code | Issue 112 |
| ZS-03 | 0.2-I | Ob die vollständige Entfernung vorbereitet ist, entscheidet ein gespeicherter Zeitpunkt ohne Obergrenze. Ein Wert weit in der Zukunft würde dauerhaft gelten. Setzen kann ihn nur, wer ohnehin Einstellungen in der Datenbank schreiben kann. | ja, am Code | Issue 112 |
| ZD-01 | 0.2-F | Ein Ereignis wird nach fünf Zustellversuchen (etwa 20 Minuten Störung) dauerhaft beiseitegelegt; es gibt kein Mittel, es wieder freizugeben. Die Spezifikation verlangt fortlaufende Wiederholung. In 0.2.0 ohne Wirkung, weil es keinen Empfänger gibt, der scheitern könnte. | ja, am Code | Issue 112 |
| ZD-02 | 0.2-F | Ereignisse einer Organisation, die nicht aktiv ist, werden nie zugestellt, vom Website-Zustand aber als wartend gezählt. Das ergäbe eine dauerhafte Warnung ohne Ausweg. | ja, am Code | Issue 112 |
| ZD-03 | 0.2-E, 0.2-I | Fehlen Tabellen, während die gespeicherten Versionen aktuell sind, legt nichts sie wieder an; die Aktivierung scheitert. Zwei Wege dorthin: eine vollständige Entfernung, die nach dem Löschen der Tabellen abbricht und erst nach Ablauf der 30 Minuten wiederholt wird, und eine Kopie der Website ohne die Tabellen des Plugins. | ja, am Code | erster Weg: Issue 112; zweiter Weg: [Issue 114](https://github.com/orgavela/Orgavela-Plugin/issues/114) |
| ZD-04 | 0.2-E | Die Datenschicht prüft weder gültiges UTF-8 noch das Format von Zeitangaben noch Längen. WordPress betreibt die Datenbank nicht im strengen Modus; die Datenbank kürzt solche Werte stillschweigend. Bis 0.2.0 gibt es keinen Eingabeweg von außen. | ja, am Code | [Issue 113](https://github.com/orgavela/Orgavela-Plugin/issues/113), mit den ersten Eingabewegen in 0.3.0 |
| ZR-01 | 0.2-A | Auf zehn alten Branches liegt ein Workflow, der eine fest eingetragene Adresse unter `dreamloud.de` aufrufen würde, wenn ihn jemand von Hand startet. GitHub führte ihn als aktiv. Die Adresse wurde nicht aufgerufen. | ja, abgefragt | Workflow am 15.12.2026 abgeschaltet (Abschnitt 5). Entfernen der Branches: Betreiber |
| ZR-02 | 0.2-A | CircleCI ist weiter angebunden: Jeder Push erzeugt dort eine Pipeline, die nur mangels Konfigurationsdatei nicht läuft. Auf fünf alten Branches liegt die Datei noch. „Ein CI-System“ ist damit nicht erreicht. | nein | Betreiber: Anbindung lösen |
| ZR-03 | 0.2-A | Ob das Environment mit den früheren Zugangsdaten zum Server gelöscht ist, ließ sich nicht abfragen. Solange es besteht, kann ein Workflow auf einem ungeschützten Branch die Zugangsdaten lesen. | nicht abfragbar | Betreiber: Environment löschen, Passwort beim Hoster ändern |
| ZR-04 | 0.2-D | Dass ein Tag nie versetzt wird und ein Release nur von `main` kommt, steht allein im Workflow, nicht in den Einstellungen von GitHub. Für das vorhandene Release ist keine Abweichung feststellbar. | ja, abgefragt | Betreiber: Regel für Tags einrichten (dem Assistenten nicht erlaubt) |
| ZR-05 | 0.2-C, 0.2-B | Auf der Testseite ist die Zeitsteuerung von WordPress abgeschaltet; Hintergrundläufe starten nur, wenn der Hoster sie anstößt, und das geschah bei allen Ablesungen unregelmäßig. Der Website-Zustand meldet verspätete Hintergrundläufe. Die Anleitungen hatten dafür keinen Schritt. | ja, auf der Testseite | Anleitung mit diesem Stand ergänzt; Text des Hinweises: Issue 112; Einrichtung beim Hoster: Betreiber, spätestens mit 0.9-A |

## 4. Befunde der Schwere „niedrig“

| Kennung | Kurzfassung | Umgang |
|---|---|---|
| ZS-04 | Laufende Vorbereitung der Entfernung ist nach dem Deaktivieren weder sichtbar noch zurücknehmbar; der Hinweis nennt kein Datum | Issue 114 |
| ZS-05 | Zuständigkeit nur für eine Veranstaltung trägt Aktionen an der Organisation, wenn der Aufrufer die Veranstaltung nennt (heute tut das kein Dienst) | Issue 113 |
| ZS-06 | Ein Feld kann änderbar und zugleich nicht lesbar sein | Issue 113 |
| ZS-07 | Ausnahme für den Site Admin bei der eigenen Vertretung hängt nur an einem Recht | Issue 113 |
| ZS-08 | Die Rechteprüfung liest höchstens 100 Zuständigkeiten je Konto und Organisation; die 101. wirkt nicht (lehnt ab, öffnet nichts) | Issue 113 |
| ZS-09 | „Für die Veranstaltung angemeldet“ gilt auch bei stornierten und abgelehnten Anmeldungen | Issue 113 |
| ZS-10 | Ein Org Manager mit niedriger Obergrenze kann einen mit höherer herabstufen | Issue 113 |
| ZS-11 | Ein anonymer Aufruf von `wp-cron.php` kann eine anstehende Migration starten | Issue 114 |
| ZS-12 | Abgebrochene vollständige Entfernung lässt Versionsstand und Rollen stehen (wie ZD-03, erster Weg) | Issue 112 |
| ZS-13 | Testlücken bei Netzwerk-Hook, Formularempfänger und Konten mit zwei Zuständigkeiten | Issue 113 |
| ZD-05 | Eine einzige unlesbare Ereigniskennung bricht den ganzen Nachlauf ab | Issue 112 |
| ZD-06 | Rückstand baut sich nur über den Nachlauf ab; Abfrage am Index vorbei; zugestellte Ereignisse werden nie aufgeräumt | Issue 114 |
| ZD-07 | Vollständige Entfernung lässt eine Einstellung der Warteschlangen-Bibliothek zurück | Issue 112 |
| ZD-08 | Rollen und Rechte werden bei abweichender Rechteversion auch in einer Besucheranfrage geschrieben | Issue 114 |
| ZD-09 | Diagnosezeile im Website-Zustand enthält nicht übersetzbare Wörter und Codes | Issue 114 |
| ZD-10 | Gemerkter Fehler nach dem Speichern trägt keine Zeit und wird nie gelöscht; Fehler der täglichen Wartung erscheinen nirgends | Issue 114 |
| ZD-11 | Beschädigter Fortschrittswert der Migration führt bei jedem Versuch zu einem Fehler | Issue 112 |
| ZD-12 | Keine Zeilensperren; eine Vertretung kann gleichzeitig mit dem Ende der Beziehung entstehen | Issue 113 |
| ZD-13 | Der Abgleich hält jedes fehlende Konto für gelöscht, ohne Plausibilitätsgrenze | Issue 114 |
| ZD-14 | Hook bleibt nach einem Fehler in einem Rückruf auf dem Stapel von WordPress | Issue 114 |
| ZD-15 | Aktivierung gelingt auch ohne Warteschlangen-Bibliothek; zwei Hinweise erscheinen für jeden Benutzer der Verwaltung | Issue 114 |
| ZD-16 | Kleinere Härtungen an Schema und Schreibweise | Issue 114 |
| ZD-17 | Zu mehreren Befunden fehlt ein Test, der den Fehler zeigen würde | mit der jeweiligen Korrektur |
| ZR-06 | Zwei Zellen der CI (neueste WordPress-Version) und die Paketprüfung sind keine Pflichtprüfung | Issue 114. Die Regel des Betreibers verlangt ohnehin alle Prüfungen grün vor einem Merge. |
| ZR-07 | 21 ungeschützte Branches, sieben alte Workflows als aktiv geführt, eine Anleitung für eine frühere Umgebung auf `main` | Workflows abgeschaltet, Anleitung ins Archiv (dieser Stand); Branches: Betreiber |
| ZR-08 | „Was noch nicht geprüft ist“ in der Installationsanleitung war überholt | berichtigt (dieser Stand) |
| ZR-09 | Die Bestätigung des Betreibers zur Testmail und die Gegenprobe stehen aus, obwohl die Anleitung sie vor der Installation verlangt | Betreiber |
| ZR-10 | „Nie eine E-Mail an eine echte Adresse“ war zu absolut: Mails von WordPress an den Administrator können in Ausnahmefällen am Abfang vorbeigehen | Satz berichtigt (dieser Stand); Abfang als Must-Use-Plugin: mit 0.4-C |
| ZR-11 | Mindestanforderungen und Verhalten bei abgelehnter Aktivierung fehlten in der Installationsanleitung; Aussage zu Netzwerken ungenau; Prüfsumme als „optional“ | berichtigt (dieser Stand) |
| ZR-12 | Die Paketprüfung startet nicht bei allen Dateien, die das Paket beeinflussen | Issue 114 |
| ZR-13 | Das veröffentlichte Paket wird im Release-Lauf neu gebaut und nicht selbst installiert; Composer-Version nicht festgelegt | Issue 114 |
| ZR-14 | Keine Automatik prüft, dass eine Änderung am Paket nach einem Release die Versionsnummer erhöht | Issue 112 |
| ZR-15 | `readme.txt` und Plugin-Kopf passen noch nicht zum Verzeichnis von WordPress.org | [Issue 115](https://github.com/orgavela/Orgavela-Plugin/issues/115) |
| ZR-16 | `bin/version.mjs` nimmt Versionsnummern mit führenden Nullen an | Issue 112 |
| ZR-17 | MariaDB wird nur am Namenszusatz der Versionsangabe erkannt | Issue 112 |
| ZR-18 | Testseite: Umgebungstyp nicht gesetzt; WordPress läuft unter einer technischen Adresse des Hosters; neun fremde Plugins aktiv, sieben mit automatischen Aktualisierungen | Betreiber; fremde Plugins werden bei jeder Abnahme mitgeschrieben |

## 5. Was am 15.12.2026 sofort getan wurde

- Sieben alte Workflows, deren Dateien es auf `main` nicht mehr gibt, sind bei GitHub abgeschaltet (Zustand „disabled_manually“), darunter der Workflow aus ZR-01. Sie lassen sich unter Actions wieder einschalten. Aktiv sind nur noch die vier Workflows von `main` und Dependabot.
- Die Anleitungen [Installation von Hand](installation-von-hand.md) und [Testseite einrichten](testseite-einrichten.md) sind berichtigt (ZR-05, ZR-08, ZR-10, ZR-11).
- Die Anleitung für die frühere Umgebung bei WordPress.com liegt im [Archiv](../archive/2026/README.md).
- Die Aussage in `AGENTS.md`, keine Datei irgendeines Branches verweise auf Dreamloud, ist berichtigt: Sie gilt für `main`.

## 6. Was das für die Stufen heißt

Regel 6.1 Nummer 3 verlangt, dass kein Befund „hoch“ oder „kritisch“ offen ist. Das ist für alle neun Pakete erfüllt. Die Stufen im [Stand](../STATUS.md) sind trotzdem unterschiedlich:

- **0.2-A bleibt auf „auf main“.** Die Zweitprüfung hält das Paket für nicht vollständig geliefert. Es rückt vor, wenn ZR-01 bis ZR-04 erledigt sind.
  - **Nachtrag vom 15.12.2026: 0.2-A steht auf „gegengeprüft“.** Der Betreiber hat die vier Punkte erledigt. Nachgelesen am selben Tag: Im Repository gibt es nur noch `main` (ZR-01, ZR-07); CircleCI hat für einen Push auf einen Branch um 17:31 Uhr und für einen Push auf `main` um 18:27 Uhr keinen Lauf mehr angelegt (ZR-02); die Regel „Versions-Tags“ gilt für `v*`, ist aktiv und verbietet Ändern und Löschen (ZR-04). ZR-03 lässt sich weiterhin nicht abfragen: Dass das Environment gelöscht und das Passwort beim Hoster geändert ist, beruht auf der Angabe des Betreibers.
- **0.2-B, 0.2-C, 0.2-D, 0.2-E und 0.2-I stehen auf „Testseite“.** Ihr Ablauf ist auf orgavela.com ausgeführt ([Abnahmebericht](abnahme-0.2.0-testseite.md)).
- **0.2-F, 0.2-G und 0.2-H stehen auf „gegengeprüft“.** Die Zustellung eines Ereignisses und die Rechte lassen sich auf der Testseite erst mit den Bedienwegen von 0.3.0 ausführen.

Die Korrekturen aus [Issue 112](https://github.com/orgavela/Orgavela-Plugin/issues/112) ändern Dateien des Pakets. Sie erscheinen als `0.2.0-alpha.2` und sind erst nach einer neuen Installation auf der Testseite dort bestätigt.

## 7. Korrekturen mit 0.2.0-alpha.2

Mit dem Pull Request zu [Issue 112](https://github.com/orgavela/Orgavela-Plugin/issues/112) sind auf `main` behoben, jeweils mit einem Test, der den Fehler vorher gezeigt hätte:

| Befund | Was sich geändert hat |
|---|---|
| ZS-01 | Das Entfernen eines Kontos von einer anderen Website eines Netzwerks ändert auf der eigenen Website nichts mehr. Geprüft in der CI auf einem echten Netzwerk. |
| ZS-02 | Niemand erteilt dem eigenen Konto eine Zuständigkeit; ausgenommen ist der Site Admin. ADR 315 Nummer 9 ist ergänzt. |
| ZS-03 | Eine Vorbereitung der vollständigen Entfernung zählt nur, wenn ihr Ende höchstens 30 Minuten in der Zukunft liegt. |
| ZS-12, ZD-03 (erster Weg) | Die vollständige Entfernung löscht zuerst, was die Installation als vollständig ausweist. Nach einem Abbruch baut die nächste Aktivierung Fehlendes neu auf. |
| ZD-01 | Zurückgestellte Ereignisse bekommen einmal täglich einen weiteren Zustellversuch. |
| ZD-02 | Ereignisse nicht aktiver Organisationen zählt der Website-Zustand getrennt. |
| ZD-05 | Eine Zeile mit unlesbarer Kennung wird übersprungen. |
| ZD-07 | Die Einstellung `as_has_wp_comment_logs` wird mit entfernt. |
| ZD-11 | Ein beschädigter Fortschrittswert der Migration zählt wie keiner. |
| ZR-05 (Text) | Der Hinweis im Website-Zustand unterscheidet, ob WordPress Hintergrundläufe bei Seitenaufrufen startet. |
| ZR-14 | Die CI wird rot, wenn Paketdateien von einem veröffentlichten Stand abweichen, ohne dass die Versionsnummer erhöht wurde. |
| ZR-16 | Versionsnummern mit führenden Nullen werden abgelehnt. |
| ZR-17 | MariaDB wird auch ohne Namenszusatz in der Versionsangabe erkannt. |

Nicht geändert wurde für ZS-01 der tägliche Abgleich: In einem Netzwerk findet er ein Konto nicht, das von der Website entfernt wurde, während das Plugin nicht lief. Das steht als Grenze in ADR 315 Nummer 10; der Betrieb in einem Netzwerk ist für 1.0.0 nicht unterstützt.

Diese Korrekturen sind auf der Testseite erst bestätigt, wenn `0.2.0-alpha.2` veröffentlicht und dort installiert ist.

## 8. Was der Betreiber tun muss

Die Punkte 1 bis 4 sind seit dem 15.12.2026 erledigt (Abschnitt 6, Nachtrag). Offen sind die Punkte 5 bis 7; bei Punkt 6 ist die Testmail bestätigt, die Gegenprobe steht aus.

1. **Environment mit den früheren Zugangsdaten löschen** (Settings → Environments) und das Passwort des Zugangs beim Hoster ändern (ZR-03). Das ist der dringlichste Punkt.
2. **Alte Branches entfernen** oder dem Assistenten erlauben, sie nach einem Archiv-Tag zu löschen (ZR-01, ZR-07).
3. **CircleCI vom Repository lösen** (ZR-02).
4. **Regel für Versions-Tags einrichten:** Tags `v*` dürfen nicht geändert und nicht gelöscht werden (Settings → Rules → Rulesets); dazu „Immutable releases“ einschalten (ZR-04).
5. **Zeitsteuerung beim Hoster** prüfen oder einrichten (ZR-05), spätestens mit 0.9-A.
6. **Testmail bestätigen** und die Gegenprobe mit „Passwort vergessen?“ machen (ZR-09).
7. **Umgebungstyp und Adresse der Testseite** klären (ZR-18).

## Grenzen

- Die drei Prüfer sind KI-Assistenten. Sie haben unabhängig voneinander und ohne Kenntnis der ersten Ergebnisse gearbeitet; eine Prüfung durch einen Menschen ersetzt das nicht. Die Roadmap sieht eine externe Sicherheitsprüfung als Entscheidung W-4 vor.
- Was nur gelesen und nicht ausgeführt wurde, ist in den Einzelberichten als vermutet gekennzeichnet. Für ZS-01 wurde das Verhalten von WordPress im Netzwerk nicht ausgeführt.
- Die Einzelberichte der Prüfer liegen nicht im Repository, weil sie unverarbeitete Ausgaben enthalten. Dieser Bericht gibt jeden ihrer Befunde wieder.
