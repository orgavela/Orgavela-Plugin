# E6 – Bestandsaufnahme der Testseite (Roadmap-Paket 0.2-C)

**Stand:** 14.12.2026, abgelesen zwischen 19:49 und 19:51 Uhr UTC. **Belegstufe:** nur gelesen. Die Abschnitte 1 bis 7 beschreiben den vorgefundenen Zustand; was danach eingerichtet wurde, steht in Abschnitt 8.

**Weg:** Der Betreiber hat die Testseite über einen Connector zugänglich gemacht und dessen Nutzung zum Testen freigegeben (Projektregel vom 14.12.2026). Abgelesen wurden der Bericht des Website-Zustands von WordPress, die Liste der Plugins, die geplanten Ereignisse und die allgemeinen Einstellungen. Nicht festgehalten sind hier die Adresse des Administrators, das Präfix der Datenbanktabellen und Inhalte der Seite.

UOP Core ist auf der Testseite **nicht installiert**. Es gibt dort keine Tabelle des Plugins und keine Tabelle des Action Scheduler. Diese Bestandsaufnahme beschreibt also die Umgebung vor der ersten Installation.

## 1. Voraussetzungen des Plugins

| Verlangt | Abgelesen | Urteil |
|---|---|---|
| WordPress 6.9 oder neuer | 7.2, auf dem neuesten Stand | erfüllt |
| PHP 8.3 oder neuer | 8.3.37, 64 Bit, als `cgi-fcgi` | erfüllt |
| MySQL 8.0+ oder MariaDB 10.11+ | MariaDB 11.8.10 | erfüllt; dieselbe Hauptversion prüft die CI |
| Standard-Datenbanktreiber | `mysqli` mit `mysqlnd` 8.3.37 | erfüllt |
| Zeichensatz `utf8mb4` | `utf8mb4`, Sortierung `utf8mb4_unicode_520_ci` | erfüllt |
| keine Multisite | einzelne Website | erfüllt |
| HTTPS | aktiv | erfüllt |

Damit ist das Risiko K-16 für PHP-Version, Datenbank und Zeichensatz ausgeräumt, soweit es sich ohne Installation sagen lässt. Die frühere Sperre wegen `latin1` betraf eine andere, aufgegebene Instanz und trifft hier nicht zu. Ob jede Tabelle des Plugins mit dem richtigen Zeichensatz entsteht, prüft das Plugin bei der Aktivierung selbst; das Ergebnis gehört zur Abnahme.

## 2. Server und Grenzen

| Wert | Abgelesen |
|---|---|
| Webserver | Apache, Linux auf `aarch64` |
| Speichergrenze von PHP | 512 MB; WordPress selbst begnügt sich mit 40 MB, im Backend bis 512 MB |
| Höchste Laufzeit einer Anfrage | 360 Sekunden |
| Größte hochladbare Datei | 128 MB |
| Opcode-Cache | aktiv |
| Dauerhafter Objekt-Cache | keiner; der Hoster böte APCu, Redis und Memcached an |
| Seiten-Cache | nicht feststellbar, die Prüfung von WordPress lief in eine Zeitüberschreitung |
| Fehlersuche | `WP_DEBUG` aus, kein Fehlerprotokoll in Datei |
| Schreibrechte | WordPress-, Inhalts-, Plugin-, Theme- und Upload-Verzeichnis beschreibbar |
| Anfragen der Seite an sich selbst | möglich (Antwort 200) |
| Verbindung zu WordPress.org | möglich |

Das Installationspaket ist rund zwei Größenordnungen kleiner als die Upload-Grenze. Der Upload von Hand im Backend ist damit möglich.

## 3. Zeitsteuerung

- Die eingebaute Zeitsteuerung von WordPress ist per Konfiguration abgeschaltet (`DISABLE_WP_CRON`). Ein Seitenaufruf stößt also keine geplanten Aufgaben an.
- Trotzdem laufen geplante Aufgaben: 30 Ereignisse sind geplant, keines ist mehr als eine Stunde überfällig. Ein Ereignis mit einem Takt von zehn Minuten war bei zwei Ablesungen 16 und 16,5 Minuten überfällig, ist aber kurz zuvor gelaufen. Etwas außerhalb von WordPress stößt die Aufgaben demnach an, aber seltener als alle zehn Minuten. Der genaue Takt ist noch nicht gemessen.
- Folge für das Plugin: Die Annahme aus K-11 („der Hoster bietet keine Zeitsteuerung“) gilt für diese Installation so nicht mehr, pünktlich ist die Zeitsteuerung aber auch nicht. Die Regel aus 0.2-I, dass nichts von einem pünktlichen Hintergrundlauf abhängen darf, bleibt richtig und nötig. Der Eintrag „Warteschlange“ im Website-Zustand wird nach der Installation zeigen, ob Ereignisse liegen bleiben.

## 4. Vorgefundene Plugins und Theme

Aktiv sind neun Plugins und ein Pflicht-Plugin des Hosters:

| Plugin | Version | Herkunft |
|---|---|---|
| Essentials | 1.7.5 | Hoster |
| Marketplace | 2.3.0 | Hoster |
| Single Sign-On | 2.3.2 | Hoster |
| Site Assistant | 1.0.0 | Hoster |
| WordPress automation by Installatron (Pflicht-Plugin) | – | Hoster |
| Extendify WordPress Onboarding and AI Assistant | 3.3.5 | vom Hoster vorinstalliert |
| BeyondSEO | 1.3.13 | vom Hoster vorinstalliert |
| Otter – Page Builder Blocks & Extensions for Gutenberg | 3.2.15 | Herkunft nicht abgelesen; Dateien zuletzt am 14.12.2026 geändert |
| Easy MCP AI | 2.6.0 | Connector, am 14.12.2026 eingerichtet |
| Secure MCP Server (miniOrange) | 1.5.13 | zweiter Connector, am 14.12.2026 eingerichtet |

Theme: Extendable 2.2.3. Ein Mail-Plugin ist nicht darunter. Kein Plugin bringt den Action Scheduler mit; UOP Core wird dort also seine eigene Kopie laden.

Zu beachten:

- Drei dieser Plugins haben eigene Tabellen (BeyondSEO allein 16, dazu die beiden Connectoren), sechs haben eigene geplante Ereignisse. UOP Core rührt nichts davon an; die vollständige Entfernung aus 0.2-I löscht nur, was UOP Core selbst gespeichert hat.
- Zwei Connector-Plugins können auf der Seite lesen und schreiben. Für eine Testseite ohne echte Daten ist das gewollt. Vor einer öffentlichen Nutzung wird die Seite ohnehin vollständig zurückgesetzt (R19); die Connectoren gehören dann nicht auf die Seite.

## 5. Einstellungen, verglichen mit der Anleitung

Maßstab ist [Testseite nach dem Reset einrichten](../operations/testseite-einrichten.md), Abschnitt 1.

| Einstellung | Abgelesen | Soll | Urteil |
|---|---|---|---|
| Sprache | Deutsch (`de_DE`) | Deutsch | passt |
| Registrierung für jeden | aus | aus | passt |
| Permalinks | Beitragsname | Beitragsname | passt |
| Konten | eines, der Administrator | nur der Administrator | passt |
| Zeitzone | nicht gesetzt (UTC) | Berlin | **offen** |
| Suchmaschinen | Indexierung erlaubt | abhalten | **offen** |
| Kommentare bei neuen Beiträgen | erlaubt | – | Empfehlung: abschalten |
| Adresse der Seite | vorläufige Adresse des Hosters | `orgavela.com` | **offen**, siehe unten |

Die Seite meldet als eigene Adresse nicht `orgavela.com`, sondern eine vorläufige Adresse des Hosters. Solange das so ist, zeigen Links in Mails und im Backend auf diese vorläufige Adresse. Für die Abnahme von 0.2.0 stört das nicht, weil UOP Core noch keine Oberfläche und keine Mails hat. Vor 0.4.0 (Anmelden, Mails) muss feststehen, unter welcher Adresse die Testseite läuft.

## 6. Was diese Bestandsaufnahme nicht klärt

| Punkt | Warum offen | Wann |
|---|---|---|
| Mailversand | Ein Versuch würde eine echte Mail auslösen. Erst der Mail-Abfang, dann der Test. | mit dem Einrichten der Testseite, Abschnitt 3 der Anleitung |
| Temporäres Verzeichnis von PHP | Der Website-Zustand nennt es nicht. Das Verzeichnis für sichere Updates ist beschreibbar. Das Plugin schreibt in 0.2.0 keine temporären Dateien. | mit dem ersten Paket, das Dateien erzeugt (Export, 0.7.0) |
| Takt der Zeitsteuerung | Zwei Ablesungen reichen nicht. | bei der Abnahme, über den Eintrag „Warteschlange“ |
| Verhalten des Plugins auf dem Zielsystem | Nicht installiert. | Abnahme von 0.2.0 |

## 7. Folgen

1. **Der Installation von UOP Core steht aus Sicht der Umgebung nichts entgegen.** Alle harten Voraussetzungen sind erfüllt.
2. Vor der Installation bleiben drei Handgriffe aus der Anleitung: Zeitzone Berlin, Suchmaschinen abhalten, Mail-Abfang installieren und prüfen. Sie sind inzwischen erledigt, siehe Abschnitt 8.
3. Die Anleitung kann kürzer werden: Die Werte aus ihrem Abschnitt 2 und die Liste der vorinstallierten Plugins muss der Betreiber nicht mehr von Hand zurückmelden; sie stehen hier.
4. Für die Roadmap: K-16 ist bis auf Mail und temporäres Verzeichnis erledigt. K-11 wird umformuliert: Zeitsteuerung vorhanden, aber unpünktlich und nicht in der Hand des Plugins.

## 8. Nachtrag: danach eingerichtet (14.12.2026, 19:52 bis 19:54 Uhr UTC)

Nach der Bestandsaufnahme wurden über den Connector die Handgriffe aus der Anleitung erledigt, die sich ohne den Betreiber erledigen lassen. Alle drei lassen sich im Backend zurücknehmen.

| Schritt | Ergebnis |
|---|---|
| Zeitzone auf Berlin gestellt | gesetzt und nachgelesen |
| Suchmaschinen von der Indexierung abhalten | gesetzt und nachgelesen |
| Hilfs-Plugin „UOP Testseite – Mail-Abfang“ 1.0.0 aus `tools/testseite-mailabfang/` installiert und aktiviert | aktiv; SHA-256 des hochgeladenen Archivs `da906889cad6c0c9b32b4f69b79cfb18cd85cb12144a1213c7c608f1191f75a9` |
| Eine Testmail über die Mail-Funktion von WordPress an die Adresse des Administrators ausgelöst | steht in der Liste des Mail-Abfangs |

Damit ist belegt, dass der Mail-Abfang auf dem Zielsystem greift. Zwei Punkte bleiben beim Betreiber: nachsehen, dass die Testmail **nicht** in seinem Postfach angekommen ist, und die Gegenprobe mit „Passwort vergessen?“ aus Abschnitt 3 der Anleitung. Die Liste des Mail-Abfangs enthält jetzt eine Mail mit der Adresse des Administrators; sie lässt sich dort mit „Liste leeren“ entfernen.

UOP Core ist weiterhin nicht installiert.

## 9. Fortsetzung

UOP Core `0.2.0-alpha.1` wurde am selben Abend installiert und geprüft. Die Befunde, auch zum Takt der Zeitsteuerung, stehen im [Abnahmebericht zu 0.2.0](../operations/abnahme-0.2.0-testseite.md). Die Abschnitte 1 bis 8 bleiben als Stand vor der Installation stehen.
