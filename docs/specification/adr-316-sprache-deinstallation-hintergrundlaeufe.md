# ADR 316 – Sprache, Aufräumen beim Deaktivieren, Löschen des Plugins und die Regel „richtig ohne pünktliche Hintergrundläufe“

**Status:** Angenommen mit Roadmap-Paket 0.2-I. Die Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Entscheidungsfreiheit getroffen; jede lässt sich mit einem weiteren ADR ändern (Abschnitt „Umkehr“).
**Datum:** 14. Dezember 2026
**Scope:** Grundlagen, auf denen alle weiteren Versionen aufbauen. Betrifft M0 (Start, Deaktivierung, Deinstallation), M2-01 (Rollen und Rechte) und die Warteschlange aus Paket 0.2-F. Das Datenmodell bleibt unverändert.
**Auslöser:** Evaluation E3 (F1-19, F2-18, F5-09), E4 (F6-17), E5 (O04, K-11), Entscheidung D1-6 (Oberfläche auf Deutsch und Englisch), Vorschlag S-10 aus E2 und die Betreiberentscheidung, das Plugin nach 1.0.0 im Plugin-Verzeichnis von WordPress.org einzureichen (Richtlinien dort: vollständig übersetzbar, saubere Deinstallation).

## Kontext

- Kein Text des Plugins war übersetzbar gemacht. Eine deutsche Fassung gab es nicht.
- Beim Deaktivieren blieben geplante Hintergrundaufgaben stehen, sobald eine dazukam, deren Name nicht in einer festen Liste stand. Der Zeitgeber der Warteschlangen-Bibliothek lief nach dem Deaktivieren unbegrenzt weiter.
- Für das Löschen des Plugins gab es keine Routine und kein Verfahren, Rollen und Rechte wieder zu entfernen. Phase 3 verlangt: „Deinstallation entfernt Rollen oder Caps nur nach sicherem, dokumentiertem Verfahren und nie Nutzerdaten automatisch.“
- Der Hoster der Testseite bietet keine eigenen zeitgesteuerten Aufrufe. Hintergrundläufe starten dort nur, wenn jemand eine Seite aufruft. Nichts darf davon abhängen, dass ein Lauf pünktlich kommt.

## Entscheidung

### 1. Sprache

- Die Texte im Code sind englisch. Jeder Text, den ein Mensch zu sehen bekommt, läuft über die Übersetzungsfunktionen von WordPress mit der Textdomain `uop-core`.
- Das Paket bringt die deutsche Übersetzung mit: `languages/uop-core-de_DE.l10n.php`. Das ist das Format, das WordPress seit 6.5 ohne Umweg liest; die Mindestversion des Plugins ist 6.9.
- Diese eine Datei gilt für jede deutsche Sprachvariante (Deutschland, Österreich, Schweiz, förmlich und informell), solange es für die Variante keine eigene Datei gibt. Jede andere Sprache sieht die englischen Texte.
- Die Namen der fünf Rollen werden übersetzt angezeigt (zum Beispiel „UOP Organisationsleitung“). Gespeichert bleiben die englischen Namen; an den Schlüsseln der Rollen (`uop_org_manager` und so weiter) ändert sich nichts.
- Eine Meldung wird erst in Worte gefasst, wenn sie angezeigt wird. Beim Start des Plugins wird keine Übersetzung abgefragt; WordPress meldet eine zu frühe Abfrage sonst als Fehler im Protokoll.
- Ein Test liest alle Texte aus dem Code und vergleicht sie mit der deutschen Datei: Jeder Text braucht eine deutsche Entsprechung mit denselben Platzhaltern, und die Datei darf keinen Eintrag enthalten, den der Code nicht mehr verwendet. Texte mit Mehrzahlform oder Kontext lehnt der Test vorerst ab; wer den ersten braucht, erweitert Test und Datei im selben Paket.

### 2. Deaktivieren räumt Geplantes ab und behält die Daten

- Beim Deaktivieren wird jede wartende Hintergrundaufgabe des Plugins abgesagt, gleich wie sie heißt. Maßgeblich ist die Gruppe `uop`, nicht eine Liste von Namen.
- Der Zeitgeber der Warteschlangen-Bibliothek (`action_scheduler_run_queue`) wird entfernt. Läuft die Bibliothek auch in einem anderen Plugin, legt dieses ihn beim nächsten Seitenaufruf selbst wieder an.
- Aufgaben anderer Plugins bleiben unberührt.
- Gespeicherte Ereignisse, Tabellen, Einstellungen, Rollen und Rechte bleiben. Beim erneuten Aktivieren werden die wiederkehrenden Läufe neu geplant und wartende Ereignisse zugestellt.

### 3. Löschen des Plugins behält alles

Wer das Plugin unter „Plugins“ löscht, löscht die Dateien. Alles, was das Plugin gespeichert hat, bleibt in der Datenbank: Tabellen, Einstellungen, Rollen, Rechte. Wird das Plugin wieder installiert, arbeitet es mit diesen Daten weiter.

Begründung: Löschen und neu Hochladen ist der übliche Weg, ein Plugin von Hand zu ersetzen oder einen Fehler zu beheben. Dabei dürfen Teilnehmerdaten nie verloren gehen.

### 4. Die vollständige Entfernung ist ein eigener, vorbereiteter Schritt

Nur wenn eine vollständige Entfernung vorbereitet ist, nimmt das Löschen die Daten mit.

**Ablauf**

1. Auf der Seite „Plugins“ steht beim Plugin der Link „Vollständig entfernen“. Er zeigt eine Rückfrage mit dem, was gelöscht wird und was bleibt. Die Rückfrage selbst ändert nichts.
2. „Vollständige Entfernung vorbereiten“ schaltet die Entfernung für 30 Minuten scharf. Die Seite „Plugins“ zeigt so lange einen Hinweis mit der Uhrzeit, bis zu der die Vorbereitung gilt, und der Schaltfläche „Zurücknehmen“.
3. Wird das Plugin innerhalb dieser Zeit deaktiviert und gelöscht, werden die Daten mitgelöscht. Danach, oder nach „Zurücknehmen“, behält das Löschen die Daten wieder.

**Wer das darf:** nur ein Konto mit dem WordPress-Recht, Plugins zu löschen (`delete_plugins`). Dasselbe Recht braucht, wer das Plugin löscht. Der Schalter nimmt nur ein unterschriebenes Formular an (Schutz vor untergeschobenen Aufrufen). Jedes andere Konto bekommt dieselbe Ablehnung, gleich was es schickt, und sieht weder Link noch Hinweis.

**Was gelöscht wird**

- die 28 Tabellen des Plugins,
- seine Einstellungen (die Liste steht in `UOP\Core\DataRemoval`; ein Test vergleicht sie mit dem Code),
- die fünf Rollen und die achtzehn Rechte, bei jeder Rolle und bei jedem Konto,
- die Hintergrundaufgaben des Plugins samt ihren Protokollzeilen,
- der Speicher der Warteschlangen-Bibliothek (vier Tabellen, ihre Einstellungen, ihr Zeitgeber), aber nur, wenn in diesem Aufruf keine Kopie der Bibliothek läuft und keine Aufgabe von etwas anderem darin steht. Was die Bibliothek für ihre eigene Pflege plant, zählt dabei nicht.

**Was bleibt**

- jedes WordPress-Konto. Ein Konto, das nur eine UOP-Rolle hatte, bleibt ohne Rolle auf der Website bestehen,
- Rechte anderer Plugins, auch wenn ihr Name mit `uop_` beginnt,
- alle Inhalte von WordPress und die Daten anderer Plugins,
- Sicherungen außerhalb der Datenbank.

Die Entfernung lässt sich nicht rückgängig machen. Davor gehört ein Backup, wenn die Daten noch gebraucht werden könnten.

**Weitere Regeln**

- Jeder Schritt der Entfernung lässt sich wiederholen. Die Vorbereitung selbst wird zuletzt gelöscht, damit eine unterbrochene Entfernung beim nächsten Versuch zu Ende läuft.
- Zuerst gehen die Einstellungen, die dem Plugin sagen, dass Tabellen, Rollen und Rechte vollständig sind (Versionsstände, Stand der Migration, Stand der Rechte). Bricht die Entfernung danach ab und läuft die halbe Stunde aus, baut die nächste Aktivierung auf, was fehlt, statt gespeicherten Versionen ohne Tabellen zu vertrauen (Befunde ZS-12 und ZD-03 der Zweitprüfung, 15.12.2026).
- Die Vorbereitung gilt nur, wenn ihr gespeichertes Ende höchstens 30 Minuten in der Zukunft liegt. Ein Wert, der weiter reicht, stammt nicht vom Schalter und zählt nicht (Befund ZS-03).
- In einem Netzwerk aus mehreren Websites entscheidet jede Website für sich. Eine Vorbereitung auf einer Website betrifft nur deren Daten.
- Wird das Plugin im selben Aufruf deaktiviert und gelöscht (WP-CLI: `wp plugin uninstall --deactivate`), läuft die Bibliothek in diesem Aufruf noch. Ihr Speicher bleibt dann stehen (vier leere Tabellen). Über die Oberfläche von WordPress sind Deaktivieren und Löschen immer zwei Aufrufe.
- Auf einer PHP-Version unter 8.3 tut die Deinstallation nichts. Dort ist das Plugin nie gelaufen.
- Wer künftig etwas Neues dauerhaft speichert (eine Einstellung, Dateien, Angaben an Konten), erweitert die Entfernung im selben Paket.

### 5. Richtig ohne pünktliche Hintergrundläufe

- Ob etwas erlaubt, gültig oder abgelaufen ist, entscheidet der Aufruf selbst aus den gespeicherten Tatsachen und der aktuellen Zeit. Eine befristete Vertretung gilt ab ihrem Ende nicht mehr, auch wenn nie ein Hintergrundlauf sie „abgeschaltet“ hat. Ein gelöschtes Konto hat keinen Zugriff, auch wenn der tägliche Abgleich noch nicht gelaufen ist.
- Ein Hintergrundlauf holt nur nach, was schon entschieden und gespeichert ist: Er stellt gespeicherte Ereignisse zu und räumt auf. Kommt er spät, kommt die Zustellung spät; falsch wird dadurch nichts, und nichts wird doppelt zugestellt.
- Code, der entscheidet oder speichert (`src/Application`, `src/Domain`), kennt die Warteschlange nicht.
- Jede Stelle, die einen Hintergrundlauf plant, steht in einer Liste im Architekturtest, zusammen mit dem Satz, was geschieht, wenn der Lauf nie kommt. Eine neue Stelle lässt den Test scheitern, bis sie dort eingetragen ist.
- Der Website-Zustand meldet, wenn Hintergrundläufe überfällig sind und wie viele Ereignisse seit wann warten.
- Ein Ereignis wird zugestellt, solange es nicht zugestellt ist: Nach fünf gescheiterten Versuchen in Folge wird es zurückgestellt, und der tägliche Wartungslauf gibt ihm jeden Tag einen weiteren Versuch. So ruft eine dauerhafte Störung den Empfänger nicht alle fünf Minuten auf, und nichts bleibt für immer liegen (Befund ZD-01 der Zweitprüfung, 15.12.2026).
- Ereignisse einer Organisation, die nicht aktiv ist, werden zurückgehalten und zugestellt, sobald sie wieder aktiv ist. Der Website-Zustand zählt sie getrennt (Befund ZD-02).

## Grenzen

- Geprüft ist das alles auf Wegwerf-Installationen (lokal und in der CI), nicht auf der Testseite `orgavela.com` und nicht auf dem Hoster.
- Die Oberfläche des Schalters ist schlicht: ein Link, eine Rückfrage, ein Hinweis. Eine eigene Einstellungsseite gibt es in dieser Version nicht.
- Es gibt keine Vorlage für Übersetzer (`.pot`). Wer eine weitere Sprache beisteuert, legt eine Datei nach dem Muster der deutschen an.
- Texte in E-Mails, Formularen und Exporten gibt es auf `main` noch nicht. Sie kommen mit ihren Paketen und fallen dann unter denselben Test.
- Für das Plugin-Verzeichnis von WordPress.org (Paket WP-A) gilt dort: Die Textdomain muss dem Kurznamen im Verzeichnis entsprechen, Übersetzungen kommen über translate.wordpress.org, und der Aufruf `load_plugin_textdomain()` gilt als überflüssig. Kurzname und dieser Aufruf werden mit WP-A entschieden; die Texte selbst müssen dafür nicht mehr angefasst werden.

## Kompatibilität, Migration, Abnahme

- Keine Änderung am Datenmodell, keine Migration. Eine neue Einstellung, `uop_remove_data_until`, existiert nur, solange eine Entfernung vorbereitet ist.
- Die Schnittstelle `JobQueue` hat statt `unschedule( $hook )` jetzt `clear()`.
- Abnahme durch Tests: `tests/Unit/TranslationTest.php`, `tests/Unit/ArchitectureTest.php` (Liste der Hintergrundläufe, Liste der Einstellungen), `tests/Integration/FoundationsTest.php`, `tests/Integration/RemovalTest.php`, `tests/Integration/QueueDeliveryTest.php` (Deaktivieren), `tests/multisite.php` (Entfernung je Website) und der CI-Job am gebauten Paket: deutsche Texte aus dem Paket, Löschen behält alles, erneute Installation arbeitet weiter, vorbereitete Entfernung hinterlässt nichts.

## Umkehr

- **Löschen soll die Daten immer mitnehmen:** In `DataRemoval::uninstall()` die Prüfung der Vorbereitung entfernen. Davon wird abgeraten, solange das Plugin von Hand ersetzt wird.
- **Andere Frist:** Konstante `DataRemoval::WINDOW`.
- **Anderes Recht für den Schalter:** Konstante `RemovalSwitch::RIGHT`.
- **Englische Rollennamen auch auf deutschen Websites:** die fünf Einträge aus der deutschen Datei und den Filter in `Bootstrap::register_hooks()` entfernen.
- **Eigene Datei für eine deutsche Variante:** Datei `languages/uop-core-<Sprache>.l10n.php` beilegen; sie hat Vorrang vor der gemeinsamen.

## Nachtrag vom 15. Dezember 2026 (Roadmap-Paket 0.3-B)

Seit Paket 0.3-B legt das Plugin Beiträge an: die Texte der Veranstaltungen ([ADR 317](adr-317-veranstaltungen.md)). Für sie gilt dieselbe Regel wie für alles andere.

- Löschen des Plugins ohne vorbereitete Entfernung lässt die Beiträge stehen. Ohne das Plugin zeigt WordPress sie nicht an; nach einer erneuten Installation sind sie wieder da.
- Die vollständige Entfernung löscht die Beiträge der Veranstaltungen endgültig, in jedem Status, mit ihren früheren Fassungen und ihren eigenen Feldern. Der Hinweistext vor der Bestätigung nennt die Veranstaltungen.
- Bilder, die für eine Veranstaltung hochgeladen wurden, bleiben in der Mediathek. Sie sind Dateien der Website und können an anderer Stelle verwendet sein.
- Verweigert etwas anderes auf der Website das Löschen eines einzelnen Beitrags, wird er übergangen und der Rest entfernt. Jeder Beitrag wird genau einmal versucht; die Entfernung endet immer.
- Die Regel „eine Veranstaltung mit Anmeldungen bleibt“ gilt für die vollständige Entfernung nicht: Sie löscht auch diese Veranstaltungen, auch wenn sie im selben Aufruf läuft, in dem das Plugin ausgeschaltet wurde und seine Regeln noch wirken.
- Mit entfernt werden, was sich Konten über die Bildschirme der Veranstaltungen gemerkt haben (zugeklappte und ausgeblendete Kästen, ihre Reihenfolge), und die gespeicherten Adressregeln der Website. WordPress baut die Adressregeln beim nächsten Aufruf neu, ohne Veranstaltungen.
- Die Einstellung `uop_rewrite_version` gehört zur Liste der Einstellungen, die mit entfernt werden.
