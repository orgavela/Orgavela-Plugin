# ADR 315 – Eigene Rechte für das Ändern von Anmeldungen und für Einwilligungen; Regeln der Berechtigungsprüfung

**Status:** Angenommen mit Roadmap-Paket 0.2-G. Die Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Entscheidungsfreiheit getroffen; jede lässt sich mit einem weiteren ADR ändern (Abschnitt „Umkehr“).
**Datum:** 14. Dezember 2026
**Scope:** Capability-Katalog und Rollenmatrix aus Phase 2, Berechtigungsprüfung nach Phase-3-ADR 310. Betrifft die Pakete M2-01 bis M2-07.
**Auslöser:** Evaluation E3 (F2-03, F2-04, F2-06 bis F2-12, F2-14, F2-15, F2-17, F2-18, Z-01 bis Z-06) und E4 (F6-01).

## Kontext

Die Evaluation hat an der Berechtigungsprüfung auf `main` Folgendes gezeigt:

- Anlegen und Stornieren von Anmeldungen und das Festhalten oder Widerrufen einer Einwilligung hingen am Recht, Anmeldungen **anzusehen**. Wer nur lesen sollte, durfte schreiben.
- Ein Verwalter konnte sich selbst als Vertretung einer Person eintragen oder eine Person mit dem eigenen Konto verknüpfen. Danach sah er Felder, die seine Zuständigkeit ihm verwehrt.
- Das Recht `uop_manage_settings` wirkte als Generalschlüssel: jede Aktion, in jeder Organisation, ohne dass es das Objekt geben musste.
- Ob etwas archiviert ist, zu welcher Veranstaltung eine Anmeldung gehört und wen sie betrifft, lieferte der Aufrufer. Den Zustand der Organisation prüfte niemand.
- Wer für eine einzelne Veranstaltung zuständig war, erreichte jede Person der Organisation.
- Zugriffsrechte überlebten das Löschen eines Kontos, wenn das Plugin in diesem Moment nicht lief.

Das Datenmodell bleibt unverändert. Geändert werden der Capability-Katalog (zwei Rechte kommen hinzu) und die Regeln der Prüfung. Beides fällt unter ADR 310 und wird deshalb hier festgehalten.

## Entscheidung

### 1. Zwei neue Rechte

| Recht | Zweck | Site Admin | Org Manager | Event Manager | Staff | Viewer |
|---|---|---:|---:|---:|---:|---:|
| `uop_edit_registrations` | Anmeldungen für andere anlegen und stornieren | ✓ | ✓ | ✓ | ✓ |  |
| `uop_record_consents` | Einwilligungen für andere festhalten und widerrufen | ✓ | ✓ |  |  |  |

Die übrigen sechzehn Rechte und ihre Verteilung bleiben, wie Phase 2 sie festlegt. Der Katalog hat damit achtzehn Rechte. Teilnehmende und ihre Vertretungen brauchen keines dieser Rechte: Sie handeln über die eigene Person oder eine Vertretung (Nummer 3).

Begründung für die Verteilung: Mitarbeitende nehmen Anmeldungen am Telefon oder am Stand entgegen, deshalb bekommen sie das Recht zum Anlegen und Stornieren. Eine Einwilligung für jemand anderen festzuhalten ist eine Erklärung mit rechtlicher Wirkung; das bleibt bei der Leitung der Organisation.

### 2. Jede Aktion hat genau ein Recht

| Aktion | Recht | ändert Daten | betrifft eine Person | erlaubende Vertretungsrechte |
|---|---|:---:|:---:|---|
| `person.create` | `uop_edit_people` | ja | nein | – |
| `person.view` | `uop_view_people` | nein | ja | `profile_view`, `profile_edit`, `registration_manage` |
| `person.edit` | `uop_edit_people` | ja | ja | `profile_edit` |
| `person.link` | `uop_manage_organization` | ja | nein | – |
| `organization.manage` | `uop_manage_organization` | ja | nein | – |
| `delegation.manage`, `delegation.revoke` | `uop_manage_delegations` | ja | nein | – |
| `event.manage` | `uop_manage_events` | ja | nein | – |
| `form.manage` | `uop_manage_forms` | ja | nein | – |
| `registration.view` | `uop_view_registrations` | nein | ja | `registration_manage`, `profile_view`, `profile_edit` |
| `registration.create`, `registration.cancel` | `uop_edit_registrations` | ja | ja | `registration_manage` |
| `registration.review` | `uop_review_registrations` | ja | nein | – |
| `consent.decide`, `consent.withdraw` | `uop_record_consents` | ja | ja | `registration_manage` |
| `capacity.manage` | `uop_manage_capacity` | ja | nein | – |
| `communication.send` | `uop_send_communications` | ja | nein | – |
| `export.create` | `uop_export_data` | nein | nein | – |
| `privacy.manage` | `uop_manage_privacy` | ja | nein | – |
| `audit.view` | `uop_view_audit` | nein | nein | – |

Eine unbekannte Aktion wird abgelehnt. Bei jeder Aktion, die Daten ändert, entscheidet das Änderungsrecht eines Feldes, nie das Leserecht. Wer etwas ändern darf, darf es auch ansehen.

### 3. Drei Zugangswege, die sich ergänzen

Ein Konto kann eine Person auf drei Wegen erreichen: als die Person selbst, als ihre Vertretung oder über eine Zuständigkeit in der Organisation. Jeder Weg behält seine eigenen Grenzen. Ein Feld ist erlaubt, wenn **ein** Weg es erlaubt; kein Weg erweitert einen anderen.

- **Selbst und Vertretung** brauchen kein WordPress-Recht. Es gelten die Feldkennzeichen für Betroffene und Vertretungen.
- **Zuständigkeit** braucht das Recht der Aktion, eine aktive Zuständigkeit, deren Rolle dieses Recht enthält, und für das Feld eine ausreichende Obergrenze der Schutzstufe.

### 4. Sensible Angaben

Felder der Stufen „sensibel“ und „medizinisch“ erreicht über eine Zuständigkeit nur, wer in **dieser** Organisation Org Manager oder Event Manager ist, dort eine ausreichende Obergrenze hat und zusätzlich `uop_view_sensitive_data` oder `uop_edit_sensitive_data` besitzt. Für Staff und Viewer endet die Obergrenze bei „persönlich“, auch wenn ein gespeicherter Wert höher liegt; ein höherer Wert kann nicht mehr vergeben werden. Niemand vergibt eine höhere Obergrenze, als er selbst hat.

### 5. Site Admin

Site Admin ist, wer `uop_manage_settings` besitzt. Er darf jede Organisation der Installation verwalten, mit Obergrenze „medizinisch“. Er braucht trotzdem das Recht der jeweiligen Aktion, und Organisation, Person, Anmeldung und Veranstaltung müssen existieren und zusammengehören.

### 6. Die Prüfung liest die Tatsachen selbst

Die Prüfung liest aus der Datenbank: ob es die Organisation gibt und ob sie aktiv ist, ob die Person zur Organisation gehört und aktiv ist, zu welcher Person und Veranstaltung eine Anmeldung gehört und ob sie archiviert ist, wen eine Vertretung betrifft und ob eine Veranstaltung zur Organisation gehört. Angaben des Aufrufers dürfen die Prüfung nur verschärfen. Widersprechen sie dem gespeicherten Stand, wird abgelehnt.

### 7. Zuständigkeit für eine Veranstaltung

Wer nur für eine Veranstaltung zuständig ist, erreicht die Veranstaltung selbst, ihre Anmeldungen und die Personen, die für sie angemeldet sind. Andere Personen der Organisation erreicht er nicht, auch nicht, um sie anzumelden.

### 8. Archiviert heißt: nur lesen

In einer archivierten Organisation, an einer archivierten Person und an einer archivierten Anmeldung sind nur diese Aktionen erlaubt: `person.view`, `registration.view`, `audit.view`, `export.create`, `privacy.manage`, `organization.manage` und `delegation.revoke`. Lesen, Auskunft, Löschung und das Entziehen von Zugriff bleiben also möglich; alles andere endet mit `DENY_ARCHIVED`.

### 9. Eigenes Konto nur mit einem zweiten Verwalter

Niemand trägt das eigene Konto als Vertretung einer Person ein, niemand verknüpft das eigene Konto mit einer Person, und niemand erteilt dem eigenen Konto eine Zuständigkeit. Das erledigt ein zweiter Verwalter. Ausgenommen ist der Site Admin, damit eine Organisation mit nur einem Verantwortlichen arbeitsfähig bleibt; er hat ohnehin die höchste Obergrenze.

Die Regel für Zuständigkeiten ist am 15.12.2026 nach der Zweitprüfung hinzugekommen (Befund ZS-02): Ein Org Manager mit befristeter Zuständigkeit konnte sie sich sonst selbst unbefristet neu erteilen.

Verworfen wurde die Variante „eigene Vertretung erlaubt, aber ohne Erweiterung der Feldrechte“. Dafür müsste gespeichert werden, wer eine Vertretung erteilt hat; die Tabelle hat dafür keine Spalte, und das Datenmodell ist eingefroren.

### 10. Gelöschte Konten

Ein Konto, das es in WordPress nicht mehr gibt, wird als nicht angemeldet abgelehnt, bevor irgendetwas anderes geprüft wird. Zusätzlich werden Verknüpfung, Vertretungen und Zuständigkeiten entfernt: beim Löschen des Kontos, beim Entfernen des Kontos von dieser Website, bei jeder Aktivierung des Plugins und einmal täglich im Hintergrund. Jeder einzelne Widerruf bekommt einen Protokolleintrag und ein Ereignis. In einem Netzwerk aus mehreren Websites zählt nur das Entfernen von der Website, zu der die Tabellen gehören; das Entfernen von einer anderen Website des Netzwerks ändert nichts (Befund ZS-01, berichtigt am 15.12.2026). Ein Konto, das von dieser Website entfernt wurde, während das Plugin nicht lief, findet der tägliche Abgleich in einem Netzwerk nicht, weil das Konto im Netzwerk weiter besteht; der Betrieb in einem Netzwerk ist für 1.0.0 nicht unterstützt (D1-4).

### 11. Gültigkeit, Beziehungen, Protokoll

- Vertretungen und Zuständigkeiten können ein „gültig ab“ und ein „gültig bis“ tragen. Die Angaben werden geprüft: echte Zeitpunkte in UTC, Ende nach Beginn, Ende in der Zukunft. Wer eine Vertretung oder Zuständigkeit erneut erteilt, legt den Zeitraum neu fest; ohne Angabe gilt sie unbefristet.
- Beziehungen zwischen Personen („erziehungsberechtigt für“, „vertritt“) werden über einen eigenen Dienst angelegt und beendet, mit Prüfung, Protokolleintrag und den Ereignissen `relationship.created` und `relationship.ended`. Eine Beziehung allein gibt keinen Zugriff. Endet sie, werden die Vertretungen widerrufen, die sich auf sie berufen.
- Ein Protokolleintrag trägt nur Kennungen und Zustände unter einer festen Liste von Schlüsseln (`AuditWriter::METADATA_KEYS`). Namen, Adressen und freier Text werden abgelehnt.

### 12. Kein Betrieb für ein ganzes Netzwerk

Die Aktivierung für ein ganzes WordPress-Netzwerk wird abgelehnt (Betreiberentscheidung D1-4). Auf einer einzelnen Website eines Netzwerks läuft das Plugin weiter.

## Grenzen

- Die Zuordnung von Rollen zu Rechten steht im Code. Fügt jemand einer WordPress-Rolle von Hand ein Recht hinzu, ändert das die Zuständigkeit in einer Organisation nicht.
- Wird ein gelöschtes Konto durch ein Datenbank-Backup mit derselben Nummer wiederhergestellt, bevor der Abgleich lief, behält es Verknüpfung und Rechte. Ohne zusätzliche Spalte lässt sich ein wiederhergestelltes nicht von einem neuen Konto unterscheiden.
- Eine Bedienoberfläche für Rollen, Vertretungen und Beziehungen gibt es noch nicht; sie folgt mit Version 0.3.0.
- Die Abläufe, in denen Teilnehmende selbst eine Vertretung beantragen, sind nicht Teil dieser Entscheidung.

## Kompatibilität, Migration, Abnahme

- **Schema:** unverändert, 28 Tabellen.
- **Rechte:** Die Option `uop_caps_version` steigt von 1 auf 2. Beim ersten Start mit dem neuen Stand bekommen die Rollen Administrator, Org Manager, Event Manager und Staff die neuen Rechte nach der Tabelle in Nummer 1. Es wird nie ein Recht entfernt, und was ein Betreiber von Hand entzogen hat, kommt ohne Versionswechsel nicht zurück.
- **Verhalten für bestehende Daten:** Zuständigkeiten für Staff und Viewer mit einer Obergrenze über „persönlich“ bleiben gespeichert, wirken aber wie „persönlich“. Viewer verlieren das Anlegen und Stornieren von Anmeldungen und das Festhalten von Einwilligungen.
- **Gründe einer Entscheidung:** Die elf Codes aus Phase 2 bleiben. `DENY_ORGANIZATION`, `DENY_DELEGATION` und `ALLOW_EVENT_ASSIGNMENT` werden jetzt tatsächlich vergeben.
- **Öffentliche Hooks:** neu `uop_relationship_created` und `uop_relationship_ended`. Bestehende Hooks sind unverändert.
- **Umkehr:** Der Stand lässt sich durch Zurücknehmen der Änderung rückgängig machen. Die beiden zusätzlichen Rechte bleiben dann wirkungslos in den Rollen stehen.
- **Abnahme:** `tests/Unit/PolicyTest.php`, `tests/Unit/IdentityRulesTest.php`, `tests/Integration/M2RightsTest.php` und `tests/Integration/M2IdentityTest.php` prüfen jede Nummer dieser Entscheidung. Die vollständige Matrix „jede Rolle gegen jeden Zugangsweg“ folgt mit Roadmap-Paket 0.2-H.

## Nachtrag vom 14. Dezember 2026 (Roadmap-Paket 0.2-H)

Der Text oben bleibt unverändert. Dieser Nachtrag ergänzt eine Regel und nennt den Stand der Abnahme.

### 13. Eine Ablehnung verrät nichts

Wer eine Aktion nicht ausführen darf, bekommt immer dieselbe Ablehnung, gleichgültig, welches Konto, welche Person, welche Veranstaltung oder welchen Eintrag der Aufruf nennt. Ob es das Genannte gibt, lässt sich aus der Ablehnung nicht ablesen. Ein Dienst prüft deshalb zuerst die Berechtigung und erst danach alles andere. Nur wer handeln darf, erfährt, was an seiner Anfrage nicht stimmt, zum Beispiel „unbekanntes Konto“ oder „eigenes Konto braucht einen zweiten Verwalter“.

Anlass: Beim Aufstellen der Rechte-Testmatrix fiel auf, dass das Verknüpfen eines Kontos und das Erteilen einer Vertretung „unbekanntes Konto“ meldeten, bevor die Berechtigung geprüft war. Jeder Aufrufer hätte so abfragen können, welche WordPress-Konten es gibt. Solange das Plugin keinen Zugang von außen hat, war das nicht ausnutzbar; mit der Bedienoberfläche in Version 0.3.0 wäre es das geworden.

Die Gründe einer Entscheidung (Nummer „Gründe einer Entscheidung“ oben) unterscheiden für abgelehnte Konten weiterhin zwischen „archiviert“, „nicht vorhanden“ und „kein Recht“. Das ist nach Phase 2 gewollt: Die Gründe dienen Tests und der Diagnose und werden nach außen nicht so genau ausgegeben, dass sie die Existenz fremder Objekte verraten. Jeder künftige Zugang von außen (REST, Formular, Adminseite) muss das einhalten; die Testmatrix schlägt fehl, sobald der erste solche Zugang entsteht, bis er in sie aufgenommen ist.

### Festgestellt und nicht geändert: die archivierte Person selbst

Die Matrix zeigt eine Regel, die im Code steht und oben nicht: Ist eine Person archiviert, kommt ihr eigenes Konto über den Weg „selbst“ nicht mehr an ihre Daten, auch nicht lesend. Eine Vertretung derselben Person liest dagegen weiter, und die Organisation ohnehin (Nummer 8). In der Tabelle steht das in der Zeile `p3 person.view` unter `sl3` (abgelehnt) und `dV3` (erlaubt).

Das ist keine Lücke: Niemand erreicht dadurch mehr, als ihm einmal eingeräumt wurde, und ändern kann an Archiviertem niemand. Es ist aber uneinheitlich. Geändert wird es hier nicht, weil die Antwort davon abhängt, was „archivieren“ im Ablauf bedeuten soll, und es den Dienst, der eine Person archiviert, zusammenführt oder anonymisiert, noch nicht gibt. Der Status einer Person kennt neben „aktiv“ mehrere Zustände; die jetzige Regel lässt das eigene Konto bei jedem davon vorsichtshalber nicht zu.

Empfehlung für die Entscheidung beim Bau dieses Dienstes: Wer vorher lesen durfte, darf nach dem Archivieren weiter lesen, die Person selbst eingeschlossen; ändern darf niemand. Beim Zusammenführen und Anonymisieren wird die Verknüpfung mit dem Konto vom jeweiligen Dienst umgehängt oder gelöst. Die Änderung wäre in der Tabelle ein Buchstabe.

### Abnahme

Die angekündigte Matrix „jede Rolle gegen jeden Zugangsweg“ liegt vor: `tests/Integration/PermissionMatrixTest.php` mit der lesbaren Tabelle `tests/Integration/permission-matrix.txt`. Wie man sie liest und fortschreibt, steht in `docs/development.md`, Abschnitt „Permission matrix“. Eine Änderung an einer der Nummern 1 bis 13 zeigt sich dort als geänderter Buchstabe.

**Grenze:** Die Matrix entscheidet nacheinander in einem Prozess. Ein Test, in dem ein Recht auf einer zweiten Datenbankverbindung entzogen wird, während eine Anfrage läuft, fehlt noch und gehört zum ersten Zugang von außen.

## Nachtrag vom 15. Dezember 2026 (Roadmap-Paket 0.3-A)

Der Text oben bleibt unverändert. Mit Formularen und Profilfeldern kommen die ersten Dienste dazu, die `form.manage` und die Feldregeln aus Nummer 3 und 4 tatsächlich verwenden. Dieser Nachtrag hält fest, wie Nummer 6 für Formulare gilt.

### 14. Ein Formular gehört der Organisation als Ganzes

- Die Prüfung liest selbst nach, ob es das Formular in der genannten Organisation gibt und ob es archiviert ist. Ein Formular einer anderen Organisation oder eine Nummer, zu der es kein Formular gibt, wird abgelehnt.
- Ein Formular hat keine Person und keine Veranstaltung. Nennt ein Aufrufer zu einem Formular eine Person oder eine Veranstaltung, wird abgelehnt. Sonst könnte eine Zuständigkeit für eine einzelne Veranstaltung über diesen Umweg ein Formular der ganzen Organisation erreichen.
- Daraus folgt: Formulare verwaltet, wer für die ganze Organisation zuständig ist und das Recht `uop_manage_forms` hat (Org Manager und Event Manager). Eine Zuständigkeit für eine einzelne Veranstaltung reicht nicht. Ob ein Event Manager einer einzelnen Veranstaltung deren Formular bearbeiten können soll, entscheidet sich mit der Verknüpfung von Veranstaltung und Formular (Version 0.4.0) und wäre eine Änderung dieser Nummer.
- An einem archivierten Formular lässt sich nichts ändern (Nummer 8). Sein Schlüssel bleibt vergeben, weil veröffentlichte Versionen noch in Gebrauch sein können.

### 15. Was ein Feld für die Person schließt, öffnet ihre eigene Zuständigkeit nicht

Ergänzt nach der unabhängigen Zweitprüfung des Pakets (Bericht: [`docs/operations/zweitpruefung-0.3.0.md`](../operations/zweitpruefung-0.3.0.md), Befund N-01).

- Ein Profilfeld legt fest, ob die Person selbst und ob eine Vertretung es ändern dürfen. Ist ein Konto die Person selbst oder ihre Vertretung und hat es außerdem eine Zuständigkeit in der Organisation, ändert es ein Feld dieser Person nur, wenn das Feld es der Person beziehungsweise der Vertretung erlaubt. Die Zuständigkeit hilft hier nicht weiter. Für alle anderen Personen der Organisation gilt die Zuständigkeit unverändert.
- Anlass ist das Geburtsdatum, auf das sich Altersregeln stützen ([ADR 311](adr-311-altersregeln-sicher-ablehnen.md) Nummer 2): Ein Mitarbeiter soll weder das eigene Geburtsdatum noch das seines Kindes ändern können. Die Regel gilt bewusst für jedes Feld, nicht nur für dieses, damit „die Person darf das nicht ändern“ überall dasselbe bedeutet.
- Lesen ist davon nicht berührt. Ein Mitarbeiter sieht über seine Zuständigkeit weiterhin, was er bei jeder anderen Person auch sieht.
- Ausgenommen ist der Site Admin (Nummer 5). Sonst könnte in einer Organisation mit nur einem Verwalter niemand dessen eigene Angaben berichtigen.
- Folge für kleine Vereine: Ein Org Manager, der selbst teilnimmt oder dessen Kind teilnimmt, braucht für geschlossene Felder dieser Personen einen zweiten Verwalter oder den Site Admin. Das entspricht Nummer 9 (eigenes Konto nur mit einem zweiten Verwalter). Ob diese Strenge im Alltag passt, kann der Betreiber anders entscheiden; eine Lockerung beim Geburtsdatum wäre eine Änderung von ADR 311 Nummer 2.

In der Matrix stehen dafür zwei neue Konten: `stP` (Mitarbeiter, der Person 2 ist) und `stD` (Mitarbeiter, der Person 1 vertritt), dazu die Feldzeilen für Person 2.

### Wer Profile ändern darf, erfährt, ob es Person und Feld gibt

Nummer 13 gilt für Konten ohne das Recht für die Aktion. Wer in der Organisation Profile ändern darf (`person.edit`), bekommt beim Ändern eines Wertes zwei verschiedene Antworten: „nicht verfügbar“, wenn es Person oder Feld nicht gibt oder das Feld stillgelegt ist, und „abgelehnt“, wenn er dieses eine Feld nicht ändern darf, etwa ein medizinisches. Das ist beabsichtigt und bleibt so (Zweitprüfung, Befund N-05): Diese Konten sehen die Liste der Felder ihrer Organisation ohnehin, und die Kennungen sind zufällig.

### Eine archivierte Organisation bekommt nichts Neues

Nach Nummer 8 bleibt an einer archivierten Organisation nur Lesen und Widerrufen. Das gilt jetzt auch für das Anlegen eines Profilfelds: Es wird abgelehnt, solange die Organisation nicht aktiv ist (Zweitprüfung, Befund N-04). Formulare einer archivierten Organisation kann vorerst niemand lesen, weil Lesen und Ändern von Formularen dasselbe Recht verlangen. Das ist enger als Nummer 8 erlaubt und wird mit der Verwaltungsseite für Formulare (Paket 0.3-F) entschieden.

### Strenger als die Regeln: das Profil einer archivierten Person

Nach Nummer 8 darf Archiviertes gelesen werden. Der Leseweg für das Profil einer Person zeigt eine archivierte Person vorerst niemandem. Das ist enger als erlaubt und schadet nicht; es gibt noch keine Stelle, an der jemand ein solches Profil braucht. Mit Auskunft und Löschung (Version 0.8.0) wird der Leseweg für Berechtigte geöffnet, zusammen mit der Entscheidung aus dem Abschnitt „die archivierte Person selbst“ oben.

### Abnahme

Die Matrix enthält jetzt ein archiviertes Formular, ein Formular einer zweiten Organisation und drei widersprüchliche Angaben zu einem Formular, die fünf neuen ändernden Dienstmethoden und einen eigenen Test für die drei lesenden. Nach der Zweitprüfung kamen die beiden Konten aus Nummer 15 und die Feldzeilen für Person 2 hinzu. Die Tabelle ist nur gewachsen; kein bisheriger Buchstabe hat sich geändert.

Die unabhängige Zweitprüfung des Pakets hat keinen Befund der Schwere hoch oder kritisch ergeben. Was sie gefunden hat und was daraus wurde, steht in [`docs/operations/zweitpruefung-0.3.0.md`](../operations/zweitpruefung-0.3.0.md).

## Nachtrag vom 15. Dezember 2026 (Roadmap-Paket 0.3-B)

Veranstaltungen sind jetzt erreichbar: über Dienste, über die Beiträge von WordPress und über eine Seite der Verwaltung ([ADR 317](adr-317-veranstaltungen.md)). An den Regeln und an der Tabelle der Entscheidungen ändert sich kein Buchstabe.

### 16. Die Rechte von WordPress für Beiträge öffnen keine Veranstaltung

- Für Beiträge des Typs `uop_event` fragt WordPress nach eigenen Namen, die keine Rolle besitzt. Das Plugin beantwortet jede dieser Fragen mit `uop_manage_events` und, für einen bestimmten Beitrag, mit der Aktion `event.manage` für genau diese Veranstaltung.
- Einrichten ist eine Sache der Organisation als Ganzes: Es verlangt `event.manage` für die Organisation. Wer nur für eine einzelne Veranstaltung zuständig ist, richtet keine weitere ein.
- Einstellungen und Termine ändern verlangt `event.manage` für die Veranstaltung. Ein anderes Formular wählen verlangt zusätzlich `form.manage` für die Organisation (Nummer 14).
- Löschen verlangt `event.manage` und dass sich niemand angemeldet hat. Wer für eine einzelne Veranstaltung zuständig ist, kann also auch diese eine in den Papierkorb legen und löschen.
- Eine Frage zu einem Beitrag wird am Beitrag erkannt, nicht an den Namen der Rechte. Autor eines Beitrags zu sein gibt kein Recht. Eine veröffentlichte Veranstaltung liest jeder; jede andere nur, wer sie verwalten darf.
- Dieselbe Regel gilt für Listen: Jede Abfrage von WordPress, die Veranstaltungen finden kann, zeigt einem Konto eine nicht veröffentlichte Veranstaltung nur, wenn es sie verwalten darf ([ADR 317](adr-317-veranstaltungen.md) Nummer 2).
- Zuständigkeiten und Vertretungen für eine einzelne Veranstaltung enden, wenn die Veranstaltung endgültig gelöscht wird.

### Wer die Veranstaltungen der Organisation verwaltet, erfährt, ob es eine gibt

Wie bei Formularen und Profilen (Nachtrag zu 0.3-A): Wer `event.manage` für die Organisation hat, bekommt für eine Veranstaltung, die es dort nicht gibt, die Antwort „gibt es nicht“. Jeder andere bekommt dieselbe Ablehnung wie für eine Veranstaltung, die er nicht verwalten darf.

### Abnahme

Die Rechte-Matrix ruft jeden neuen Dienst, jede Frage von WordPress zu einem Beitrag (`edit_post`, `read_post`, `publish_post`, `delete_post`, Anlegen) und jeden Schritt der Seite „Anmeldung und Termine“ als jede der 32 Arten von Konto auf und vergleicht mit den Regeln. Die Fragen zu einem Beitrag stellt sie in jedem Status (Entwurf, ausstehend, geplant, privat, veröffentlicht) und mit dem fragenden Konto als Autor, und sie vergleicht für jedes Konto, was drei Listen von WordPress zeigen. Eine Ablehnung ändert nichts, und auf der Seite ist sie für jedes Konto ohne das Recht dieselbe. Die Rollen, die WordPress für Beiträge und Seiten mitbringt (Redakteur, Autor, Mitarbeiter, Abonnent), erreichen keine Veranstaltung.

## Nachtrag vom 15. Dezember 2026 (Roadmap-Paket 0.3-D)

Der Text oben bleibt unverändert. Mit der Seite „Personen“ ([ADR 319](adr-319-verwaltung-von-personen.md)) richten zum ersten Mal Konten Vertretungen und Zuständigkeiten ein, die kein Site Admin sind. Die unabhängige Zweitprüfung des Pakets hat dabei drei Wege gefunden, auf denen sich Nummer 4, Nummer 9 und Nummer 15 mit einem zweiten Konto umgehen ließen ([Bericht](../operations/zweitpruefung-0.3.0.md), Abschnitt 4, Befunde R-01, R-02 und R-05). Die drei Regeln dieses Nachtrags schließen sie. Jede ist eine Verschärfung; keine lockert etwas.

### 17. Wer einem Konto Zugang zu einer Person gibt, erreicht selbst, was dieses Konto erreicht

- Eine Vertretung kann Daten der vertretenen Person bis zur höchsten Schutzstufe sehen und ändern, soweit die Felder es erlauben (Nummer 3 und 4). Deshalb darf `delegation.manage` für das **Einrichten** nur, wer selbst bis zu dieser Stufe reicht: eine Zuständigkeit für die ganze Organisation mit der Schutzstufe „medizinisch“ samt den Rechten für sensible Angaben, oder der Site Admin.
- **Dasselbe gilt für das Verknüpfen eines Kontos mit einer Person** (`person.link`): Das verknüpfte Konto ist danach die Person und sieht, was die Person von sich selbst sehen darf, ebenfalls bis zur höchsten Stufe. Ein Kind hat meist kein Konto; ohne diese Regel hätte eine Leitung mit niedriger Stufe ein zweites Konto einfach mit dem Kind verknüpft.
- Die Dienste fragen dafür `delegation.manage` beziehungsweise `person.link` zusammen mit einem Feld der höchsten Stufe, das weder die Person noch eine Vertretung ändern darf (`PolicyService::delegation_reach()`). Damit ist ausgeschlossen, dass jemand mehr weitergibt, als er selbst erreicht.
- **Wer die Person selbst ist oder sie schon vertritt, öffnet für sie keinen weiteren Zugang:** keine weitere Vertretung, keine einzelne Befugnis und, für die vertretene Person, kein verknüpftes Konto. Das macht ein zweiter Verwalter oder der Site Admin. Sonst änderte das Konto über ein zweites Konto Felder, die Nummer 15 ihm selbst verschließt. Die Berechtigungsprüfung stellt bei diesen beiden Aktionen nicht fest, ob das Konto die Person ist oder vertritt; die drei Dienste (`DelegationService::grant`, `RepresentationService::set_up`, `AccountLinkService::link`) prüfen es deshalb eigens (Nachprüfung, N-02).
- **Den Zugang bekommt ein Konto, nicht ein Name.** Wo jemand wählt, wer vertritt, und wo steht, wer vertritt, nennt die Seite neben dem Namen der Person den Benutzernamen des Kontos. Einen Namen ändert jeder, der Personen bearbeitet; ohne den Benutzernamen ließe sich einer Leitung ein fremdes Konto unter dem Namen eines Elternteils unterschieben (Nachprüfung, N-03).
- **Entziehen** (`delegation.revoke`) und **Lösen einer Verknüpfung** bleiben, wie sie waren. Sie schließen nur und müssen auch dem möglich sein, der wenig sieht.
- Ohne diese Regel hätte eine Organisationsleitung mit der Schutzstufe „intern“ eine Person anlegen, ein zweites Konto mit ihr verknüpfen und es als Vertretung einrichten können; dieses Konto hätte dann Namen, Adressen und medizinische Felder gelesen und geändert.

### 18. Regel 15 gilt für jede Vertretung, und niemand streift sie selbst ab

- Nummer 15 nannte „die Person selbst oder ihre Vertretung“. Gemeint ist jedes Konto mit irgendeiner nicht entzogenen Befugnis für die Person, auch wenn die Befugnis für diesen Zugriff gar nichts öffnet (ein Mitarbeiter, der sein Kind nur anmelden darf). Was ein Feld für eine Vertretung schließt, ändert ein solches Konto bei dieser Person nicht über seine Zuständigkeit.
- Niemand entfernt, was ihn an die Regel bindet: nicht die Verknüpfung des eigenen Kontos mit einer Person, nicht eine Befugnis des eigenen Kontos, nicht die Beziehung, an der eine solche Befugnis hängt. Das macht ein zweiter Verwalter oder der Site Admin, wie bei Nummer 9.
- Der Site Admin ist ausgenommen (Nummer 5).
- Grenze: Eine Befugnis nur für eine Veranstaltung endet nach Nummer 16, wenn die Veranstaltung endgültig gelöscht wird. Wer diese Veranstaltung löschen darf, kann sich so von der Regel lösen. Die Seite richtet solche Befugnisse nicht ein; der Punkt ist offen (Nachprüfung, N-01).

### 19. Eine befristete Leitung vergibt keine Zuständigkeit über ihre Frist hinaus

- Wer die Organisation nur bis zu einem Tag verwaltet, vergibt keine Zuständigkeit, die länger gilt, und keine unbefristete. Maßgeblich ist das späteste Ende der eigenen, jetzt geltenden Zuständigkeiten für die ganze Organisation, deren Rolle die Organisation verwalten darf.
- Ohne diese Regel hätte eine befristete Leitung einem zweiten Konto eine unbefristete Leitung geben und sich von dort die eigene Frist aufheben lassen können.
- Die Regel betrifft Zuständigkeiten. Eine Verknüpfung oder Vertretung, die eine befristete Leitung mit der Schutzstufe „medizinisch“ einrichtet, gilt über ihre Frist hinaus, wie alles, was eine Leitung in ihrer Zeit einrichtet; sie steht auf der Seite der Person und im Protokoll. Ob auch das begrenzt werden soll, ist eine Frage an den Betreiber (Nachprüfung, N-04).

### Eine Verknüpfung bleibt, solange das Konto Zuständigkeiten hat

Keine Regel der Berechtigungsprüfung, sondern eine des Dienstes (`AccountLinkService::unlink`): Zuständigkeiten sind dem Konto erteilt und werden auf der Seite der Person gezeigt und entzogen. Ohne Verknüpfung blieben sie wirksam, wären aber nirgends mehr zu finden (Befund R-03).

### Abnahme

Die Rechte-Matrix hat zwei weitere Arten von Konto: `mgP` (Organisationsleitung für die ganze Organisation bis „persönlich“) und `stR` (Mitarbeiter für die ganze Organisation, der Person 1 anmelden darf). Sie fragt das Verknüpfen und die beiden Wege zum Einrichten einer Vertretung mit dem Feld aus Nummer 17, vergleicht, was der Lesedienst und die Seite dazu sagen, und führt die Entscheidung für Person 1 als eigene Zeilen in der Tabelle (`person.link` und `delegation.manage` je Feldart). Für Nummer 18 und 19 und für das Lösen der Verknüpfung stehen Tests in `tests/Integration/PeopleTest.php`; jede der Regeln wurde einzeln wieder aus dem Code genommen, und jedes Mal schlug ein Test fehl (Bericht, Abschnitt 4.4). Die unabhängige Nachprüfung fand fünf Teile der Regeln 18 und 19, die kein Test hielt (N-05); sie stehen seitdem in `test_what_the_recheck_found`, zusammen mit den Tests für den dritten und vierten Punkt von Nummer 17.
