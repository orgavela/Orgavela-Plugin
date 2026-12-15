# Abnahme von 0.2.0 auf der Testseite

**Stand:** 14.12.2026. **Geprüfte Fassung:** UOP Core `0.2.0-alpha.1`, Tag `v0.2.0-alpha.1` auf Commit `1b87639`, Paket `uop-core-0.2.0-alpha.1.zip` (333 408 Byte, SHA-256 `e8b9b0af4d9e67a0d4d5765bc8c881b23f45288dc3f8f93839ee1d72f041aba5`).

**Maßstab:** die Prüfung auf der Testseite, die die [Roadmap](../ROADMAP.md) für 0.2.0 vorsieht: „Installation über den Workflow, Aktivierung, Systemzustand ohne Fehler, ein Testereignis läuft durch die Warteschlange, eine Testmail landet in der Abfangvorrichtung, Deaktivierung und Deinstallation hinterlassen nichts.“

**Weg:** Der Betreiber hat das Paket im Backend hochgeladen und aktiviert und später die vollständige Entfernung im Backend ausgeführt. Alles Übrige hat ein Assistent über den Connector der Testseite gelesen und ausgeführt (Projektregel vom 14.12.2026). Die Umgebung beschreibt die [Bestandsaufnahme](../evaluation/E6_TESTSEITE.md). Nicht festgehalten sind hier die Adresse des Administrators, das Präfix der Datenbanktabellen und Inhalte der Seite. Alle Uhrzeiten sind UTC.

**Belegstufe:** auf dem Zielsystem ausgeführt und abgelesen. Die Seiten im Backend hat nur der Betreiber gesehen; der Assistent hat die Ergebnisse über den Connector nachgelesen, nicht die Bildschirme.

## 1. Ergebnis

| Prüfpunkt der Roadmap | Ergebnis | Einschränkung |
|---|---|---|
| Installation | **bestätigt** | Nicht „über den Workflow“, sondern als ZIP von Hand, wie es die [Anleitung](installation-von-hand.md) seit 0.2-B vorsieht. Einmal durch den Betreiber im Backend, zweimal über den Connector direkt aus dem Release. |
| Aktivierung | **bestätigt** | dreimal, jeweils mit vollständiger Einrichtung |
| Systemzustand ohne Fehler | **bestätigt** | Beide Einträge des Plugins melden „gut“. Die drei Hinweise des Website-Zustands betreffen nicht das Plugin (Abschnitt 3). |
| Ein Testereignis läuft durch die Warteschlange | **nicht geprüft** | In 0.2.0 gibt es keinen Weg, von außen ein Ereignis auszulösen (Abschnitt 5). |
| Eine Testmail landet in der Abfangvorrichtung | **bestätigt für die Mail-Funktion von WordPress** | Das Plugin selbst versendet in 0.2.0 noch keine Mail. Ob die Testmail zusätzlich im Postfach ankam, kann nur der Betreiber sehen; seine Bestätigung steht aus. |
| Deaktivierung und Deinstallation hinterlassen nichts | **bestätigt** | Gilt für die vollständige Entfernung. Löschen ohne Vorbereitung behält die Daten mit Absicht (Abschnitt 4). |

Fünf von sechs Prüfpunkten sind bestätigt, einer ist offen. Eine Abnahme der Version durch den Betreiber ist das noch nicht.

## 2. Installation und Aktivierung

Erste Installation durch den Betreiber um 21:31 Uhr. Abgelesen danach:

- Das Plugin ist aktiv, Version `0.2.0-alpha.1`. Die Beschreibung in der Plugin-Liste erscheint auf Deutsch.
- 28 Tabellen des Plugins und 4 Tabellen der Warteschlange (Action Scheduler) sind angelegt.
- Einstellungen des Plugins: Rechte-Version 2, Daten-Version 1, Datenbank-Version 1, eine Standard-Organisation, Umgebung geprüft, Migration „abgeschlossen“ in Version 1.
- Fünf Rollen sind angelegt: Org Manager, Event Manager, Staff, Viewer, Participant. Der Org Manager hat 17 Rechte des Plugins und das Leserecht von WordPress. Der Viewer hat nur das Leserecht von WordPress und die zwei Leserechte für Personen und Anmeldungen, kein schreibendes Recht.
- Der Ordner des Plugins enthält Lizenz, Hinweise zu fremden Bestandteilen, `build`, `languages`, `readme.txt`, `schema`, `src`, `uninstall.php`, die Hauptdatei und `vendor`.
- Die Installation hat keine Mail ausgelöst. Ein PHP-Fehlerprotokoll gibt es auf der Seite nicht (`WP_DEBUG` ist aus); Fehler beim Laden wären als Abbruch der Aktivierung sichtbar gewesen.

Zweite und dritte Installation über den Connector direkt aus dem Release auf GitHub, um 21:52 und 22:27 Uhr. Die Prüfsumme des geladenen Pakets stimmt beide Male mit der veröffentlichten überein. Nach der Aktivierung derselbe Zustand wie oben.

## 3. Systemzustand

- „Die Datenbanktabellen von UOP Core sind aktuell“: gut.
- „Die Hintergrund-Warteschlange von UOP Core arbeitet“: gut, auch 20 Minuten nach der ersten und 17 Minuten nach der dritten Installation.
- Der Website-Zustand insgesamt: 20 gut, 3 Empfehlungen, nichts Kritisches. Die drei Empfehlungen: ein überfälliges Ereignis eines vorinstallierten Plugins des Hosters, die abgestellte Sichtbarkeit für Suchmaschinen (gewollt), kein dauerhafter Objekt-Cache.
- Die Texte beider Einträge erscheinen auf Deutsch. Die Übersetzung aus 0.2-I wird auf dem Zielsystem also geladen.

## 4. Deaktivieren, Löschen, vollständiges Entfernen

**Deaktivieren (21:52 Uhr, über den Connector):** Der Zeitgeber der Warteschlange ist danach nicht mehr geplant. Tabellen, Einstellungen und Rollen bleiben.

**Löschen ohne Vorbereitung (21:52 Uhr, über den Connector, mit der Deinstallationsroutine des Plugins):** Die Dateien sind weg. Alle 32 Tabellen, die sieben Einstellungen und die fünf Rollen bleiben. Das ist das festgelegte Verhalten: Ohne ausdrückliche Vorbereitung löscht das Plugin keine Daten.

**Vollständiges Entfernen (kurz vor 22:25 Uhr, durch den Betreiber im Backend):** „Vollständig entfernen“ vorbereitet, deaktiviert, gelöscht. Abgelesen um 22:25 Uhr:

| Was | Befund |
|---|---|
| Tabellen des Plugins (`uop_…`) | keine |
| Tabellen der Warteschlange (`actionscheduler_…`) | keine |
| Einstellungen des Plugins | keine |
| Einstellungen des Action Scheduler | keine |
| Zwischengespeicherte Werte mit `uop` im Namen | keine |
| Rollen | nur die fünf von WordPress |
| Geplante Ereignisse des Plugins und der Warteschlange | keine |
| Benutzerdaten des einzigen Kontos | keine Einträge des Plugins |
| Plugin-Ordner | weg |

Geblieben ist allein die Liste des Hilfs-Plugins „Mail-Abfang“. Sie trägt ein ähnliches Namenspräfix, gehört aber nicht zu UOP Core und wird von dessen Deinstallation zu Recht nicht angefasst.

Grenzen dieser Prüfung: Die Testseite hatte keine Daten des Plugins außer der Standard-Organisation und nur ein Konto, den Administrator. Ob Rechte, die einzelnen Konten direkt zugewiesen wurden, mit entfernt werden, zeigt dieser Durchlauf nicht; das belegt bisher nur die CI.

## 5. Warteschlange und Zeitsteuerung

**Was belegt ist:** Die Bibliothek der Warteschlange wird geladen und richtet ihre Tabellen ein. Der Zeitgeber ist nach jeder Aktivierung im Minutentakt geplant und nach jeder Deaktivierung weg. Ein von Hand angestoßener Lauf des Zeitgebers (21:53 Uhr) endet ohne Fehler. Der Eintrag im Website-Zustand blieb „gut“.

**Was nicht belegt ist:** dass ein Ereignis des Plugins auf dem Zielsystem tatsächlich zugestellt wird. 0.2.0 hat keine Oberfläche, die ein Ereignis erzeugt, und der Connector führt weder eigenen Code noch Befehle des Plugins aus. Den Durchlauf belegen bisher nur die Tests in der CI. Vorschlag: Dieser Prüfpunkt wandert zur Abnahme von 0.3.0, der ersten Version, in der eine Handlung im Backend ein Ereignis erzeugt.

**Takt der Zeitsteuerung beim Hoster:** Die eingebaute Zeitsteuerung von WordPress ist abgeschaltet; etwas außerhalb von WordPress stößt die geplanten Aufgaben an.

| Ablesung (UTC) | Befund |
|---|---|
| 19:49 bis 19:51 | Ein Ereignis mit Zehn-Minuten-Takt ist zuletzt zwischen 19:23 und 19:33 gelaufen. |
| zwischen 21:32 und 21:52 | Dasselbe Ereignis ist zuletzt zwischen 21:23 und 21:31 gelaufen. |
| 22:06, 22:25, danach sechsmal bis 22:44 | Kein weiterer Lauf. Um 22:44 ist das Zehn-Minuten-Ereignis 70 Minuten überfällig, ein stündliches Ereignis von WordPress 31 Minuten und der Minuten-Zeitgeber der Warteschlange 17 Minuten. |

Was das zeigt: Die geplanten Aufgaben laufen, aber mit Pausen von mindestens 73 Minuten. Zwischen den beiden beobachteten Läufen lagen rund zwei Stunden; ob dazwischen ein weiterer lag, ist nicht beobachtet. Einen festen Takt belegen drei Stunden Beobachtung nicht.

Der Eintrag „Warteschlange“ im Website-Zustand blieb in dieser Zeit „gut“, auch 17 Minuten nach der letzten Aktivierung. Er wird erst gelb, wenn der Prüflauf des Plugins mehr als 15 Minuten überfällig ist. Die Warteschlange ist demnach gelaufen, obwohl ihr Zeitgeber nicht angestoßen wurde. Eine mögliche Erklärung: Die Bibliothek stößt ihre Läufe zusätzlich bei Aufrufen im Backend an, und das Backend des Betreibers war vermutlich noch geöffnet. Belegt ist das nicht.

Folge: Die Regel aus 0.2-I, dass nichts von einem pünktlichen Hintergrundlauf abhängen darf, ist auf dieser Seite nötig. Für den späteren Betrieb braucht es einen verlässlichen Anstoß (Roadmap 0.9-A); vorher sollte der Takt über mindestens einen Tag gemessen werden, auch zu Zeiten, in denen niemand im Backend ist.

## 6. Was auf der Testseite verändert wurde

- UOP Core `0.2.0-alpha.1` ist installiert und aktiv (Stand nach der dritten Installation, 22:27 Uhr). Die Daten sind die einer frischen Installation.
- Das Hilfs-Plugin „UOP Testseite – Mail-Abfang“ ist aktiv; seine Liste enthält eine Testmail vom Einrichten.
- Sonst nichts: keine Inhalte, keine Konten, keine weiteren Einstellungen. Zeitzone und Sichtbarkeit für Suchmaschinen stehen seit dem Einrichten wie in der Anleitung.

## 7. Offen

| Punkt | Bei wem |
|---|---|
| Bestätigen, dass die Testmail vom Einrichten nicht im Postfach angekommen ist; Gegenprobe mit „Passwort vergessen?“; Liste des Mail-Abfangs leeren | Betreiber |
| Prüfpunkt „Testereignis läuft durch die Warteschlange“: verschieben auf 0.3.0 oder in 0.2.x einen Prüfweg nachliefern | Entscheidung des Betreibers |
| Takt der Zeitsteuerung über einen ganzen Tag beobachten; Lösung für den späteren Betrieb | Roadmap 0.9-A |
| Endgültige Adresse der Seite (die Seite meldet noch eine vorläufige Adresse des Hosters) | Betreiber, vor 0.4.0 |
| Abnahme von 0.2.0 als Version | Betreiber |

## 8. Nachtrag: Entscheidung zum Prüfpunkt „Testereignis“

Der Betreiber hat am 14.12.2026 entschieden, dass dieser Prüfpunkt zur Abnahme von 0.3.0 wandert. Für 0.2.0 sind damit alle fünf verbleibenden Prüfpunkte auf der Testseite bestätigt. Die unabhängige Zweitprüfung und die Abnahme der Version durch den Betreiber stehen weiter aus. Die Abschnitte 1 bis 7 geben den Stand vor dieser Entscheidung wieder.

## 9. Nachtrag: Update auf 0.2.0-alpha.2 am 15.12.2026

**Fassung:** UOP Core `0.2.0-alpha.2`, Tag `v0.2.0-alpha.2` auf Commit `a42f1d9`, Paket `uop-core-0.2.0-alpha.2.zip` (335 621 Byte, SHA-256 `9e51e577d9876407f4869d84ae3fe41400b99d22fa793540110fc164fba3313f`). Das Paket enthält die Korrekturen aus der [Zweitprüfung](zweitpruefung-0.2.0.md). Es hat keine Migration.

**Weg:** Der Betreiber hat am 15.12.2026 entschieden, dass der Assistent Releases selbst starten und auf der Testseite installieren darf ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 1). Alles Folgende hat der Assistent ausgeführt; im Backend hat dabei niemand zugesehen.

| Zeit (UTC) | Schritt | Ergebnis |
|---|---|---|
| 08:57 | CI für `a42f1d9` abgelesen | alle zehn Prüfungen grün |
| 08:57 | Workflow „Release (Tag und GitHub-Release)“ mit `0.2.0-alpha.2` auf `main` gestartet (Lauf 49502625474) | `check`, `package / build` und `publish` erfolgreich; Release um 08:58 veröffentlicht, als Vorabversion |
| 08:59 | Paket und Prüfsummendatei aus dem Release geladen, Prüfsumme selbst berechnet | gleich |
| 08:59 | Stand der Testseite vor dem Update abgelesen | UOP Core `0.2.0-alpha.1` aktiv, Mail-Abfang aktiv, Website-Zustand: 19 gut, 4 Empfehlungen, 0 kritisch; Datenbank des Plugins „aktuell“ |
| 08:59 | Paket über den Connector direkt aus dem Release installiert, die vorhandene Fassung ersetzt | „Plugin installed successfully“, Version `0.2.0-alpha.2`, weiter aktiv; die vom Server gemeldete Prüfsumme und Größe sind die des Release |
| 09:00 | Stand nach dem Update abgelesen | Website-Zustand unverändert 19 gut, 4 Empfehlungen, 0 kritisch; „Die Datenbanktabellen von UOP Core sind aktuell“; die Vermerke des Plugins zu Datenbank, Daten, Rechten und Migration unverändert (Datenbank 1, Daten 1, Rechte 2, Migration abgeschlossen); kein Fehlerprotokoll auf dem Server vorhanden |

**Was sich sichtbar geändert hat:** Der Eintrag zur Warteschlange im Website-Zustand nennt jetzt den Grund für verspätete Hintergrundläufe genau: Auf dieser Website startet WordPress sie nicht bei Seitenaufrufen (`DISABLE_WP_CRON` ist gesetzt), nur über einen Zeitgeber des Hosters. Vorher stand dort der allgemeine Satz. Das ist die Korrektur zu ZR-05 aus dem Änderungsprotokoll. Der Eintrag bleibt eine Empfehlung, bis der Zeitgeber eingerichtet ist (Betreiber).

**Was damit bestätigt ist:** das Update bei aktivem Plugin ohne Migration, mit gleichem Paket wie im Release. **Nicht geprüft:** die übrigen Korrekturen einzeln (sie betreffen Abläufe, die auf der Testseite erst mit den Bedienwegen von 0.3.0 erreichbar sind; die CI prüft sie), der Dialog des Backends beim Hochladen von Hand, und der Rückweg auf die ältere Fassung.

**Stand der Testseite danach:** UOP Core `0.2.0-alpha.2` aktiv, Mail-Abfang aktiv, sonst nichts verändert.
