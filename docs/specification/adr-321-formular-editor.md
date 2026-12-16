# ADR 321 – Formular-Editor: eine Seite ohne Skripte, Meldung an der Eingabe, Bedingungen im Typ des gelesenen Feldes und Regeln, die sagen, welches Feld sie verletzt

**Status:** Angenommen mit Roadmap-Paket 0.3-F. Die Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Freigabe getroffen (14. Dezember 2026: alle Stufen der Roadmap freigegeben; 15. Dezember 2026, Entscheidung U-4: Der Editor soll sehr benutzerfreundlich sein, Ziehen und Ablegen folgt mit 0.6-E). Keine lockert eine Regel aus ADR 311, 312 oder 315. Nummer 6 und 7 verschärfen; Nummer 2 erlaubt einen leeren Entwurf und verlangt dafür beim Veröffentlichen mindestens ein Feld. Eine Frage geht an den Betreiber, siehe „Offen für den Betreiber“.
**Datum:** 15. Dezember 2026
**Scope:** Formulare anlegen; Felder hinzufügen, ändern, umsortieren und entfernen; festlegen, wann ein Feld gezeigt wird; veröffentlichen. Dazu vier Regeln für Entwürfe im Kern. Das Datenmodell bleibt unverändert.
**Auslöser:** Evaluation E4: M3-08, F3-10 ([Bericht](../evaluation/E4_PRS_BRANCHES.md)); offene Punkte aus den Zweitprüfungen ([Bericht 0.3.0](../operations/zweitpruefung-0.3.0.md), Abschnitte 1.5, 3.5 und 5.5; Issues 119, 123, 128); Entscheidung U-4 ([Entscheidungen](../ENTSCHEIDUNGEN.md)).

## Kontext

Formulare gibt es im Datenmodell seit 0.2.0, die Regeln für Entwürfe und Bedingungen seit 0.3-A, die REST-Adressen seit 0.3-C. Eine Oberfläche gab es nicht: Ein Formular entstand nur über die REST-Schnittstelle. Den Editor des alten Stands (eine React-Anwendung) hat die Evaluation nicht übernommen. Ihr Befund F3-10 nennt, was er nicht konnte: keine Fehler am Feld, keine Gruppierung, Fokus nach dem Entfernen verloren, Bedingungen mit mehreren Teilen nicht dargestellt und beim Speichern überschrieben, Einwilligung als getippte UUID, nicht übersetzbar. M3-08 verlangt die Auswahl der Einwilligung aus einer Liste.

Aus den Zweitprüfungen sind diesem Paket zugewiesen: Ein Vergleich muss zum Typ des gelesenen Feldes passen; eine Altersgrenze soll über die Altersregel führen und nicht über einen Datumsvergleich; Steuerzeichen in Titeln, Bezeichnungen und Auswahlmöglichkeiten ablehnen; jede Ausgabe dieser Texte schützen und das prüfen; eine abgelehnte Eingabe behalten; die Grenzen in der Oberfläche nennen.

## Entscheidung

### 1. Eine Seite „Formulare“, ohne Skripte

- Die Seite ist für Konten mit dem Recht `uop_manage_forms` (Aktion `form.manage`): Veranstaltungsleitung, Organisationsleitung und der Administrator der Website. Bis Paket 0.3-G hat sie einen eigenen Menüpunkt. **Nachtrag vom 15.12.2026:** Seit Paket 0.3-G steht sie im Menü „OrgaVela“ ([ADR 322](adr-322-menue-rollen-und-rueckfragen.md) Nummer 1).
- Drei Ansichten: die Liste der Formulare mit dem Formular zum Anlegen; ein Formular mit seinen Feldern; ein Feld.
- **Die Seite entscheidet nichts.** Was ein Konto sieht, sagt `FormReadService`; jeden Schritt führt `FormService` aus und prüft das Recht selbst. Wer Formulare nicht verwaltet, bekommt für jeden Schritt an jedem Formular dieselbe Antwort, ob es das Formular gibt oder nicht. Ein archiviertes Formular und ein Formular einer anderen Organisation gibt es auf der Seite für niemanden.
- **Die Seite kommt ohne Skripte aus.** Jeder Schritt ist ein Formular mit der Signatur von WordPress für genau dieses Konto und genau dieses Formular. Der Grund ist derselbe wie bei den anderen Seiten der Verwaltung: Sie ist mit der Tastatur und mit Vorleseprogrammen bedienbar, ohne dass dafür eigener Code nötig ist, und sie hat keine Angriffsfläche im Browser. Ziehen und Ablegen kommt mit 0.6-E dazu und setzt auf diese Seite auf; die Bedienung mit Tastatur und Schaltflächen bleibt.
- Jeder Schritt ersetzt den Entwurf über `FormService::save_draft` mit der Revision, die die Seite gezeigt hat. Hat inzwischen jemand anderes gespeichert, wird nichts überschrieben (Nummer 8).
- Was die Seite nicht kann, sagt „Grenzen“.

### 2. Ein Entwurf darf leer sein, eine Version nicht

- Ein Formular wird erst angelegt und dann gefüllt. Der Entwurf eines neuen Formulars hat deshalb kein Feld. Bisher verlangte die Regel für Entwürfe mindestens eines; das galt auch für die REST-Schnittstelle, wo ein Aufrufer ein Platzhalterfeld mitschicken musste.
- **Veröffentlicht wird nur ein Formular mit mindestens einem Feld.** Die Regel steht an zwei Stellen: im Dienst vor dem Veröffentlichen und in der Prüfung jeder Version, die gespeichert wird. Die Ablehnung hat einen eigenen Text und in der REST-Schnittstelle den Grund `draft_empty` (422).
- Für das Anlegen fragt die Seite nach Titel und Verwendung (Veranstaltung oder Organisation). Der Schlüssel ist freiwillig: Bleibt er leer, bildet die Seite ihn aus dem Titel und hängt eine Nummer an, wenn die Organisation ihn schon hat. Ein selbst gewählter Schlüssel, den es schon gibt, wird abgelehnt und nicht verändert.

### 3. Felder: Schlüssel und Typ stehen fest, sobald das Feld da ist

- Ein neues Feld kommt ans Ende. Es hat Bezeichnung, Typ, „muss beantwortet werden“, bei den Typen mit Auswahl die Auswahlmöglichkeiten und beim Typ „Einwilligung“ den Einwilligungstext. Der Schlüssel ist freiwillig und wird sonst aus der Bezeichnung gebildet; gibt es ihn im Formular schon, bekommt er eine Nummer.
- **Schlüssel und Typ lassen sich danach nicht mehr ändern.** Unter dem Schlüssel wird die Antwort gespeichert, und die Bedingungen anderer Felder nennen ihn; vom Typ hängt ab, welche Vergleiche eine Bedingung auf das Feld machen darf (Nummer 6). Wer einen anderen Typ will, entfernt das Feld und legt es neu an.
- **Ein Feld, von dessen Antwort ein anderes abhängt, wird nicht entfernt.** Die Seite nennt die abhängigen Felder und bietet das Entfernen erst an, wenn deren Bedingungen geändert sind. Entfernen steht nur auf der Seite des Feldes, nicht in der Liste: Es nimmt Bezeichnung, Auswahlmöglichkeiten und Bedingung mit, und die Seite hat keine Rückfrage. **Nachtrag vom 15.12.2026:** Seit Paket 0.3-G fragt die Seite vor dem Entfernen nach ([ADR 322](adr-322-menue-rollen-und-rueckfragen.md) Nummer 4).
- Ein Formular hat höchstens 100 Felder. Die Seite nennt, wie viele es hat.

### 4. Die Einwilligung wird ausgewählt (M3-08)

- Ein Einwilligungsfeld nennt seinen Einwilligungstext über eine Auswahl nach Titel. Angeboten werden die aktiven Einwilligungstexte der Organisation, die eine veröffentlichte Version haben; die Liste kommt aus `ConsentReadService`, den auch lesen darf, wer Formulare verwaltet (ADR 320 Nummer 1). Kein Feld der Seite nimmt eine Kennung als getippten Text.
- Ein Einwilligungsfeld ohne eigene Bezeichnung heißt wie sein Einwilligungstext.
- Nennt ein Feld einen Text, der inzwischen archiviert ist, bleibt diese Wahl beim Ändern des Feldes bestehen und ist als solche beschriftet. Das Veröffentlichen lehnt ab und sagt, was fehlt.
- Wer auch Einwilligungstexte verwaltet, bekommt den Verweis auf deren Seite.

### 5. Wann ein Feld gezeigt wird

Die Seite bietet drei Möglichkeiten an:

- **Immer.**
- **Abhängig von der Antwort auf ein anderes Feld dieses Formulars:** Feld, Vergleich, Wert. Die Vergleiche sind nach dem Typ gruppiert, für den sie gedacht sind: „ist ausgefüllt“ und „ist leer“ für jeden Typ; „ist genau“ und „ist nicht“ für Text, Zahl, Datum und die Auswahl einer Möglichkeit; „enthält“ und „enthält nicht“ für die Auswahl mehrerer; „kleiner“, „höchstens“, „größer“, „mindestens“ für Zahlen; „vor“ und „nach“ für ein Datum; „angekreuzt“ und „nicht angekreuzt“ für Ja oder Nein.
- **Für ein Alter zu Beginn der Veranstaltung** (nur bei Formularen für Veranstaltungen): „mindestens“ oder „jünger als“ und ein Alter von 0 bis 150. Das ist die Altersregel aus ADR 311: Sie liest das Geburtsdatum des Profils, das die Organisation eingetragen hat. Die Seite sagt dazu, dass ein Geburtsdatum, das jemand ins Formular tippt, nicht zählt, und dass eine Altersgrenze über diese Regel führt und nicht über einen Datumsvergleich (Issue 119).

Dazu gilt:

- **Die Seite schreibt den Wert im Typ des gelesenen Feldes.** Für eine Zahl eine Zahl (auch mit Komma eingegeben), für ein Datum `JJJJ-MM-TT` (auch als `TT.MM.JJJJ` eingegeben), für eine Auswahl genau eine ihrer Auswahlmöglichkeiten, für Ja oder Nein einen Wahrheitswert. Der Grund steht in ADR 312: Ein Wert anderer Art als die Antwort ergibt „unbekannt“, und ein Feld mit einer solchen Bedingung würde nie gezeigt.
- **Ein Vergleich, der zum Typ nicht passt, wird an der Eingabe abgelehnt,** ebenso ein Wert, der keine Zahl, kein Datum oder keine Auswahlmöglichkeit des Feldes ist.
- **Jede andere gespeicherte Bedingung wird gezeigt und behalten (F3-10).** Eine Bedingung mit mehreren Teilen oder eine, die das Profil liest, lässt sich über die REST-Schnittstelle schreiben. Die Seite zeigt sie Teil für Teil als verschachtelte Liste in Worten („Alles davon trifft zu“, „Mindestens eines davon trifft zu“, „Das trifft nicht zu“) und stellt die Wahl „Diese Bedingung behalten“ voran. Bezeichnung, Reihenfolge und alles andere lassen sich ändern, ohne dass die Bedingung sich ändert. Ersetzt wird sie nur, wenn jemand ausdrücklich eine der anderen Möglichkeiten wählt.
- **Die Seite nennt eine gespeicherte Bedingung nur dann ihre eigene, wenn sie sie genau so schreiben würde** (Zweitprüfung S-02, S-03). Geprüft wird das mit einer Gegenprobe: Aus der Wahl, die die Seite zeigen würde, wird die Bedingung noch einmal gebildet und mit der gespeicherten verglichen. Alles andere wird behalten, wie es ist: eine Zahl als Text, eine ganze Zahl mit Nachkommastelle, ein Datum in anderer Schreibweise, eine Auswahlmöglichkeit, die das Feld nicht hat, eine Gruppe mit einem Mitglied, dieselben Teile in anderer Reihenfolge, eine Altersregel in einem Formular ohne Veranstaltung. So schreibt „Feld speichern“ ohne Änderung nie eine Bedingung um.
- Zwei Felder können nicht voneinander abhängen. Die Meldung steht an der Auswahl des Feldes.

### 6. Ein Vergleich passt zum Typ des Feldes, das er liest (Verschärfung)

- **Im Entwurf:** „kleiner“, „höchstens“, „größer“, „mindestens“ lesen nur ein Zahlenfeld, „vor“ und „nach“ nur ein Datumsfeld des Formulars. Die Regel steht in `FormSchema` und gilt für jeden Weg, auch für die REST-Schnittstelle (Grund `condition_type`, 422) und in jeder Tiefe einer Bedingung.
- **Beim Veröffentlichen** gilt dasselbe für Vergleiche mit Profilfeldern; erst dann sind deren Typen bekannt.
- **Ein Datumsvergleich mit dem Geburtsdatum des Profils ist eine Altersgrenze unter anderem Namen.** Beim Veröffentlichen braucht er denselben Schutz wie die Altersregel: Das Profilfeld `date_of_birth` ist ein Datum, das weder die Person noch eine Vertretung ändern darf. Seit ADR 320 lässt sich ein solches Feld gar nicht anders festlegen; die Prüfung hält auch für Zeilen aus der Zeit davor.
- Bisher war ein unpassender Vergleich erlaubt. Er ergab immer „unbekannt“, und das Feld wurde nie gezeigt, ohne dass jemand erfuhr, warum.
- Bewusst nicht Teil der Regel: ob der Wert bei „ist genau“ zur Art der Antwort passt und ob eine genannte Auswahlmöglichkeit noch existiert. Das eine regelt ADR 312 („unbekannt“), das andere würde das Umbenennen einer Auswahlmöglichkeit an fremde Bedingungen binden. Die Seite achtet beim Schreiben auf beides; die REST-Schnittstelle bleibt hier, wie sie war.

### 7. Titel, Bezeichnungen und Auswahlmöglichkeiten sind Zeilen, die jemand lesen kann (Verschärfung)

- Für die Bezeichnung und die Auswahlmöglichkeiten eines Formularfeldes und für den Titel eines Formulars gilt jetzt dieselbe Regel wie für Profilfelder (ADR 320 Nummer 4): gültiges UTF-8, kein Steuerzeichen, kein Zeichen, das die Schreibrichtung umkehrt, kein Leerraum am Rand und mindestens ein sichtbares Zeichen. Nach der Zweitprüfung (S-15, S-16) ist die Regel für alle Zeilen genauer gefasst, siehe den Nachtrag in ADR 320: auch die Steuerzeichen oberhalb von ASCII, Zeilen- und Absatztrenner und jeder Leerraum am Rand werden abgelehnt, und sichtbar ist nur ein Buchstabe, eine Ziffer, ein Satzzeichen oder ein Symbol. Die Regel für Bezeichnung und Auswahlmöglichkeiten steht jetzt an einer Stelle für beide Arten von Feld (`FieldRules::validate_basics`).
- Markup und Zeichenreferenzen bleiben Text wie jeder andere. Jede Seite gibt sie Zeichen für Zeichen aus (`FormText::literal`, dann `esc_html` oder `esc_attr`); ein Test prüft das für jede Ansicht mit feindlichen Titeln, Bezeichnungen, Auswahlmöglichkeiten und Werten.
- **Veröffentlichte Versionen bleiben, wie sie sind.** Eine Version wird nie wieder geprüft oder geändert.
- **Ein Entwurf, der eine neuere Regel verletzt, bleibt erreichbar und lässt sich berichtigen.** `FormSchema::problems()` sagt, welches Feld für sich allein ungültig ist, welches Feld etwas Ungültiges über ein anderes sagt, welche Felder sich etwas teilen, das es nur einmal geben darf, und, wenn sonst nichts falsch ist, welche Felder auf einem Kreis von Bedingungen liegen. Die Seite markiert diese Felder in der Liste, nennt auf der Seite des Feldes die Regel und setzt beim Speichern die Meldung an die Eingabe. Solange ein anderes Feld ungültig ist, speichert sie nichts und sagt das.
- **Mehrere Felder, die einander im Weg stehen (Zweitprüfung S-01).** Der Dienst nimmt keinen Entwurf an, der eine Regel verletzt. Verstoßen zwei Felder je für sich gegen eine Regel, lässt sich deshalb keines einzeln berichtigen oder entfernen. Sind mehrere Felder markiert, bietet die Liste an, alle markierten Felder gemeinsam aus dem Entwurf zu entfernen; ein Feld, dessen Bedingung ein entferntes Feld liest, geht mit. Bei einem markierten Feld gibt es den Schritt nicht. Wer mehr retten will, schreibt den Entwurf über die REST-Schnittstelle neu. Solche Entwürfe entstehen nur aus Beständen von vor einer Regel oder an den Regeln vorbei, nicht über die Seite oder die Schnittstelle.
- Eine gespeicherte Bedingung, die selbst gegen eine Regel verstößt, lässt sich nicht behalten: Die Meldung steht an der Wahl, und „Immer“ oder eine neue Bedingung ersetzt sie.
- Ein Entwurf, den die Seite nicht Feld für Feld zeigen kann (kein JSON, eine andere Schemaversion, etwas neben der Liste der Felder, keine Liste von Feldern, ein Feld ohne brauchbaren Schlüssel, Typ oder Bezeichnung, ein Schlüssel doppelt), wird nicht gezeigt und nicht teilweise übernommen. Die Seite bietet an, mit einem leeren Entwurf neu zu beginnen, und nur für einen solchen Entwurf.

### 8. Eine abgelehnte Eingabe bleibt stehen, die Meldung steht an der Eingabe (F3-10, R-12)

- Die Seite nimmt ihre eigenen Formulare entgegen, bevor WordPress etwas ausgibt. Ein Schritt, der etwas geändert hat, führt mit einer Weiterleitung auf die Seite zurück, sodass ein erneutes Laden nichts wiederholt. **Ein abgelehnter Schritt wird in derselben Anfrage beantwortet:** mit der Seite, auf der er abgeschickt wurde, mit allem, was eingegeben war, und ohne dass etwas gespeichert wurde.
- Die Meldung steht an der Eingabe: als Text unter dem Feld, mit `aria-invalid` und über `aria-describedby` mit ihm verbunden. Oben auf der Seite steht eine Zusammenfassung mit `role="alert"`, die zu den Eingaben verweist. Die Schreibmarke steht in der ersten falschen Eingabe.
- Bezeichnung, Auswahlmöglichkeiten, Einwilligungstext und Bedingung eines Feldes stehen in **einem** Formular. Was daran falsch ist, wird auf einmal gesagt, und zwei Fehler in einem Feld blockieren sich nicht gegenseitig.
- **Veraltete Seite:** Hat jemand anderes inzwischen gespeichert, sagt die Seite das vor allem anderen, auch wenn der Schritt nichts geändert hätte, zeigt das Formular, wie es jetzt ist, und behält die Eingabe im Formular. Erneut abgeschickt, wird sie auf den neuen Stand angewendet. Felder werden über ihren Schlüssel angesprochen, nie über ihre Position: Eine veraltete Seite kann so nicht das falsche Feld treffen.
- Die Regeln, nach denen die Seite eine Meldung zuordnet, sind die des Dienstes (`FormSchema::problems()`); der Dienst prüft beim Speichern selbst noch einmal.

### 9. Umsortieren mit Tastatur und Schaltflächen, und wohin die Seite danach führt (U-4, F3-10)

- In der Liste hat jede Zeile „Nach oben“ und „Nach unten“; die erste Zeile hat kein „Nach oben“, die letzte kein „Nach unten“. Jede Schaltfläche nennt für Vorleseprogramme das Feld, das sie bewegt. Auf der Seite eines Feldes lässt es sich in einem Schritt an eine Position setzen.
- Nach einem Schritt führt die Adresse an die Stelle, um die es ging: nach dem Verschieben um eine Zeile zur selben Schaltfläche, solange das Feld in diese Richtung weiter kann, sonst zur anderen; nach dem Hinzufügen zur neuen Zeile; nach dem Entfernen zu dem Feld, das an die Stelle gerückt ist, oder zu „Feld hinzufügen“, wenn keines nachgerückt ist.
- Die Meldung nach dem Verschieben nennt das Feld und seine neue Position („steht jetzt an Position 2 von 5“) und wird vorgelesen (`role="status"`).

### 10. Die Grenzen stehen in der Oberfläche

Die Seite nennt: höchstens 100 Felder je Formular und wie viele es hat; dass die Bedingungen eines Formulars höchstens 100 verschiedene Profilfelder lesen; dass Schlüssel, Typ und Verwendung sich später nicht ändern lassen; dass eine veröffentlichte Version sich nie ändert und ein Einwilligungsfeld beim Veröffentlichen an den Wortlaut gebunden wird, den der Text dann hat.

## Folgen

- Entwürfe, deren Bezeichnungen oder Auswahlmöglichkeiten ein Steuerzeichen enthalten oder deren Bedingungen einen unpassenden Vergleich machen, lassen sich nicht mehr unverändert speichern oder veröffentlichen. Sie bleiben lesbar und lassen sich auf der Seite berichtigen (Nummer 7). Auf der Testseite gibt es noch keine Formulare.
- Die REST-Schnittstelle nimmt einen leeren Entwurf an und lehnt die Fälle aus Nummer 6 und 7 ab. Neue Gründe: `draft_empty`, `condition_type`. Wer über sie einen Entwurf mit einem unpassenden Vergleich gespeichert hat, bekommt beim nächsten Speichern 422.
- `GET /forms/{id}` meldet einen solchen Entwurf wie bisher mit `draft_problem: "invalid"`.

## Grenzen

- Ein Formular lässt sich auf der Seite nicht umbenennen, nicht archivieren und nicht kopieren; ein Feld lässt sich nicht kopieren. Dafür gibt es noch keinen Dienst.
- Bedingungen mit mehreren Teilen und Bedingungen, die andere Profilfelder lesen als das Geburtsdatum, schreibt die Seite nicht. Sie zeigt und behält sie.
- Ob die Altersregel in einem Formular steht, das zu keiner Veranstaltung gehört, prüft der Dienst nicht; die Seite bietet sie dort nicht an. Eine solche Regel ergibt „unbekannt“, das Feld wird nicht gezeigt.
- Ob der Entwurf sich von der veröffentlichten Version unterscheidet, zeigt die Seite nicht vorab; „Veröffentlichen“ sagt es („die veröffentlichte Version hat bereits genau diesen Inhalt“).
- Ein Formularfeld ist noch nicht mit einem Profilfeld verbunden: Was eine Antwort im Profil ändert, entscheidet die Anmeldung (ab 0.4.0).
- Formulare einer archivierten Organisation kann weiterhin niemand lesen (ADR 315 Nummer 8, Zweitprüfung N-13). Die Website hat eine Organisation; der Punkt kommt mit dem Archivieren von Organisationen.
- Der Hinweis „dieses Profilfeld wird von veröffentlichten Formularen gelesen“ beim Archivieren eines Profilfeldes fehlt weiter (ADR 320, Grenzen).
- Eine Auswahlmöglichkeit lässt sich umbenennen, während die Bedingung eines anderen Feldes sie nennt; die Bedingung trifft dann nicht mehr zu, und die Seite warnt nicht (Nummer 6, letzter Punkt; Zweitprüfung S-12).
- Die Meldung nach einem Schritt steht als Name aus einer festen Liste in der Adresse (`uop_notice`). Wer eine Adresse mit einem solchen Namen öffnet, sieht die Meldung, ohne dass etwas geschehen ist; ein fremder Text lässt sich so nicht anzeigen (Zweitprüfung S-09). Dasselbe gilt für die Seiten „Personen“, „Profilfelder“ und „Einwilligungstexte“. **Nachtrag vom 15.12.2026:** Seit Paket 0.3-G zählt die Meldung auf allen fünf Seiten nur mit einem Siegel für dieses Konto, diese Seite und diese Meldung ([ADR 322](adr-322-menue-rollen-und-rueckfragen.md) Nummer 5).
- Eine Zahl in einer Bedingung wird ohne Tausendertrennzeichen gelesen: „1.000“ ist eins. Die Meldung an der Eingabe sagt das.
- Die Seite ist ohne Skripte gebaut. Die Auswahl der Vergleiche passt sich deshalb nicht an das gewählte Feld an; die Gruppen und die Meldung an der Eingabe führen. Mit 0.6-E kann das besser werden.

## Offen für den Betreiber

| Frage | Vorschlag |
|---|---|
| Ein Datumsvergleich mit dem Geburtsdatum des Profils braucht jetzt denselben Schutz wie die Altersregel (Nummer 6). Das ist eine Verschärfung von ADR 311. Soll sie bleiben? | Ja. Sonst ließe sich eine Altersgrenze schreiben, die ein von der Person änderbares Geburtsdatum liest. |

## Nachweise

- `tests/Integration/FormScreenTest.php`: der Weg durch den Editor, Meldungen an der Eingabe, Bedingungen, Behalten einer Bedingung mit mehreren Teilen, Entfernen, veraltete Seite, Rechte und Signatur, Ausgabe als Text, Entwürfe, die eine Regel verletzen, Veröffentlichen, Grenzen, Beschriftungen und deutsche Texte.
- `tests/Integration/PermissionMatrixTest.php`: `test_the_page_for_forms_decides_like_the_matrix` mit jeder Art von Konto.
- `tests/Unit/M3DomainTest.php`: leerer Entwurf, Zeilenregel für Formularfelder, jeder Vergleich mit jedem Typ, `problems()`.
- `tests/Unit/PlainTextTest.php`: was eine Zeile ist, was etwas zeigt, was ein Einwilligungstext enthalten darf.
- `tests/Integration/RestTest.php`: leerer Entwurf, `draft_empty`, `condition_type` über die Schnittstelle.
- Unabhängige Zweitprüfung: [Bericht 0.3.0](../operations/zweitpruefung-0.3.0.md), Abschnitt 6, mit den Korrekturen danach und den Gegenproben.
