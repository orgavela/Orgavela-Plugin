# Kurzanleitung: Personen, Konten, Zuständigkeiten und Vertretung

**Gilt ab** Version 0.3.0 (Roadmap-Paket 0.3-D). Hintergrund und Regeln: [ADR 319](../specification/adr-319-verwaltung-von-personen.md) und [ADR 315](../specification/adr-315-rechte-und-zugangswege.md).

Die Seite „Personen“ steht im Menü „OrgaVela“ der Verwaltung ([Kurzanleitung Übersicht](kurzanleitung-uebersicht.md)). Auf ihr wird eingerichtet, wer zur Organisation gehört, wer in der Verwaltung mitarbeitet und wer für wen handeln darf, zum Beispiel ein Elternteil für ein Kind.

## Drei Begriffe

| Begriff | Bedeutung |
|---|---|
| Person | Ein Mensch, den die Organisation kennt: Teilnehmende, Eltern, Mitarbeitende. Eine Person braucht kein Konto. |
| Konto | Ein Benutzerkonto von WordPress. Mit der Verknüpfung gehört ein Konto zu einer Person. Konten legt ein Administrator der Website an. |
| Zuständigkeit | Die Erlaubnis für ein Konto, in der Verwaltung mitzuarbeiten: als Organisationsleitung, Veranstaltungsleitung, Mitarbeit oder Lesezugriff, für die ganze Organisation oder für eine einzelne Veranstaltung. |

## Wer das darf

| Wer | Kann |
|---|---|
| Administrator der Website | alles auf der Seite |
| Organisationsleitung mit der Schutzstufe „medizinisch“ | alles auf der Seite, außer für das eigene Konto (siehe „Gut zu wissen“) |
| Organisationsleitung mit einer niedrigeren Schutzstufe | dasselbe, aber kein Konto verknüpfen und keine Vertretung einrichten; lösen kann sie, entziehen und beenden ab der Schutzstufe „persönlich“ (darunter zeigt die Seite den Abschnitt „Vertretung“ nicht) |
| Veranstaltungsleitung und Mitarbeit für die ganze Organisation | Personen ansehen, anlegen, Name und Adresse ändern |
| Lesezugriff für die ganze Organisation | Personen ansehen, nichts ändern |
| Zuständigkeit nur für eine einzelne Veranstaltung | die Liste nicht; Listen je Veranstaltung kommen mit Version 0.6.0 |
| Konto ohne Zuständigkeit | die Seite nicht |

Wessen Zuständigkeit nicht bis zur Schutzstufe „persönlich“ reicht, sieht in der Liste keine Namen und keine Adressen und kann nicht suchen.

## Abläufe

### Eine Familie einrichten

1. **Elternteil anlegen.** „Personen“ → „Person anlegen“: Name eintragen, die E-Mail-Adresse ist freiwillig. Die Seite der Person öffnet sich.
2. **Konto verknüpfen.** Unter „Konto“ den Benutzernamen oder die E-Mail-Adresse des WordPress-Kontos eintragen und „Konto verknüpfen“. Gibt es das Konto noch nicht, legt es zuerst ein Administrator der Website an. Verknüpfen kann der Administrator der Website oder eine Organisationsleitung mit der Schutzstufe „medizinisch“.
3. **Kind anlegen.** Zurück zu „Alle Personen“ → „Person anlegen“. Das Kind braucht kein Konto.
4. **Vertretung einrichten.** Auf der Seite des Kindes unter „Vertretung“ → „Vertretung einrichten“: das Elternteil wählen, als Beziehung „Elternteil oder Sorgeberechtigte“, und ankreuzen, was das Konto des Elternteils für das Kind tun darf. Für die Anmeldung zu Veranstaltungen genügt die erste Befugnis. In der Auswahl steht hinter jedem Namen der Benutzername des Kontos: Den Zugang bekommt das Konto, deshalb vor dem Einrichten prüfen, dass es das Konto des Elternteils ist. Einrichten kann das der Administrator der Website oder eine Organisationsleitung mit der Schutzstufe „medizinisch“; allen anderen zeigt die Seite an dieser Stelle einen Hinweis statt des Formulars.

Anmelden kann das Elternteil das Kind ab Version 0.4.0.

### Jemanden in der Verwaltung mitarbeiten lassen

1. Person anlegen und Konto verknüpfen, wie oben.
2. Unter „Zuständigkeiten“ → „Zuständigkeit vergeben“: Rolle wählen, dann „Ganze Organisation“ oder eine Veranstaltung, die höchste Schutzstufe und, wenn gewünscht, einen letzten Tag.
3. **Rolle in WordPress.** Mit der Zuständigkeit bekommt das Konto von selbst die gleichnamige Rolle in WordPress (auf einer deutschen Website „UOP Organisationsleitung“, „UOP Veranstaltungsleitung“, „UOP Mitarbeit“ oder „UOP Lesezugriff“; auf einer englischen „UOP Org Manager“, „UOP Event Manager“, „UOP Staff“ oder „UOP Viewer“), zusätzlich zu den Rollen, die es schon hat. Unter „Benutzer“ ist dafür nichts zu tun. Beim nächsten Seitenaufruf sieht das Konto das Menü „OrgaVela“.

### Jemanden aus der Verwaltung herausnehmen

1. Auf der Seite der Person unter „Zuständigkeiten“ jede Zuständigkeit entziehen. „Entziehen“ führt zu einer Frage; erst „Ja, entziehen“ entzieht.
2. Mit der letzten Zuständigkeit einer Art verliert das Konto auch die gleichnamige Rolle in WordPress. Unter „Benutzer“ ist dafür nichts zu tun.
3. Erst danach lässt sich, wenn gewünscht, die Verknüpfung mit dem Konto lösen. Solange das Konto eine Zuständigkeit hat, lehnt die Seite das Lösen ab, damit keine Zuständigkeit übrig bleibt, die niemand mehr findet.

## Gut zu wissen

- **Name und Adresse** ändert, wer für die Organisation zuständig ist, aber nicht bei sich selbst und nicht bei jemandem, den er vertritt, gleich mit welcher Befugnis. Ein Mitarbeiter, der sein Kind anmelden darf, ändert also dessen Namen nicht selbst. Das macht eine zweite Person aus der Verwaltung oder der Administrator der Website.
- **Die E-Mail-Adresse** einer Person dient nur der Kontaktaufnahme. Sie verknüpft nie von selbst mit einem Konto, auch wenn ein Konto dieselbe Adresse hat.
- **Das eigene Konto:** Niemand verknüpft das eigene Konto, gibt sich selbst eine Zuständigkeit oder richtet sich selbst als Vertretung ein. Ebenso löst niemand die Verknüpfung des eigenen Kontos, entzieht sich selbst eine Befugnis oder beendet die eigene Beziehung zu jemandem, den er vertritt. Wer eine Person vertritt, richtet für sie auch keine weitere Vertretung ein und verknüpft ihr kein Konto; dasselbe gilt für die eigene Person. Ausgenommen ist der Administrator der Website.
- **Ein Konto ist höchstens eine Person** der Organisation.
- **Verknüpfung lösen:** Geht erst, wenn das Konto keine Zuständigkeit in der Organisation mehr hat. Das Konto bleibt in WordPress. Was es wegen einer Beziehung dieser Person für andere tun durfte, endet. Ein Elternteil ohne Verknüpfung handelt also nicht mehr für sein Kind, bis Verknüpfung und Vertretung neu eingerichtet sind.
- **Schutzstufe:** Niemand vergibt eine höhere Schutzstufe, als die eigene Zuständigkeit hat. Über „persönlich“ hinaus reichen nur Organisationsleitung und Veranstaltungsleitung.
- **Letzter Tag:** Die Zuständigkeit gilt, bis dieser Tag in der Zeitzone der Website zu Ende ist. Leer heißt: bis sie entzogen wird. Wer die Organisation selbst nur bis zu einem Tag verwaltet, vergibt keine Zuständigkeit, die länger gilt. Für Verknüpfungen und Vertretungen gilt diese Grenze nicht.
- **Dieselbe Rolle noch einmal vergeben** (für denselben Bereich) ersetzt die frühere Vergabe. So lassen sich Schutzstufe und letzter Tag ändern.
- **Rolle in WordPress:** Sie folgt den Zuständigkeiten. Eine Zuständigkeit mit einem letzten Tag nimmt die Rolle mit, wenn das Konto nach diesem Tag das nächste Mal eine Seite aufruft; die Rechte enden schon mit dem Tag selbst. Wer unter „Benutzer“ die Rolle eines Kontos ändert, nimmt ihm die Rollen seiner Zuständigkeiten nicht: Sie kommen sofort zurück. Wer jemandem die Arbeit im Plugin nehmen will, entzieht die Zuständigkeit. Eine Rolle, die jemand von Hand vergeben hat, ohne dass es je eine Zuständigkeit dafür gab, lässt das Plugin stehen. In der Berechtigungsprüfung des Plugins bewirkt sie allein nichts; sie zeigt aber das Menü „OrgaVela“, und die beiden Leitungsrollen bringen das Hochladerecht für die Mediathek mit. Wer das nicht will, nimmt die Rolle unter „Benutzer“ wieder weg. Setzt jemand ein Konto unter „Benutzer“ auf eine Rolle des Plugins, für die es früher eine Zuständigkeit hatte und jetzt keine mehr, nimmt das Plugin diese Rolle sofort wieder, und das Konto behält die Rollen, die es vorher hatte. Nach einer Aktualisierung von einem Stand vor 0.3.0 gleicht das Plugin die Rollen der Konten mit Zuständigkeiten einmal von selbst ab (bis zu 1.000 Konten). Steht an einer Zuständigkeit, dass dem Konto die Rolle fehlt, hat etwas anderes auf der Website sie genommen: die Zuständigkeit noch einmal vergeben.
- **Rückfrage:** „Entziehen“, „Beenden“ und „Verknüpfung lösen“ führen zu einer Frage auf derselben Seite. Bis zur Antwort „Ja, …“ ist nichts geändert; „Abbrechen“ führt zurück.
- **Beziehung beenden** entzieht auch alles, was ein Konto ihretwegen tun durfte. Eine einzelne Befugnis lässt sich auch für sich entziehen.
- **Sofort wirksam:** Nach der Antwort „Ja, …“ gilt „Beenden“, „Entziehen“ und „Verknüpfung lösen“ sofort. Alles davon lässt sich neu einrichten.
- **Eine abgelehnte Eingabe bleibt stehen** und kann berichtigt werden. Ausnahme: Hat jemand anderes die Person inzwischen geändert, zeigt die Seite den neuen Stand.
- **Archivierte Personen** lassen sich nicht ändern. Zugriff, den andere auf sie haben, lässt sich weiterhin entziehen.
- **Gleichzeitiges Bearbeiten:** Hat jemand anderes die Person inzwischen geändert, wird die eigene Eingabe abgelehnt. Die Seite zeigt Name und Adresse im neuen Stand; prüfen, die eigene Änderung noch einmal eintragen und speichern.
- **Die Liste** zeigt 50 Personen je Seite; „Weitere Personen“ blättert weiter. Die Suche findet den Text an jeder Stelle des Namens. Wird eine Person umbenannt, während jemand blättert, kann eine Seite Personen auslassen; die Liste neu öffnen.
- **Gleiche Namen:** In der Auswahl der Vertretung steht hinter jedem Namen der Benutzername des Kontos; er unterscheidet auch zwei Personen gleichen Namens. Haben zwei Veranstaltungen denselben Titel, steht die Nummer der Veranstaltung dahinter.
- **Noch nicht möglich:** Personen archivieren, zusammenführen oder löschen (Version 0.7.0); Geburtsdatum und die Angaben zu eigenen Profilfeldern auf dieser Seite (Paket 0.4-F; die Felder selbst legt die Seite „Profilfelder“ fest, siehe [Kurzanleitung](kurzanleitung-profilfelder-einwilligungen.md)).

## Meldungen der Seite

Eine Meldung, die auf „Es wurde nichts geändert.“ endet, heißt: Gespeichert ist der Stand von vorher. Die Tabelle nennt den Anfang der Meldungen.

| Meldung | Bedeutung |
|---|---|
| Diese Person ist nicht verfügbar. | Es gibt sie nicht, oder das Konto darf sie nicht sehen. Die Seite unterscheidet das mit Absicht nicht, bei keinem Schritt. |
| Keine Berechtigung für diese Änderung. Es wurde nichts geändert. | Das Konto sieht die Person, darf diesen Schritt aber nicht ausführen. |
| Die Person wurde inzwischen von jemand anderem geändert. | Die Seite zeigt den neuen Stand. Die eigene Änderung noch einmal eintragen und speichern. |
| Es wurde kein Konto mit diesem Benutzernamen oder dieser E-Mail-Adresse gefunden. | Schreibweise prüfen; sonst legt ein Administrator der Website das Konto an. |
| Dieses Konto ist mit einer anderen Person der Organisation verknüpft. | Zuerst dort die Verknüpfung lösen. |
| Für das eigene Konto richtet das niemand selbst ein und nimmt es niemand selbst weg. | Das macht eine zweite Person, die die Organisation verwaltet, oder der Administrator der Website. |
| Dieses Konto hat noch Zuständigkeiten. | Zuerst alle Zuständigkeiten entziehen, dann die Verknüpfung lösen. |
| Deine eigene Zuständigkeit hat einen letzten Tag. | Einen letzten Tag wählen, der nicht nach dem eigenen liegt. |
| Eine Vertretung kann Daten der Person bis zur Schutzstufe „medizinisch“ sehen. (Hinweis statt des Formulars) | Die Vertretung richtet jemand ein, dessen Zuständigkeit bis zu dieser Stufe reicht, oder der Administrator der Website. |
| Mit einer Verknüpfung sieht das Konto, was die Person sehen darf, bis zur Schutzstufe „medizinisch“. (Hinweis statt des Formulars) | Das Konto verknüpft jemand, dessen Zuständigkeit bis zu dieser Stufe reicht, oder der Administrator der Website. |
| Diese Person hat kein Konto. Bitte zuerst ein Konto verknüpfen. | Eine Zuständigkeit bekommt ein Konto, keine Person. |
| Diese Rolle erreicht keine Daten über der Stufe „persönlich“. | Für Mitarbeit und Lesezugriff höchstens „persönlich“ wählen. |
| Eine höhere Schutzstufe als die eigene lässt sich nicht vergeben. | Eine niedrigere Stufe wählen. |
| Der letzte Tag muss heute oder später sein. | Der Tag liegt in der Vergangenheit, oder es gibt ihn nicht. |
| Das gibt es nicht mehr. Es wurde nichts geändert. | Es wurde inzwischen beendet oder entzogen, oder das Konto darf es nicht entziehen. |
