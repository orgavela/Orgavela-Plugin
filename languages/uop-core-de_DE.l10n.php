<?php
// German translation of UOP Core. One entry per text of the plugin; a test compares this list with the code.
// WordPress reads this format directly (since 6.5); no compiled file is needed.
return array(
	'domain'       => 'uop-core',
	'language'     => 'de_DE',
	'plural-forms' => 'nplurals=2; plural=n != 1;',
	'messages'     => array(
		// Plugin list.
		'Foundation for organization-owned participant operations.' => 'Grundlage für die Verwaltung von Teilnehmenden, Anmeldungen und Veranstaltungen einer Organisation.',

		// Start and activation.
		'UOP Core requires PHP 8.3 or newer.' => 'UOP Core benötigt PHP 8.3 oder neuer.',
		'UOP Core dependencies are missing. Install the complete release package.' => 'UOP Core fehlen mitgelieferte Bibliotheken. Bitte das vollständige Paket der Veröffentlichung installieren.',
		'UOP Core dependencies are missing.' => 'UOP Core fehlen mitgelieferte Bibliotheken.',
		'UOP Core cannot be activated for a whole network. Activate it on a single site instead.' => 'UOP Core kann nicht für ein ganzes Netzwerk aktiviert werden. Bitte auf einer einzelnen Website aktivieren.',
		'UOP Core migration failed. Check the environment and migration state in Site Health before retrying.' => 'Die Migration von UOP Core ist fehlgeschlagen. Vor einem neuen Versuch bitte Umgebung und Migrationsstand unter „Website-Zustand“ prüfen.',
		'UOP Core has brought its database tables up to date. The plugin is available from the next page view on.' => 'UOP Core hat seine Datenbanktabellen auf den aktuellen Stand gebracht. Das Plugin steht ab dem nächsten Seitenaufruf zur Verfügung.',
		'UOP Core requires WordPress 6.9+, PHP 8.3+, MySQL 8.0+ or MariaDB 10.11+ through the standard database driver, InnoDB and utf8mb4. Failed checks: ' => 'UOP Core benötigt WordPress 6.9+, PHP 8.3+, MySQL 8.0+ oder MariaDB 10.11+ über den Standard-Datenbanktreiber, InnoDB und utf8mb4. Nicht bestandene Prüfungen: ',
		'UOP Core migration is incomplete. Check Site Health and retry after resolving the failure.' => 'Die Migration von UOP Core ist unvollständig. Bitte unter „Website-Zustand“ nachsehen und nach Behebung der Ursache erneut versuchen.',
		'UOP Core is not running: the database was written by a newer version of UOP Core than the one installed. Install the newer version of the plugin. Nothing was changed.' => 'UOP Core läuft nicht: Die Datenbank wurde von einer neueren Version von UOP Core geschrieben, als installiert ist. Bitte die neuere Version des Plugins installieren. Es wurde nichts verändert.',

		// Site Health: database tables.
		'Migration state: %1$s. Step: %2$s. Table: %3$s. Reason: %4$s. Error type: %5$s. Error code: %6$d. Attempts: %7$d. Last failure (UTC): %8$s. Next automatic attempt (UTC): %9$s.' => 'Migrationsstand: %1$s. Schritt: %2$s. Tabelle: %3$s. Grund: %4$s. Fehlertyp: %5$s. Fehlercode: %6$d. Versuche: %7$d. Letzter Fehlschlag (UTC): %8$s. Nächster automatischer Versuch (UTC): %9$s.',
		'UOP Core requires schema and data version %1$d with all %2$d tables. Installed schema version: %3$d. A failed migration is retried automatically with a growing delay, and only in the administration, by WP-CLI or in a background run. To retry at once after resolving the cause, deactivate and activate the plugin.' => 'UOP Core benötigt Schema- und Datenversion %1$d mit allen %2$d Tabellen. Installierte Schemaversion: %3$d. Eine fehlgeschlagene Migration wird automatisch mit wachsendem Abstand wiederholt, und zwar nur im Backend, über WP-CLI oder in einem Hintergrundlauf. Für einen sofortigen neuen Versuch nach Behebung der Ursache das Plugin deaktivieren und wieder aktivieren.',
		'UOP Core schema is current' => 'Die Datenbanktabellen von UOP Core sind aktuell',
		'UOP Core migration requires attention' => 'Die Migration von UOP Core braucht Aufmerksamkeit',

		// Site Health: background queue.
		'The queue library (Action Scheduler) is not loaded. Events are stored but not delivered. Install the complete release package of UOP Core.' => 'Die Warteschlangen-Bibliothek (Action Scheduler) ist nicht geladen. Ereignisse werden gespeichert, aber nicht zugestellt. Bitte das vollständige Paket der Veröffentlichung von UOP Core installieren.',
		'An outdated copy of the queue library is running (version %1$s, required: %2$s or newer). Another plugin loads it before UOP Core. Events are stored but not delivered.' => 'Es läuft eine veraltete Kopie der Warteschlangen-Bibliothek (Version %1$s, benötigt: %2$s oder neuer). Ein anderes Plugin lädt sie vor UOP Core. Ereignisse werden gespeichert, aber nicht zugestellt.',
		'Queue library: Action Scheduler %1$s, %2$s.' => 'Warteschlangen-Bibliothek: Action Scheduler %1$s, %2$s.',
		'the copy shipped with UOP Core' => 'die mit UOP Core gelieferte Kopie',
		'a newer or equal copy shipped with another plugin' => 'eine gleich neue oder neuere Kopie aus einem anderen Plugin',
		'The queue library has not finished starting in this request.' => 'Die Warteschlangen-Bibliothek ist in diesem Aufruf noch nicht fertig gestartet.',
		'UOP Core is not running in this request, so its events cannot be counted. See the UOP Core schema test.' => 'UOP Core läuft in diesem Aufruf nicht, deshalb können seine Ereignisse nicht gezählt werden. Siehe die Prüfung der Datenbanktabellen von UOP Core.',
		'The recurring check for undelivered events is not planned. It is planned again with the next page view in the administration.' => 'Die wiederkehrende Prüfung auf nicht zugestellte Ereignisse ist nicht eingeplant. Sie wird mit dem nächsten Seitenaufruf im Backend wieder eingeplant.',
		'Background runs are late: the check for undelivered events was due at %s (UTC).' => 'Hintergrundläufe sind verspätet: Die Prüfung auf nicht zugestellte Ereignisse war um %s (UTC) fällig.',
		'On this site WordPress does not start background runs on page views (DISABLE_WP_CRON is set). They start only when a timer of the host calls wp-cron.php; it should do so at least every five minutes.' => 'Auf dieser Website startet WordPress Hintergrundläufe nicht bei Seitenaufrufen (DISABLE_WP_CRON ist gesetzt). Sie starten nur, wenn ein Zeitgeber des Hosters wp-cron.php aufruft; das sollte mindestens alle fünf Minuten geschehen.',
		'On this site background runs start when a page is visited or when a timer calls wp-cron.php.' => 'Auf dieser Website starten Hintergrundläufe, wenn eine Seite besucht wird oder ein Zeitgeber wp-cron.php aufruft.',
		'Next check for undelivered events: %s (UTC).' => 'Nächste Prüfung auf nicht zugestellte Ereignisse: %s (UTC).',
		'The check for undelivered events is due or running now.' => 'Die Prüfung auf nicht zugestellte Ereignisse ist fällig oder läuft gerade.',
		'Events waiting for delivery: %1$d. Oldest since (UTC): %2$s.' => 'Ereignisse, die auf Zustellung warten: %1$d. Ältestes seit (UTC): %2$s.',
		'none' => 'keines',
		'Events have been waiting for more than 15 minutes. Either background runs do not start, or delivery keeps failing.' => 'Ereignisse warten seit mehr als 15 Minuten. Entweder starten keine Hintergrundläufe, oder die Zustellung schlägt immer wieder fehl.',
		'Events set aside after %2$d failed delivery attempts: %1$d. They are tried again once a day.' => 'Nach %2$d fehlgeschlagenen Zustellversuchen zurückgestellte Ereignisse: %1$d. Sie werden einmal täglich erneut versucht.',
		'Events of organizations that are not active: %d. They are delivered when the organization is active again.' => 'Ereignisse von Organisationen, die nicht aktiv sind: %d. Sie werden zugestellt, sobald die Organisation wieder aktiv ist.',
		'The queue could not be inspected. Error type: %s.' => 'Die Warteschlange konnte nicht geprüft werden. Fehlertyp: %s.',
		'Last error in a callback after saving (the saved data is not affected): type %1$s, code %2$d.' => 'Letzter Fehler in einer Folgeaktion nach dem Speichern (die gespeicherten Daten sind nicht betroffen): Typ %1$s, Code %2$d.',
		'UOP Core background queue is working' => 'Die Hintergrund-Warteschlange von UOP Core arbeitet',
		'UOP Core background queue needs a look' => 'Die Hintergrund-Warteschlange von UOP Core sollte angesehen werden',
		'UOP Core cannot deliver events' => 'UOP Core kann keine Ereignisse zustellen',

		// Roles.
		'UOP Org Manager' => 'UOP Organisationsleitung',
		'UOP Event Manager' => 'UOP Veranstaltungsleitung',
		'UOP Staff' => 'UOP Mitarbeit',
		'UOP Viewer' => 'UOP Lesezugriff',
		'UOP Participant' => 'UOP Teilnehmende',

		// Full removal.
		'Full removal' => 'Vollständig entfernen',
		'The full removal of UOP Core is prepared until %s. If the plugin is deactivated and deleted before that time, everything it has stored on this website is deleted with it and cannot be restored. After that time, deleting the plugin keeps the data again.' => 'Die vollständige Entfernung von UOP Core ist bis %s vorbereitet. Wird das Plugin vor dieser Uhrzeit deaktiviert und gelöscht, wird alles mitgelöscht, was es auf dieser Website gespeichert hat, und lässt sich nicht wiederherstellen. Danach bleiben die Daten beim Löschen des Plugins wieder erhalten.',
		'Take back' => 'Zurücknehmen',
		'Deleting UOP Core keeps all of its data: the plugin can be installed again and goes on where it stopped.' => 'Beim Löschen von UOP Core bleiben alle seine Daten erhalten: Das Plugin kann wieder installiert werden und arbeitet dort weiter, wo es aufgehört hat.',
		'A full removal also deletes everything UOP Core has stored on this website: its database tables with people, registrations, consents and the audit log, its settings, its roles and rights and its background jobs. User accounts stay. This cannot be undone. Make a backup first if the data may still be needed.' => 'Eine vollständige Entfernung löscht zusätzlich alles, was UOP Core auf dieser Website gespeichert hat: seine Datenbanktabellen mit Personen, Anmeldungen, Einwilligungen und dem Änderungsprotokoll, seine Einstellungen, seine Rollen und Rechte und seine Hintergrundaufgaben. Benutzerkonten bleiben bestehen. Das lässt sich nicht rückgängig machen. Bitte vorher eine Sicherung anlegen, falls die Daten noch gebraucht werden könnten.',
		'After the confirmation the plugin has to be deactivated and deleted within %d minutes. Nothing is removed before that, and nothing once the time has passed.' => 'Nach der Bestätigung muss das Plugin innerhalb von %d Minuten deaktiviert und gelöscht werden. Vorher wird nichts entfernt, und nach Ablauf der Zeit auch nicht.',
		'Prepare the full removal' => 'Vollständige Entfernung vorbereiten',
		'Cancel' => 'Abbrechen',
		'You are not allowed to prepare the removal of the data of UOP Core.' => 'Keine Berechtigung, die Entfernung der Daten von UOP Core vorzubereiten.',

		// Events: the post type.
		'Events' => 'Veranstaltungen',
		'Event' => 'Veranstaltung',
		'Add event' => 'Veranstaltung hinzufügen',
		'Edit event' => 'Veranstaltung bearbeiten',
		'New event' => 'Neue Veranstaltung',
		'View event' => 'Veranstaltung ansehen',
		'Search events' => 'Veranstaltungen durchsuchen',
		'No events found.' => 'Keine Veranstaltungen gefunden.',
		'No events found in the trash.' => 'Keine Veranstaltungen im Papierkorb gefunden.',
		'All events' => 'Alle Veranstaltungen',
	),
);
