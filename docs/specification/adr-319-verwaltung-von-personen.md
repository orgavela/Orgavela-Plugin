# ADR 319 – Verwaltung von Personen: eine Seite, Name und Adresse als Felder, Konten, Zuständigkeiten und Vertretung

**Status:** Angenommen mit Roadmap-Paket 0.3-D. Die Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Freigabe getroffen (14. Dezember 2026: alle Stufen der Roadmap freigegeben). Keine lockert eine Regel aus ADR 311, 312 oder 315; mehrere verschärfen (Nummer 2, 4, 5 und 6), vier davon nach der unabhängigen Zweitprüfung ([Bericht](../operations/zweitpruefung-0.3.0.md), Abschnitt 4; [ADR 315](adr-315-rechte-und-zugangswege.md), Nachtrag zu 0.3-D). Sechs Fragen gehen an den Betreiber, siehe „Offen für den Betreiber“.
**Datum:** 15. Dezember 2026
**Scope:** Personen anlegen und bearbeiten, Konto verknüpfen und lösen, Zuständigkeiten vergeben und entziehen (auch für eine einzelne Veranstaltung), Kind und Vertretung einrichten. Das Datenmodell bleibt unverändert.
**Auslöser:** Evaluation E4: F6-02 ([Bericht](../evaluation/E4_PRS_BRANCHES.md)); Entscheidung D1-1, Variante A ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 2).

## Kontext

Die Dienste für Personen, Verknüpfung, Zuständigkeit, Beziehung und Vertretung gibt es seit 0.2.0. Erreichbar waren sie von nirgendwo: Die Evaluation stellte fest, dass sich mit den ausgelieferten Oberflächen nichts einrichten ließ und die Tests das mit Hilfsskripten und direktem SQL erledigten (F6-02). Solange das so ist, arbeitet mit dem Plugin praktisch nur der Administrator der Website.

Nach D1-1 melden Eltern ihre Kinder über das eigene Konto an, und ein Verwalter richtet die Vertretung ein. Dafür braucht es genau diesen Weg in der Verwaltung: Kind anlegen, Elternteil anlegen und mit einem Konto verknüpfen, Vertretung einrichten.

## Entscheidung

### 1. Eine Seite „Personen“

- Ein Menüpunkt „Personen“ in der Verwaltung, sichtbar für Konten mit dem Recht `uop_view_people`. Die Seite kommt ohne Skripte aus und ist mit der Tastatur bedienbar; jedes Feld hat eine Beschriftung, jede Schaltfläche in einer Tabelle nennt für Vorlesegeräte, worauf sie wirkt.
- Die Seite zeigt eine Liste und, je Person, eine Seite mit vier Teilen: Name und Adresse, Konto, Zuständigkeiten, Vertretung.
- **Die Seite entscheidet nichts.** Was ein Konto sieht und welche Formulare es bekommt, sagt der Lesedienst (`PersonReadService`) anhand der Berechtigungsprüfung; jeden Schritt führt ein Dienst der Anwendung aus, der das Recht selbst noch einmal prüft. Ein Formular zählt nur mit der Signatur von WordPress für genau dieses Konto und genau diese Person.
- Ein Schritt an einer Person, die das Konto nicht sehen darf, bekommt dieselbe Antwort wie für eine Person, die es nicht gibt („Diese Person ist nicht verfügbar.“), bei jedem Schritt.

### 2. Name und Adresse sind Felder der Schutzstufe „persönlich“

- Name und Kontaktadresse einer Person werden wie Profilfelder behandelt: Schutzstufe „persönlich“, die Person selbst und eine Vertretung sehen sie, **ändern** kann sie nur, wer für die Organisation zuständig ist (`person.edit`).
- Damit gilt Regel 15 aus [ADR 315](adr-315-rechte-und-zugangswege.md) auch hier: Wer für die Organisation zuständig und zugleich diese Person oder ihre Vertretung ist, ändert Name und Adresse nicht selbst; das macht ein zweiter Verwalter oder der Administrator der Website. Das ist eine Verschärfung gegenüber dem Stand vor diesem Paket, in dem es das Ändern gar nicht gab.
- **Vertretung ist, wer irgendeine Befugnis für die Person hat,** nicht nur „Profil ändern“. Ein Mitarbeiter, der sein Kind nur anmelden darf, ändert dessen Namen also ebenfalls nicht selbst (Zweitprüfung R-02). Die Regel lässt sich nicht selbst abstreifen: Niemand löst die Verknüpfung des eigenen Kontos, entzieht sich selbst eine Befugnis oder beendet eine Beziehung, an der eine eigene Befugnis hängt. Ausgenommen ist jeweils der Administrator der Website.
- Ein Name ist eine Zeile lesbarer Text: gültiges UTF-8, keine Steuerzeichen, kein Leerraum am Rand, höchstens 191 Zeichen. Das prüft der Dienst für jeden Zugang; die Seite räumt vorher auf, was ein Formular schickt.
- Ändern prüft zuerst, ob die Person inzwischen von jemand anderem geändert wurde, und lehnt dann ab („veraltet“), bevor der Inhalt geprüft wird. Speichern ohne Änderung legt keine neue Fassung an und schreibt nichts ins Protokoll.
- Eine Zuständigkeit, deren Schutzstufe nicht bis „persönlich“ reicht, sieht weder Namen noch Adressen. Ihre Liste ist nach der Reihenfolge des Anlegens geordnet und lässt sich nicht durchsuchen, denn eine Suche nach Namen würde Namen verraten.
- Eine archivierte Person lässt sich nicht ändern. Zugriff, den andere auf sie haben, lässt sich weiterhin entziehen.

### 3. Wer die Liste sieht

- Die Liste ist für Konten mit einer Zuständigkeit für die **ganze Organisation**, deren Rolle Personen ansehen darf, und für den Administrator der Website.
- Wer nur für eine einzelne Veranstaltung zuständig ist, bekommt die Liste nicht. Die Liste der Teilnehmenden einer Veranstaltung kommt mit Paket 0.6-A.
- Eine Person mit Konto ohne Zuständigkeit (ein Elternteil) hat kein Recht von WordPress für die Seite. Der Lesedienst zeigt ihr sich selbst und die Personen, die sie vertritt, und nichts darüber hinaus; das ist die Grundlage für das Portal (0.4.0).
- Beziehungen und Vertretungen einer Person sieht nur, wer für die ganze Organisation zuständig ist und persönliche Daten erreicht. Den Benutzernamen eines verknüpften Kontos sieht nur, wer die Verknüpfung lösen oder Zuständigkeiten vergeben darf. Zuständigkeiten sieht nur, wer die Organisation verwaltet.
- Die Liste zeigt 50 Personen je Seite und blättert über die letzte gezeigte Person weiter, nicht über Seitenzahlen. Die Suche findet den eingegebenen Text an jeder Stelle des Namens; `%` und `_` sind gewöhnliche Zeichen.

### 4. Konto verknüpfen und lösen

- Ein Konto wird genau benannt: mit seinem Benutzernamen oder seiner E-Mail-Adresse. Eine Suche über die Konten der Website gibt es nicht; sie würde zeigen, wer ein Konto hat. Das Konto muss in WordPress bestehen. Konten legt ein Administrator der Website an.
- Eine Adresse verknüpft nie von selbst: Dass die Kontaktadresse einer Person der eines Kontos gleicht, hat keine Wirkung.
- Ein Konto ist in einer Organisation höchstens eine Person. Der Versuch, es mit einer zweiten zu verknüpfen, wird mit einer eigenen Meldung abgelehnt.
- Niemand verknüpft das eigene Konto (ADR 315 Nummer 9); ausgenommen ist der Administrator der Website.
- **Verknüpfen kann nur, wer selbst Daten bis zur Schutzstufe „medizinisch“ erreicht** (ADR 315 Nummer 17): die Organisationsleitung mit der höchsten Schutzstufe und der Administrator der Website. Mit der Verknüpfung sieht das Konto, was die Person von sich selbst sehen darf; niemand gibt mehr weiter, als er selbst hat. Wem die Reichweite fehlt, dem zeigt die Seite statt des Formulars einen Hinweis. Lösen verlangt sie nicht.
- **Lösen** entfernt die Verknüpfung. Zugleich endet, was das Konto wegen einer Beziehung dieser Person für andere tun durfte (Verschärfung: Die Vertretung eines Kindes hängt an der Person des Elternteils, nicht am Konto). Das Konto selbst bleibt in WordPress, wie es ist.
- **Solange das Konto eine Zuständigkeit in der Organisation hat, wird nicht gelöst.** Zuständigkeiten stehen auf der Seite der Person und werden dort entzogen; ohne Verknüpfung fände sie niemand mehr, sie würden aber weiter wirken (Zweitprüfung R-03). Die Reihenfolge ist also: erst alle Zuständigkeiten entziehen, dann lösen. Zuständigkeiten in einer anderen Organisation halten die Verknüpfung nicht.
- Niemand löst die Verknüpfung des eigenen Kontos (siehe Nummer 2); ausgenommen ist der Administrator der Website.

### 5. Zuständigkeiten

- Eine Zuständigkeit bekommt das Konto einer Person: eine der vier Rollen (Organisationsleitung, Veranstaltungsleitung, Mitarbeit, Lesezugriff), für die ganze Organisation oder für eine einzelne Veranstaltung, mit einer höchsten Schutzstufe und wahlweise einem letzten Tag.
- Es gelten die Regeln der Dienste aus 0.2.0: Niemand vergibt eine höhere Schutzstufe als die eigene; über „persönlich“ hinaus reichen nur die beiden leitenden Rollen; niemand gibt dem eigenen Konto eine Zuständigkeit.
- Der letzte Tag ist ein Tag der Website: Die Zuständigkeit gilt, bis in der Zeitzone der Website der nächste Tag beginnt. Wo die Uhren um Mitternacht vorgestellt werden, ist das der erste Augenblick, den es gibt. Ein Tag, den es nicht gibt, oder ein vergangener wird abgelehnt.
- **Wer die Organisation nur befristet verwaltet, vergibt keine Zuständigkeit, die länger gilt als die eigene** (Zweitprüfung R-05). Sonst ließe sich die Befristung über ein zweites Konto aufheben. Wer unbefristet verwaltet, und der Administrator der Website, vergeben ohne diese Grenze.
- Zahlen eines Formulars (Veranstaltung, Fassung) sind Ziffern und sonst nichts. Ein verformter Wert wird abgelehnt und nie als „ganze Organisation“ oder „unbefristet“ gelesen; dasselbe gilt für ein Feld, das als Gruppe statt als einzelner Text ankommt (Zweitprüfung R-08).
- Dieselbe Rolle für denselben Bereich noch einmal zu vergeben, ersetzt die frühere Vergabe (Schutzstufe, letzter Tag).
- **Nachtrag vom 15.12.2026: Dieser Punkt ist durch [ADR 322](adr-322-menue-rollen-und-rueckfragen.md) Nummer 3 ersetzt.** Das Plugin vergibt und nimmt die Rolle seit Paket 0.3-G selbst; die Spalte „Rolle in WordPress“ gibt es nicht mehr. Der frühere Wortlaut:
- **Das Plugin ändert keine Rollen von WordPress.** Eine Zuständigkeit wirkt nur, wenn das Konto auch die gleichnamige Rolle in WordPress hat; die vergibt ein Administrator der Website. Die Seite zeigt je Zuständigkeit, ob die Rolle vorhanden ist oder fehlt. Ob das Plugin die Rolle künftig selbst vergeben soll, entscheidet der Betreiber (siehe unten).

### 6. Kind und Vertretung

- Ein Kind wird angelegt wie jede andere Person. Es braucht kein Konto.
- „Vertretung einrichten“ auf der Seite der vertretenen Person legt in einem Schritt die Beziehung an (Elternteil oder Sorgeberechtigte; Vertretung im Auftrag) und erteilt dem Konto der vertretenden Person, was angekreuzt ist: die Person anmelden und diese Anmeldungen verwalten, ihr Profil ändern, ihr Profil ansehen. Entweder gelingt alles oder nichts (`RepresentationService`).
- Zur Wahl stehen nur aktive Personen mit einem Konto. Niemand richtet das eigene Konto als Vertretung ein; ausgenommen ist der Administrator der Website.
- **Die Auswahl nennt hinter jedem Namen den Benutzernamen des Kontos, und die Tabelle „Wer für diese Person handeln darf“ ebenso.** Den Zugang bekommt das Konto. Einen Namen ändert jeder, der Personen bearbeitet; ein Mitarbeiter könnte der Person eines eigenen zweiten Kontos den Namen eines Elternteils geben, das noch kein Konto hat, und eine Leitung richtete dann arglos das falsche Konto ein (Nachprüfung N-03). Der Benutzername unterscheidet auch zwei Personen gleichen Namens.
- **Wer eine Person vertritt oder diese Person ist, öffnet für sie keinen weiteren Zugang** (ADR 315 Nummer 17): keine weitere Vertretung und, für die vertretene Person, kein verknüpftes Konto. Das macht ein zweiter Verwalter oder der Administrator der Website (Nachprüfung N-02).
- **Eine Vertretung richtet nur ein, wer selbst erreicht, was eine Vertretung erreichen kann:** Daten der Person bis zur Schutzstufe „medizinisch“, lesend und ändernd. Das sind die Organisationsleitung mit der höchsten Schutzstufe und der Administrator der Website. Ohne diese Regel könnte eine Leitung mit niedrigerer Schutzstufe eine Person anlegen, ein zweites Konto verknüpfen, es als Vertretung einrichten und darüber lesen und ändern, was ihr die eigene Stufe verwehrt (Zweitprüfung R-01, Schwere „hoch“). Dieselbe Regel gilt im Dienst für einzelne Befugnisse (`DelegationService::grant`). Wem die Reichweite fehlt, dem zeigt die Seite statt des Formulars einen Hinweis. **Entziehen und Beenden** verlangen sie nicht: Das schließt nur.
- Eine Beziehung allein gibt keinen Zugriff (ADR 315). Mit dem Ende einer Beziehung endet, was ein Konto ihretwegen durfte. Eine einzelne Befugnis lässt sich auch für sich entziehen.
- Die Seite einer Person zeigt beide Richtungen: wer für sie handeln darf, und für wen sie handelt. Entzogen wird auf der Seite der Person, für die etwas gilt. Niemand entzieht eine Befugnis des eigenen Kontos oder beendet die Beziehung, an der sie hängt (siehe Nummer 2).
- Altersnachweis, doppelte Einwilligung und das Anlegen eines Kindes durch die Eltern selbst sind nach D1-1 nicht Teil von 1.0.0.

## Grenzen

- Die Seite arbeitet mit der Organisation der Website (`uop_default_organization_id`). Mehrere Organisationen auf einer Website bedient sie nicht.
- Personen archivieren, zusammenführen oder löschen kommt mit Version 0.7.0 (Aufbewahrung und Löschung).
- Für Personen gibt es keine REST-Adressen. Sie kommen mit den Listen in 0.6-A.
- Profilfelder einer Person (Geburtsdatum und eigene Felder der Organisation) zeigt die Seite noch nicht. Paket 0.3-E verwaltet die Felder selbst ([ADR 320](adr-320-profilfelder-und-einwilligungstexte.md)); die Angaben einer Person folgen mit Paket 0.4-F (geändert am 15. Dezember 2026, vorher war 0.3-E genannt).
- Die Liste der vertretenden Personen im Formular „Vertretung einrichten“ zeigt höchstens 50 und lässt sich nach Namen eingrenzen.
- Je Person zeigt die Seite höchstens 200 Beziehungen, 200 Vertretungen und 200 Zuständigkeiten.
- „Beenden“, „Entziehen“ und „Verknüpfung lösen“ wirken sofort, ohne Rückfrage. Alles davon lässt sich neu einrichten. **Nachtrag vom 15.12.2026:** Seit Paket 0.3-G fragt die Seite vorher nach ([ADR 322](adr-322-menue-rollen-und-rueckfragen.md) Nummer 4). Eine Zuständigkeit, die noch nicht begonnen hat, nennt ihren ersten Tag.
- Einen Test im Browser gibt es für die Seite noch nicht; geprüft sind ihre Ausgabe und jeder Schritt ihrer Formulare.
- Regel 15 hängt an den Einträgen, die es gibt. Nimmt ein zweiter Verwalter einer Leitung die Vertretung ihres Kindes weg, ist das Kind für sie eine Person wie jede andere. Das ist gewollt und steht im Protokoll.
- Die Liste blättert über die letzte gezeigte Person weiter. Wird genau diese Person zwischen zwei Seiten umbenannt, kann die nächste Seite Personen auslassen oder doppelt zeigen; die Liste neu zu öffnen, behebt es (Zweitprüfung R-06).
- Eine Zuständigkeit mit Beginn in der Zukunft kann nur ein Dienst anlegen; die Seite zeigt ihren Beginn nicht. Eine archivierte Person als Vertretung wird mit der allgemeinen Meldung abgelehnt (R-13).
- Wer verknüpfen darf, erfährt beim Verknüpfen, ob es ein Konto mit dem genannten Namen gibt. Den Benutzernamen eines verknüpften Kontos sieht, wer die Verknüpfung lösen oder Zuständigkeiten vergeben darf, auch wenn die eigene Schutzstufe nicht bis „persönlich“ reicht; das sind nur die Organisationsleitung und der Administrator der Website (R-14).
- Die Sortierung nach Namen hat keinen eigenen Index; das wird ab einigen tausend Personen spürbar und gehört zu den Lasttests (0.9.0). Zwei Personen können sich gegenseitig vertreten; das Plugin verhindert es nicht (R-16).

## Offen für den Betreiber

**Am 15. Dezember 2026 hat der Betreiber alle Fragen dieses Abschnitts entschieden, jeweils wie empfohlen** ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 2): Das Plugin vergibt und nimmt die Rolle in WordPress selbst (umgesetzt mit Paket 0.3-G); eine Person ändert im Portal ihre Adresse, nicht ihren Namen (Paket 0.4-E); Nummer 3, 5 und 6 bleiben, wie sie sind, und Vertretungen einer befristeten Leitung gelten über deren Frist hinaus. Die Fragen stehen hier, wie sie gestellt wurden.

1. **Rolle in WordPress.** Soll das Vergeben einer Zuständigkeit dem Konto auch die gleichnamige Rolle des Plugins in WordPress geben (zusätzlich zu den Rollen, die es hat) und das Entziehen der letzten solchen Zuständigkeit sie wieder nehmen? Empfehlung: ja. Ohne das kann eine Organisationsleitung, die kein Administrator der Website ist, niemanden vollständig einsetzen; die Rollen des Plugins tragen nur Rechte des Plugins, die ohne Zuständigkeit nichts öffnen. Bis zur Entscheidung gilt die vorsichtige Fassung aus Nummer 5.
2. **Eigener Name.** Eine Person ändert Name und Kontaktadresse nicht selbst (Nummer 2). Soll sie das im Portal können? Empfehlung: die Adresse ja, den Namen nein, mit Version 0.4.0.
3. **Wer ein Konto verknüpft oder eine Vertretung einrichtet.** Seit der Zweitprüfung nur, wer die höchste Schutzstufe erreicht (Nummer 4 und 6). Für einen kleinen Verein heißt das: Die Organisationsleitung bekommt die Schutzstufe „medizinisch“, oder der Administrator der Website verknüpft Konten und richtet Vertretungen ein. Empfehlung: so lassen. Die Alternative wäre, dass zwei Verwalter gemeinsam einrichten; das wäre mehr Aufwand in der Bedienung.
4. **Mitarbeiter mit eigenem Kind.** Wer sein Kind vertritt, ändert dessen Namen und Adresse nicht selbst, gleich welche Befugnis er hat (Nummer 2). Es ist dieselbe Regel wie für die eigenen Angaben. Am 15.12.2026 entschieden: Sie bleibt als Voreinstellung; eine Einstellung je Organisation ist für Paket 0.6-A vorgemerkt ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 2).
5. **Verknüpfung lösen nur ohne Zuständigkeiten** (Nummer 4). Empfehlung: so lassen.
6. **Befristete Leitung** vergibt keine Zuständigkeit über den eigenen letzten Tag hinaus (Nummer 5). Empfehlung: so lassen. Verknüpfungen und Vertretungen, die sie einrichtet, gelten weiter (Nachprüfung N-04). Sollen auch sie mit der Frist enden? Empfehlung: nein; eine Familie soll nicht ihre Vertretung verlieren, weil die Leitung wechselt, und einrichten kann sie ohnehin nur eine Leitung mit der höchsten Schutzstufe.

## Kompatibilität, Migration, Abnahme

- Keine Migration.
- Ein neues Ereignis über den Hook `uop_domain_event`: `person.updated`. Lösen einer Verknüpfung meldet wie bisher `person.account_unlinked`, jetzt auch, wenn ein Verwalter löst. Ereignisse tragen öffentliche Kennungen, keine Inhalte.
- Der Versuch, ein Konto mit einer zweiten Person derselben Organisation zu verknüpfen, wird jetzt als Konflikt mit eigener Meldung abgelehnt; bisher kam die allgemeine Ablehnung.
- Abnahme: `tests/Integration/PeopleTest.php` (die Abläufe der Seite am gestarteten Plugin mit echten Rollen und einer zweiten Organisation: Familie und Mitarbeiter einrichten als Organisationsleitung ohne Administratorrecht, Lesezugriff ändert nichts, Signatur der Formulare, deutsche Seite) und die Rechte-Matrix (`tests/Integration/PermissionMatrixTest.php`: jeder neue Dienst, jede Leseanfrage und jeder Schritt der Seite als jede Art von Konto, darunter eine Organisationsleitung mit der Schutzstufe „persönlich“ und ein Mitarbeiter, der eine Person nur anmelden darf). Je Befund der Zweitprüfung gibt es einen Test in `PeopleTest.php`. Die unabhängige Zweitprüfung und der Umgang mit ihren Befunden stehen im [Bericht](../operations/zweitpruefung-0.3.0.md), Abschnitt 4.

## Umkehr

- Rollen von WordPress mitvergeben: in `AssignmentService` nach erfolgreicher Vergabe die Rolle des Plugins ergänzen und beim Entzug der letzten Zuständigkeit dieser Rolle entfernen; die Spalte „Rolle in WordPress“ entfällt dann.
- Der Person das Ändern der eigenen Adresse erlauben: in `CoreFields` das Feld `primary_email` für die Person öffnen. Die Berechtigungsprüfung braucht dafür keine Änderung.
- Lösen einer Verknüpfung ohne Entzug der Vertretungen: nur mit einem neuen ADR, denn dann bliebe ein Konto Vertretung, das zu keiner Person mehr gehört.
- Vertretungen auch mit niedrigerer Schutzstufe einrichten: nur zusammen mit einer Grenze dafür, was die Vertretung dann erreicht (die Vertretung dürfte nie mehr sehen als die Person, die sie eingerichtet hat), und mit einem neuen ADR. Die Prüfung steht an einer Stelle: `PolicyService::delegation_reach()`.
