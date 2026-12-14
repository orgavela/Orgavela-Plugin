# E4 – Unabhängige Sicherheits- und Datenintegritätsprüfung (UOP Core / OrgaVela)

Prüfer: unabhängiger Sicherheitsprüfer (ohne Kenntnis der paketweisen Prüfergebnisse).
Worktree: `/tmp/claude-0/s/740749799079/scratchpad/wt/e4stack`, HEAD `8631d5e` (Merge PR #82) plus die im Index vorgemerkten Dateien des Probezusammenbaus.
Datum: 2026-12-14. Docker-Suffix: `e4sec`. Es wurde nichts committet, nichts gepusht, kein Produktcode geändert.

## 1. Was geprüft wurde

### 1.1 Ausgeführt und beobachtet

| Befehl / Probe | Ergebnis |
|---|---|
| `php vendor/bin/phpstan analyse --memory-limit=1G --no-progress` | `[OK] No errors` |
| `php vendor/bin/phpunit` (Unit) | 33 Tests, 5358 Assertions, OK |
| Gesamte Integrationssuite über `uop-itest.sh … mariadb:10.11 e4sec` (WordPress 7.2, PHP 8.3.37), danach Aktivieren/Deaktivieren | 148 Tests (141 vorhandene + 7 eigene zu diesem Zeitpunkt), 1808 Assertions, 0 Fehler, 6 Notices; Aktivieren und Deaktivieren erfolgreich |
| Eigene Probe `tests/Integration/ZzSecProbeTest.php` (9 Tests, `--filter ZzSecProbe`) | 9 Tests, 102 Assertions, OK; jede Probe gibt die beobachteten Werte als `PROBE …`-Zeile aus |
| `php tests/Fixtures/m4-capacity-stress.php` (vorhandenes Skript, im Harness) | `PASS: 50 real parallel PHP workers, exactly 1 confirmed claim, 49 waitlisted` |
| Eigene Probe `php tests/Fixtures/zzsec-guest-race.php` (30 gleichzeitige Gastanfragen von einer Adresse) | 30 von 30 angenommen, Grenze laut Code 6 (zweimal gelaufen, gleiches Bild) |
| Lokales Skript gegen `CsvStreamEncoder::cell` (mehrere Eingaben) | alle ASCII-Formelanfänge und unsichtbaren Präfixe werden entschärft |
| Lokales Skript gegen die Prüfung von Bedingungen (`ConditionEngine`) und Formularentwürfen (`FormSchema::validate_draft`) | Tiefe, Knotenzahl, unbekannte Operatoren/Quellen/Schlüssel, 101 Felder, unbekannte Feldtypen werden abgelehnt |
| Diverse `grep`-Läufe (zusammengesetztes SQL, JS-Senken, Aufrufer von Diensten, Eingabequellen, Nonce-Prüfungen) | im Text jeweils benannt |

Protokolle der Läufe: `/tmp/claude-0/s/740749799079/scratchpad/e4sec/final-probes.log` (abschließender Gesamtlauf der Proben), `/tmp/claude-0/s/740749799079/scratchpad/e4sec/run6-full.log` (gesamte Suite).

Die Proben verwenden echte REST-Verteilung (`rest_do_request`), echte Datenbank und für die Rechteprüfung dieselbe Funktion wie das Produkt (`user_can`, vgl. `src/Core/IdentityModule.php:80`). Befund 1 wurde zusätzlich mit der vollständigen Produktverdrahtung (`ServiceContainer`, alle Module, `Kernel`, vom Plugin selbst registrierte REST-Routen) wiederholt.

### 1.2 Nur gelesen

Gelesen wurden alle Dateien unter `src/REST/`, `src/Admin/`, `src/Blocks/`, `src/Application/` (Policy, Registration, Consent, Identity, Privacy, Export, Communication, Query, Form, Event), die zugehörigen Repositories unter `src/Infrastructure/Database/`, die Worker unter `src/Infrastructure/Queue/`, `src/Core/*Module.php`, `Bootstrap.php`, `uop-core.php`, `schema/manifest.json` sowie die JavaScript-Dateien unter `assets/` (letztere gezielt nach DOM-Senken und Nonce-Verwendung durchsucht, nicht Zeile für Zeile).

### 1.3 Wichtige Einschränkung zur Erreichbarkeit

Per `grep` belegt: `EventService::configure`, `RegistrationConfigurationService::bind`, `CapacityAllocationService::create_general_bucket`, `EventService::add_occurrence`, `AssignmentService`, `DelegationService`, `AccountLinkService`, `CapacityLifecycleService::offer_next` und `expire_offer` haben in `src/` keinen Aufrufer (kein REST-Weg, kein Admin-Bildschirm). Kein Produktcode setzt `event_settings.visibility` auf `public`, `require_email_verification`, Anmeldefenster oder Teilnahmebedingungen (einzige Schreibstelle: `default_form_id`). Die Voraussetzungen meiner Proben (konfigurierte Veranstaltung, Rollenzuweisung, Kontoverknüpfung, Vertretung) wurden deshalb wie in den vorhandenen Tests über Dienste bzw. Repositories hergestellt. Die Befunde betreffen die REST- und Dienstschicht, wie sie ausgeliefert würde; über die Oberfläche allein sind einige Abläufe derzeit gar nicht erreichbar.

## 2. Befunde

### 1. Lesende Rolle „Viewer“ kann Anmeldungen anlegen, stornieren und Einwilligungen für Dritte erteilen und widerrufen
- **Schwere:** hoch
- **Datei:Zeile:** `src/Application/Policy/PolicyService.php:57` und `:59` (`registration.create` und `registration.cancel` hängen an `uop_view_registrations`); Auswirkung in `src/Application/Registration/RegistrationService.php:174`, `src/Application/Registration/CapacityLifecycleService.php:100`, `src/Application/Registration/RegistrationTransitionService.php:71`, `src/Application/Consent/ConsentRecordService.php:86-93` und `:151`, `src/REST/M6OperationsController.php:94-98`; Oberfläche: `src/Application/Query/M6AdminReadService.php:127`, `assets/m6-admin.js:218`.
- **Angriffsweg:** Ein Konto mit der WordPress-Rolle `uop_viewer` (laut Rollenmatrix der Spezifikation nur „view people“ und „view registrations“) und einer Organisationszuweisung ruft `POST /uop/v1/registrations` mit einer beliebigen fremden Personen-ID auf und meldet diese Person an; ein Einwilligungsfeld wird dabei als „granted“ im Kontext „manager“ gespeichert, ohne Erklärung oder Nachweis. Dasselbe Konto storniert über `POST /registrations/{id}/cancel` eine bereits akzeptierte Anmeldung (der Platz wird frei) und widerruft über `POST /consents/{id}/withdrawals` fremde Einwilligungen. Die Verwaltungsliste liefert dem Viewer dazu `can_cancel: true`, die Schaltfläche wird also angezeigt. Dasselbe gilt für die Rolle „Staff“, die ebenfalls nur `uop_view_registrations` besitzt.
- **Nachweis (ausgeführt):** `ZzSecProbeTest::test_probe_f1_viewer_role_write_paths` und `::test_probe_f9_real_kernel_viewer_write_paths` (Produktverdrahtung). Beobachtet: Anlegen für fremde Person 201; Einwilligungszeile `decision=granted, auth_context=manager, actor_user_id=<Viewer>`; Widerruf 201; Stornierung 200, Status `accepted` → `cancelled`, bestätigte Platzbelegungen 1 → 0. Gegenproben halten: Ablehnen 409, Platzvergabe 404, Audit 403, Export 403, Umbenennen 409.
- **Vorschlag:** Im Manager-Zweig der Policy eigene schreibende Rechte verlangen (z. B. Anlegen/Stornieren durch Personal nur mit `uop_review_registrations` oder einem neuen `uop_manage_registrations`; Einwilligung im Namen Dritter nur mit `uop_manage_privacy` plus Pflichtbegründung). Selbst- und Vertreterpfad unverändert lassen. Negativtests je Rolle aus der Rollenmatrix ergänzen.

### 2. Öffentliche Gastanmeldung: Begrenzung umgehbar, keine Dublettenprüfung, keine Bereinigung
- **Schwere:** mittel
- **Datei:Zeile:** `src/REST/RegistrationController.php:211-220` (Zähler: lesen, prüfen, schreiben ohne Sperre; Schlüssel nur Adresse + Veranstaltung), `src/Application/Registration/RegistrationService.php:124-127` (jede Einsendung legt eine neue Person „Guest“ an, dadurch greift die Dublettenprüfung in Zeile 193 nie), `src/Infrastructure/Database/RetentionRepository.php:68-88` und `:102-150` (nur stornierte/abgelehnte Anmeldungen werden erfasst).
- **Angriffsweg:** Ohne Anmeldung schickt ein Angreifer viele Gastanmeldungen gleichzeitig; alle lesen denselben Zählerstand und werden angenommen. Jede Einsendung erzeugt Person, Anmeldung, Antwort-Schnappschuss und eine Bestätigungsmail an eine frei wählbare Adresse; es gibt keine Grenze je Empfänger und keine Gesamtgrenze, ein Adresswechsel setzt die Grenze ohnehin zurück. Unbestätigte Datensätze bleiben dauerhaft im Status `submitted` liegen. Voraussetzung: Gastmodus eingeschaltet (Filter `uop_guest_verification_enabled`, Standard aus), Veranstaltung öffentlich mit E-Mail-Bestätigung.
- **Nachweis (ausgeführt):** `tests/Fixtures/zzsec-guest-race.php`: 30 gleichzeitige Anfragen von einer Adresse → 30 × 202, 30 Anmeldungen, Zählerstand danach 3 bzw. 4, anschließend weitere 2–3 angenommen (insgesamt 32–33 statt 6). `ZzSecProbeTest::test_probe_f2_…`: nacheinander 6 × 202, dann 429; zweite Adresse wieder 6 × 202; 12 Anmeldungen, 12 Personen „Guest“, 12 Mails an dieselbe unbestätigte Adresse in der Warteschlange; Aufbewahrungslauf: 0 von 12 Personen löschbar, 0 Schnappschüsse erfasst.
- **Vorschlag:** Zähler atomar führen (eine `INSERT … ON DUPLICATE KEY UPDATE`-Zeile oder Sperre), zusätzlich je Empfängeradresse und je Veranstaltung gesamt begrenzen; je Veranstaltung und Kontaktadresse höchstens eine offene Gastanmeldung; unbestätigte Gastanmeldungen nach Ablauf der 24 Stunden automatisch stornieren und in die Aufbewahrungsregeln aufnehmen. Hinter einem Reverse-Proxy teilen sich sonst alle Besucher eine Adresse (nur gelesen).

### 3. Warteliste ohne Automatik: abgelaufene Angebote halten Plätze, Nachrücken findet nicht statt
- **Schwere:** mittel (Datenintegrität und Verfügbarkeit; kein Angriff nötig)
- **Datei:Zeile:** `src/Application/Registration/CapacityLifecycleService.php:133` (`offer_next`), `:373` (`expire_offer`), `:418-431` (Ereignis `capacity.promotion_requested` ohne Abnehmer), `:347` (öffentliche Annahme nur für Gäste; `accept_offer` in Zeile 280 ohne Aufrufer), `src/Infrastructure/Database/CapacityRepository.php:107-115` (gehaltene Plätze zählen als belegt, Ablaufzeit wird nicht berücksichtigt).
- **Angriffsweg:** Nach einer Stornierung rückt niemand nach, weil nichts `offer_next` aufruft. Wird ein Angebot doch erzeugt und läuft ab, bleibt der gehaltene Platz belegt, bis jemand `expire_offer` aufruft – dafür gibt es weder Zeitplan noch Bedienweg. Ein Wartender, der sein Angebot einfach verfallen lässt, blockiert so den Platz für alle Nachfolgenden. Angemeldete Mitglieder haben zudem keinen Weg, ein Angebot anzunehmen.
- **Nachweis (ausgeführt):** `ZzSecProbeTest::test_probe_f5_expired_offer_blocks_seat`: nach Stornierung bleiben B und C `waitlisted`, 0 Angebote; nach manuellem Angebot und Ablauf: Kapazität 1, belegt 1, nächstes Angebot `null`, Annahme „Offer expired or unavailable“, B bleibt `offered`, C `waitlisted`. Fehlende Aufrufer per `grep` belegt.
- **Vorschlag:** Geplante Aufgabe für Ablauf und Nachrücken (Action Scheduler ist vorhanden), Abnehmer für `capacity.promotion_requested`, Annahmeweg für angemeldete Nutzer, Bedienweg für Verantwortliche.

### 4. WordPress-Redakteure ohne UOP-Recht können Veranstaltungen sperren und endgültig löschen
- **Schwere:** mittel
- **Datei:Zeile:** `src/Core/EventModule.php:45` (`capability_type => 'post'`, dazu `show_in_rest` in Zeile 42); kein Hook auf Löschen oder Statuswechsel in `src/`.
- **Angriffsweg:** Ein Konto mit der Standardrolle „Redakteur“ (kein einziges `uop_*`-Recht) setzt über die WordPress-eigene REST-Route oder den Editor eine Veranstaltung auf Entwurf oder löscht sie endgültig. Danach scheitern neue Anmeldungen und Platzentscheidungen; nach dem Löschen bleiben Anmeldungen, Einstellungen und bestätigte Plätze als Waisen zurück. Das Recht `uop_manage_events` wird so umgangen.
- **Nachweis (ausgeführt):** `ZzSecProbeTest::test_probe_f7_wp_editor_controls_event_posts`: `POST /wp/v2/uop_event/{id}` mit `status=draft` → 200; danach neue Anmeldung 409, Platzvergabe 409. `DELETE …?force=true` → 200; Beitrag weg, 2 Anmeldungen und 1 bestätigter Platz bleiben bestehen.
- **Vorschlag:** Eigene Fähigkeiten für den Beitragstyp (`capability_type => 'uop_event'` mit Zuordnung auf `uop_manage_events`), Löschen sperren oder sauber abwickeln, solange aktive Anmeldungen bestehen.

### 5. Bestätigungs- und Angebots-Token liegen im Klartext in der Mailtabelle
- **Schwere:** niedrig
- **Datei:Zeile:** `src/Application/Registration/GuestVerificationDeliveryService.php:102-129`, `src/Application/Registration/WaitlistOfferDeliveryService.php:73-92`, `src/Infrastructure/Database/EmailMessageRepository.php:70-95` und `:133-141` (Inhalte werden nach Versand nicht geleert).
- **Angriffsweg:** Auf der Anmeldung steht nur der Hash, in `uop_email_messages.body_text` und `body_html` aber der vollständige Link. Wer die Datenbank lesen kann (Sicherung, anderes Plugin, SQL-Lücke an anderer Stelle), bestätigt damit fremde Gastanmeldungen oder nimmt Angebote an.
- **Nachweis (ausgeführt):** `ZzSecProbeTest::test_probe_f3_…`: nach Zustellung (Status `accepted`) steht der Token weiter in beiden Feldern, passt zum gespeicherten Hash und bestätigt die Anmeldung (202, `email_verified_at` gesetzt). Der vorhandene Test `M610EndToEndTest` liest den Angebots-Token ebenfalls aus `body_text`.
- **Vorschlag:** Token-Platzhalter erst beim Versand einsetzen oder Inhalte nach erfolgreicher Zustellung bzw. Ablauf leeren; Wiederholungsversand dann mit neuem Token.

### 6. Bestätigung einer Gastanmeldung lässt sich von Dritten sperren
- **Schwere:** niedrig
- **Datei:Zeile:** `src/REST/RegistrationController.php:363-369` (Zähler nur je Anmeldungs-ID, 10 Versuche in 15 Minuten).
- **Angriffsweg:** Wer die Anmeldungs-ID kennt (sie steht nur im Mail-Link), sendet zehn falsche Token und sperrt den echten Empfänger aus; wiederholt bis zum Ablauf nach 24 Stunden verhindert das die Bestätigung ganz, eine neue Mail wird nie ausgestellt.
- **Nachweis (ausgeführt):** `test_probe_f3_…`: 10 falsche Token → 10 × 202; richtiger Token danach 429, Anmeldung unbestätigt.
- **Vorschlag:** Fehlversuche je Adresse und ID zählen, gültige Token nicht blockieren (Hash-Vergleich vor der Sperre).

### 7. Sichtbarkeit der Veranstaltung wird für angemeldete Nutzer nicht geprüft
- **Schwere:** niedrig
- **Datei:Zeile:** `src/Application/Registration/RegistrationService.php:162` und `:165` (Passwortschutz und Sichtbarkeit nur im Gastzweig).
- **Angriffsweg:** Ein angemeldeter Teilnehmer, der die ID einer nicht öffentlichen Veranstaltung kennt, meldet sich über `POST /registrations` an, obwohl Block und Lesedienst die Veranstaltung verbergen. Die ID ist eine zufällige UUID.
- **Nachweis:** Sichtbarkeit ausgeführt (`test_probe_f6_…`: `self_register_private_event` → 201); Passwortschutz nur gelesen.
- **Vorschlag:** Sichtbarkeit und Passwortschutz im gemeinsamen Zweig prüfen oder ausdrücklich als Einladungsmodell festlegen.

### 8. Sensitivitätsgrenze der Zuweisung gilt nicht für den Namen
- **Schwere:** niedrig
- **Datei:Zeile:** `src/Application/Query/M6ReadService.php:167-177` (Name ohne Feldprüfung; andernorts als „personal“ eingestuft, z. B. `M6AdminReadService.php:76`).
- **Angriffsweg:** Eine Zuweisung mit Grenze „public“ sieht trotzdem die Namen aller Personen der Organisation, auch von Minderjährigen.
- **Nachweis (ausgeführt):** `test_probe_f8_…`: Viewer mit Grenze `public` erhält `display_name` einzeln und in `/admin/people`; die E-Mail-Adresse bleibt verborgen.
- **Vorschlag:** Namen durch dieselbe Feldprüfung leiten oder die Grenze als Mindestwert „personal“ für Personenzugriff dokumentieren.

### 9. Personen-ID lässt sich auf Existenz prüfen
- **Schwere:** niedrig
- **Datei:Zeile:** `src/Application/Query/M6ReadService.php:208-215`.
- **Angriffsweg:** `GET /registrations?person_id=…` antwortet für eine fremde, vorhandene Person mit 200 und leerer Liste, für eine unbekannte ID mit 404.
- **Nachweis (ausgeführt):** `test_probe_f6_…`: 200 gegenüber 404.
- **Vorschlag:** In beiden Fällen dieselbe Antwort.

### 10. „Einladungscode“ für Vertretungsanträge ist die normale Personen-ID
- **Schwere:** niedrig
- **Datei:Zeile:** `src/Blocks/M6Blocks.php:264-272`, `src/Application/Identity/GuardianReviewService.php:83`.
- **Angriffsweg:** Die ID erscheint in REST-Antworten, in der Verwaltungsliste und im CSV-Export; wer sie kennt, kann einen Antrag stellen. Die Pflichtprüfung durch eine zweite Person fängt das ab.
- **Nachweis:** nur gelesen (die vorhandenen Tests zur Prüfung des Antrags liefen grün).
- **Vorschlag:** Eigener, einmaliger, ablaufender Code.

### 11. Löschung und Aufbewahrung lassen personenbezogene Inhalte stehen
- **Schwere:** niedrig
- **Datei:Zeile:** `src/Infrastructure/Database/PrivacyAccountGateway.php:202-241` (Löschlauf entfernt nur Profilwerte, Namen und Kontaktadresse), `src/Infrastructure/Database/RetentionRepository.php:68-88` und `:153-190`, `src/Infrastructure/Database/RegistrationRepository.php:208` (Antworten immer als „personal“ abgelegt, auch Gesundheitsangaben).
- **Angriffsweg:** Kein Angriff, sondern ein Datenschutzrisiko: Antworten laufender Anmeldungen, `registrations.contact_email`, Empfänger und Inhalte in `uop_email_messages` bleiben nach einer Löschanfrage bestehen; das Werkzeug meldet dies immerhin ausdrücklich als „zurückbehalten“.
- **Nachweis:** nur gelesen; der Teil zu unbestätigten Gastdaten ist in Befund 2 ausgeführt.
- **Vorschlag:** Aufbewahrungsklassen für Kontaktadresse und Mailinhalte, Sensitivität je Formularfeld.

**Gesamtzahl: 11 Befunde** (1 hoch, 3 mittel, 7 niedrig).

## 3. Geprüft und für solide befunden

Ausgeführt:
- Fremdzugriff zwischen Teilnehmern: fremde Anmeldung ansehen oder stornieren 404, fremde Person anmelden 409, fremde Einwilligungen 404, Verwaltungslisten 403, Audit 403, Kapazität 404, anonym 401 (`test_probe_f6_…`).
- Teilnehmer können eigene Anmeldungen nicht prüfen oder akzeptieren (409, Status unverändert); doppelte Anmeldung derselben Person 409.
- Vertretung: ohne Vertretung 409; Einwilligung durch Vertreter nur mit eigener Erklärung (422 ohne, 201 mit); veranstaltungsbezogene Vertretung gilt nicht für andere Veranstaltungen (409); Vertreter kann das Kind nicht umbenennen (409).
- Kapazität: 50 gleichzeitige Entscheidungen auf einen Platz ergeben genau eine Zusage.
- CSRF im Admin: Betriebsseite verwirft ungültige Nonce und verarbeitet nichts; Vertretungsprüfung bricht bei ungültiger Nonce und bei fehlendem Recht ab (`test_probe_g1_…`); der Einwilligungs-Editor ist durch einen vorhandenen Test abgedeckt.
- Token: gleichlautende Antwort (202, identischer Inhalt) für gültig, falsch, abgelaufen und wiederholt eingelöst – abgedeckt durch den vorhandenen Test `M610EndToEndTest` (in der grünen Gesamtsuite gelaufen); unbekannte Anmeldungs-ID ebenfalls 202 (eigene Probe). Die Erzeugung (`random_bytes(32)`, nur SHA-256-Hash an der Anmeldung, Vergleich mit `hash_equals`) ist nur gelesen.
- CSV-Schutz und Grenzen der Bedingungs- und Formularprüfung (lokale Skripte).

Nur gelesen:
- SQL durchgehend parametrisiert, Bezeichner über `%i`, Sortierrichtung aus fester Liste (`src/Infrastructure/Database/PageRequest.php:23`); keine Stelle mit zusammengesetzten Benutzerdaten gefunden.
- Mandant ist ausschließlich die serverseitige Option `uop_default_organization_id`; keine Anfrage kann eine Organisation wählen; alle gelesenen Repositories filtern auf `organization_id`.
- Jede REST-Route hat eine Berechtigungsprüfung; die Dienste prüfen die Policy zusätzlich selbst; unbekannte JSON-Schlüssel werden abgelehnt (`src/REST/BaseController.php:63`).
- Ausgabe in Blöcken und Admin-Seiten durchgehend maskiert; in `assets/*.js` keine `innerHTML`-artigen Senken.
- Datenbankfehler werden nicht mit Abfragetext protokolliert (`suppress_errors`), Ausnahmen tragen feste Texte; Audit und Ereignisse nur mit erlaubten Schlüsseln.
- Altersprüfung verlangt ein organisationsverwaltetes Geburtsdatum, das weder die Person noch der Vertreter ändern kann, und schlägt bei fehlendem Wert fehl; Profiländerung hat keinen Bedienweg.
- Export nur für den Auftraggeber, erneute Rechteprüfung bei Erstellung, Verarbeitung und Abruf, Ablage außerhalb des Webverzeichnisses.
- Datenschutz-Export und Löschung verweigern bei geteilten Adressen die automatische Zuordnung.

## 4. Nicht geprüft

- Nonce-Pflicht bei Cookie-Anmeldung an der REST-Schnittstelle: Aufgabe des WordPress-Kerns; die Proben rufen die Routen intern auf, ein echter HTTP-Abruf mit Cookie fand nicht statt.
- Browserverhalten der Bestätigungs- und Angebotsseiten und tatsächliche XSS-Darstellung – keine Browser-Tests erlaubt (die Seiten setzen laut Code `no-store`, nur gelesen).
- Echter Mailversand, Action Scheduler im Betrieb, Verhalten hinter Reverse-Proxy oder mit Objekt-Cache.
- MySQL 8 (nur MariaDB 10.11 gelaufen), Multisite.
- Abläufe, die keinen Bedienweg haben (siehe 1.3), wurden nur über Dienste geprüft.

## 5. Hinweise für den Auftraggeber

- Eigene, nicht committete Dateien im Worktree: `tests/Integration/ZzSecProbeTest.php`, `tests/Fixtures/zzsec-as-stub.php`, `tests/Fixtures/zzsec-guest-race.php`. Der Stub definiert `as_enqueue_async_action`, weil der Harness Action Scheduler bei inaktivem Plugin nicht lädt.
- Im Worktree liegt eine nicht vorgemerkte Änderung an `src/Infrastructure/Queue/OutboxDispatcher.php` (eine Zeile, `do_action( 'uop_scoped_domain_event', … )`, Zeitstempel 13:36 vor Beginn meiner Arbeit). Sie stammt nicht von mir; der Gastmail-Ablauf hängt an diesem Hook (einziger Abnehmer laut `grep`: `src/Core/M6Module.php:107`); was ohne die Zeile geschieht, habe ich nicht geprüft.
- Der Standardbefehl des Harness aktiviert das Plugin; WordPress versuchte dabei von sich aus eine Update-Abfrage bei wordpress.org, die fehlschlug (Warnung im Protokoll `run6-full.log`). Ich habe die Aktivierung danach nicht wiederholt.
- Funktionale Beobachtung ohne Sicherheitswirkung: Bei veranstaltungsbezogener Vertretung sieht der Elternteil das Kind weder im Portal noch als Person (404), kann dessen Anmeldung aber anlegen und einsehen.
