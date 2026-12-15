# ADR 320 – Profilfelder und Einwilligungstexte verwalten: zwei Seiten, Schutzstufe als Grenze, Versionen, die sich nie ändern, und eine vorbereitete Auswahl

**Status:** Angenommen mit Roadmap-Paket 0.3-E. Die Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Freigabe getroffen (14. Dezember 2026: alle Stufen der Roadmap freigegeben; 15. Dezember 2026: Voreinstellung für interne Felder und die große Auswahl an Angaben und Einwilligungen). Keine lockert eine Regel aus ADR 311, 312 oder 315; Nummer 2, 3 und 9 verschärfen. Nummer 9 und 10 und mehrere Einzelregeln kamen nach der unabhängigen Zweitprüfung dazu. Vier Fragen gehen an den Betreiber, siehe „Offen für den Betreiber“.
**Datum:** 15. Dezember 2026
**Scope:** Profilfelder einer Organisation festlegen, ändern, archivieren und zurückholen; Einwilligungstexte anlegen, als Versionen veröffentlichen, umbenennen, archivieren und zurückholen; eine vorbereitete Auswahl für beides. Das Datenmodell bleibt unverändert.
**Auslöser:** Evaluation E4: M3-01, M5-01, F5-12 ([Bericht](../evaluation/E4_PRS_BRANCHES.md)); Antworten des Betreibers zum ersten Einsatz (W-5, Frage 4 und 5) und zur Schutzstufe „intern“ ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 2).

## Kontext

Profilfelder und Einwilligungstexte gibt es im Datenmodell seit 0.2.0. Festlegen ließ sich ein Profilfeld nur über einen Dienst, den keine Oberfläche erreichte; ändern oder archivieren ließ es sich gar nicht. Für Einwilligungstexte gab es weder Dienst noch Seite: Ein Formular nennt die Version eines Einwilligungstextes, und diese Version entstand in den Tests durch direktes Schreiben in die Datenbank.

Die Evaluation hält drei Punkte fest. Feldtypen mit Schutzstufe und Zweck sind zu überarbeiten (M3-01). Einwilligungstexte als unveränderliche Versionen sind zu übernehmen (M5-01). Und: Ein neuer Einwilligungstext erreicht bereits veröffentlichte Formulare nicht, und nichts weist darauf hin (F5-12).

Der Betreiber will, dass ein Veranstalter Angaben und Einwilligungen aus einer großen Auswahl wählt, auch Gesundheits- und Ausweisangaben, und dass ein internes Feld für die Person in der Voreinstellung unsichtbar ist.

## Entscheidung

### 1. Zwei Seiten, zwei Rechte

- **„Profilfelder“** ist für Konten mit dem Recht `uop_manage_organization` (Aktion `organization.manage`): die Organisationsleitung und der Administrator der Website. Ein Profilfeld legt fest, was die Organisation über Personen wissen will; das ist eine Entscheidung der Leitung.
- **„Einwilligungstexte“** ist für Konten mit dem Recht `uop_manage_privacy` (Aktion `privacy.manage`): ebenfalls die Organisationsleitung und der Administrator der Website. Ein Einwilligungstext ist eine Erklärung, auf die sich die Organisation später beruft.
- **Lesen darf außerdem, wer Formulare verwaltet** (`form.manage`, also auch die Veranstaltungsleitung): die Liste der Profilfelder mit ihrer ganzen Festlegung (Schlüssel, Typ, Bezeichnung, Schutzstufe, was Person und Vertretung dürfen, Zweck, Hinweis zur Rechtsgrundlage, Aufbewahrungsklasse, Auswahlmöglichkeiten, Zustand), aber keine Antwort einer Person, und die Liste der Einwilligungstexte ohne ihren Wortlaut. Ein Formular fragt nach Profilfeldern und nennt einen Einwilligungstext; wer es baut, muss wissen, was es gibt. Die Seiten selbst bekommt die Veranstaltungsleitung nicht; der Formular-Editor (0.3-F) nutzt diese Listen.
- **Die Seiten entscheiden nichts.** Was ein Konto sieht und welche Formulare es bekommt, sagen die Lesedienste (`ProfileFieldReadService`, `ConsentReadService`) anhand der Berechtigungsprüfung; jeden Schritt führt ein Dienst aus (`ProfileService`, `ConsentService`), der das Recht selbst noch einmal prüft. Ein Formular zählt nur mit der Signatur von WordPress für genau dieses Konto und genau dieses Feld oder diesen Text.
- Beide Seiten kommen ohne Skripte aus und sind mit der Tastatur bedienbar; jedes Feld hat eine Beschriftung, Hilfetexte sind mit ihrem Feld verbunden, die Tabellen haben einen Namen, und der Verweis auf einen Eintrag nennt für Vorleseprogramme auch dessen Schlüssel. Meldungen stehen oben auf der Seite und werden vorgelesen: eine Ablehnung sofort (`role="alert"`), alles andere, wenn das Vorleseprogramm so weit ist (`role="status"`).

### 2. Niemand legt fest, was über der eigenen Schutzstufe liegt

- Ein Profilfeld hat eine Schutzstufe: öffentlich, intern, persönlich, sensibel, medizinisch. Wer für die Organisation arbeitet, liest und ändert Antworten nur bis zu der Stufe, die seine Zuständigkeit erreicht (ADR 315).
- **Wer ein Feld festlegt, ändert, archiviert oder zurückholt, muss dessen Schutzstufe selbst erreichen.** Eine Organisationsleitung mit der Stufe „persönlich“ legt kein medizinisches Feld an, ändert an einem medizinischen Feld nichts und senkt seine Stufe nicht. Beim Ändern gilt die Regel zweimal: für die Stufe, die das Feld hat, und für die, die es bekommen soll.
- Der Grund ist das Senken: Ein Feld von „medizinisch“ auf „persönlich“ zu stellen, öffnet seine Antworten für alle mit der Stufe „persönlich“. Das darf nur, wer diese Antworten ohnehin sieht. Das Anheben ist aus demselben Grund begrenzt wie das Vergeben von Zuständigkeiten: Niemand verwaltet, was er nicht erreicht.
- Geprüft wird an einer Stelle, mit derselben Berechtigungsprüfung wie für Antworten (`PolicyService::can` mit dem Feld). Für „sensibel“ und „medizinisch“ braucht das Konto also auch die Rechte für sensible Daten; die Rolle der Organisationsleitung hat sie.
- Die Seite bietet nur die Stufen an, die das Konto erreicht, und zeigt ein Feld darüber ohne Formular. Die Prüfung steht vor jeder Aussage über Inhalt und Zustand: Wer die Stufe nicht erreicht, bekommt immer dieselbe Antwort, ob das Feld archiviert ist, ob das Formular veraltet ist und ob die Eingabe gültig wäre. Dasselbe gilt für ein neues Feld auf einer Stufe darüber.
- **Welche Stufe eine Angabe braucht, entscheidet, wer das Feld festlegt.** Das Plugin kann einem Schlüssel nicht ansehen, was die Organisation darunter erfragt; eine Leitung mit der Stufe „intern“ kann also ein Feld mit beliebigem Schlüssel auf ihrer Stufe anlegen. Fest ist nur das Geburtsdatum (`date_of_birth`), das die Altersregeln lesen: Es ist mindestens „persönlich“, wer immer es festlegt oder ändert.
- Das Formular für ein neues Feld beginnt bei „persönlich“. Reicht die Zuständigkeit des Kontos nicht so weit, beginnt es bei der höchsten Stufe, die das Konto erreicht, nie von selbst bei „öffentlich“, solange eine höhere möglich ist.
- Das ist eine Verschärfung: Bisher konnte jede Organisationsleitung ein Feld jeder Stufe festlegen.

### 3. Ein internes Feld ist für die Person zu

- Ein neues Feld der Stufe „intern“ ist in der Voreinstellung für die Person weder sichtbar noch änderbar (Entscheidung des Betreibers vom 15. Dezember 2026). Für jede andere Stufe bleibt die Voreinstellung „die Person sieht und ändert“. Für eine Vertretung ist jedes neue Feld in der Voreinstellung zu.
- Die Voreinstellung steht an einer Stelle (`FieldRules::with_defaults`) und gilt für jeden Weg, auf dem ein Feld entsteht. Wer ein internes Feld ausdrücklich für die Person öffnet, kann das in den Grenzen von Nummer 9; die Seite bietet es an und nennt, was die Voreinstellung bedeutet.
- **Niemand ändert, was er nicht sieht.** „Ändern ohne sehen“ lehnt der Dienst für die Person und für die Vertretung ab. Eine Eigenschaft, die genannt wird, sagt etwas: Ein leerer Wert (`null`) für Schutzstufe oder Befugnis ist ungültig und nicht „wie üblich“.
- Die Voreinstellung wirkt beim Festlegen. Felder, die es schon gibt, ändert das Plugin nicht; wer die Stufe eines bestehenden Feldes auf „intern“ stellt, stellt auf derselben Seite auch ein, was die Person darf.

### 4. Was sich an einem Profilfeld ändern lässt

- **Schlüssel und Typ ändern sich nie.** Formulare, Bedingungen und gespeicherte Antworten hängen an beiden. Wer einen anderen Typ braucht, legt ein neues Feld an und archiviert das alte.
- Ändern lassen sich Bezeichnung, Schutzstufe, was die Person und eine Vertretung dürfen, Zweck, Hinweis zur Rechtsgrundlage, Aufbewahrungsklasse und die Auswahlmöglichkeiten.
- **Eine Auswahlmöglichkeit wird nicht entfernt.** Für sie kann eine Antwort gespeichert sein, oder ein veröffentlichtes Formular bietet sie an. Hinzufügen und umsortieren geht.
- Das Geburtsdatum (`date_of_birth`) bleibt, was ADR 312 festlegt: ein Datum, das weder die Person noch eine Vertretung ändert. Der Dienst lehnt jede Änderung ab, die das aufheben würde, und jede Stufe unter „persönlich“ (Nummer 2).
- **Bezeichnung und Auswahlmöglichkeiten sind Zeilen, die jemand lesen kann:** gültiges UTF-8, kein Steuerzeichen, kein Zeichen, das die Schreibrichtung umkehrt, kein Leerraum am Rand und mindestens ein sichtbares Zeichen. Die Bezeichnung hat höchstens 191 Zeichen, eine Auswahlmöglichkeit höchstens 100; gezählt werden Zeichen, nicht Bytes. Der Zweck ist eine Zeile, der Hinweis zur Rechtsgrundlage darf Absätze haben. Für die Felder eines Formulars gilt bis zum Formular-Editor (0.3-F) noch die weitere Regel.
- **Archivieren** nimmt ein Feld aus der Auswahl für neue Formulare und aus jedem Profil: Solange es archiviert ist, zeigt das Plugin seine Antworten niemandem, auch nicht denen, die für die Organisation arbeiten. Gespeicherte Antworten bleiben; **Zurückholen** macht das Feld wieder zu dem, was es war. Ein archiviertes Feld lässt sich nicht ändern. Gelöscht wird hier nichts; Löschen gehört zu Aufbewahrung und Löschung (0.7.0).
- **Wer von einem alten Stand aus ändert, wird abgelehnt** („veraltet“). Die Tabelle hat keine Spalte für eine Version; der Stand ist ein Fingerabdruck über die Festlegung und den Zustand des Feldes, den das Formular mitschickt und den der Dienst unter Sperre der Zeile vergleicht. Speichern ohne Änderung schreibt nichts ins Protokoll.
- Eine Organisation hat höchstens 500 Profilfelder, archivierte mitgezählt. Der Dienst lehnt das nächste mit einer eigenen Meldung ab.

### 5. Einwilligungstexte sind Versionen, die sich nie ändern

- Ein Einwilligungstext hat einen Schlüssel, einen Titel und Versionen. **Jede Veröffentlichung legt eine neue Version an; eine Version wird nie geändert und nie gelöscht.** Weder Dienst noch Datenzugriff haben dafür eine Funktion. Eine Einwilligung, die jemand erteilt, nennt die Version, die er gesehen hat (0.4-B); deshalb muss diese Version bleiben, wie sie war.
- Zu jeder Version ist der Fingerabdruck ihres Wortlauts gespeichert (SHA-256), dazu wer sie wann veröffentlicht hat. Die Seite zeigt beides und prüft beim Anzeigen, ob Wortlaut und Fingerabdruck noch zusammenpassen; eine Abweichung, die nur durch einen Eingriff in die Datenbank entstehen kann, ist als Warnung sichtbar.
- **Der Wortlaut ist reiner Text:** gültiges UTF-8, Absätze durch Zeilenumbrüche, keine anderen Steuerzeichen (auch kein Tabulator), keine spitzen Klammern, mindestens 20 Zeichen, höchstens 100.000 Bytes und mindestens ein sichtbares Zeichen. Der Dienst lehnt alles andere ab und räumt nichts stillschweigend auf: Was gespeichert wird, ist Zeichen für Zeichen, was eingegeben wurde (Nummer 10). Formatierung (fett, Listen, Verweise) gibt es bewusst nicht; siehe „Grenzen“.
- Der Titel ist eine Zeile nach denselben Regeln wie die Bezeichnung eines Profilfeldes (Nummer 4) und lässt sich ändern, ohne dass eine Version entsteht. Er ist die Überschrift in Listen, nicht Teil der Erklärung. Der Schlüssel ändert sich nie.
- Veröffentlichen verlangt die Nummer der Version, von der aus gearbeitet wurde; wer von einem alten Stand kommt, wird abgelehnt. Derselbe Wortlaut wie in der aktuellen Version wird mit einer eigenen Meldung abgelehnt, damit keine Version ohne Änderung entsteht. Die aktuelle Version wird dabei unter Sperre gelesen: Veröffentlichen zwei Konten im selben Augenblick, bekommt das zweite die Antwort „veraltet“ und nicht einen Fehler. MariaDB ab 11.8 bricht in dieser Lage die Transaktion des zweiten Kontos ab (Fehler 1020, „Record has changed since last read“) und verlangt einen neuen Anlauf; den macht die Transaktionsverwaltung des Plugins von selbst, wie bei einer Verklemmung, und der neue Anlauf antwortet „veraltet“. Das gilt für jeden Dienst des Plugins, nicht nur für diesen.
- **Eine archivierte Organisation bekommt nichts Neues** (ADR 315 Nr. 8): kein neues Profilfeld, keinen neuen Einwilligungstext und keine neue Version eines Textes. Was es gibt, lässt sich weiter umbenennen, ändern, archivieren und zurückholen, damit sich ein Bestand auch nach dem Archivieren berichtigen lässt.
- **Archivieren** nimmt einen Einwilligungstext aus der Auswahl für neue Formulare. Seine Versionen und alle Einwilligungen, die sich auf sie beziehen, bleiben. Ein archivierter Text bekommt keine neue Version. Zurückholen macht ihn wieder zu dem, was er war: verwendbar, wenn er eine Version hat, sonst ein Entwurf.
- Eine Organisation hat höchstens 200 Einwilligungstexte, archivierte mitgezählt.

### 6. Veröffentlichte Formulare mit einer älteren Version werden genannt (F5-12)

- Ein veröffentlichtes Formular zeigt die Version, die beim Veröffentlichen gewählt wurde. Das bleibt so: Eine neue Version ändert kein Formular von selbst, denn sonst würde jemand in etwas einwilligen, das beim Veröffentlichen des Formulars niemand geprüft hat.
- **Neu ist der Hinweis.** Die Liste der Einwilligungstexte nennt je Text, wie viele veröffentlichte Formulare noch eine ältere Version zeigen; die Seite des Textes nennt sie beim Namen, mit der Version, die sie zeigen. Die Namen sieht, wer Formulare verwaltet; alle anderen sehen die Zahl, in der Liste wie auf der Seite.
- Der Hinweis sieht sich die 200 zuletzt veröffentlichten Formulare an. Hat die Organisation mehr, sagt er das: Die Liste schreibt „mindestens“, die Seite nennt die Grenze. Ein Formular zählt einmal, so oft es eine Version auch nennt.
- Wer eine neue Version veröffentlicht, bekommt den Hinweis sofort. Das Formular umzustellen, ist ein eigener Schritt im Formular-Editor: neuen Entwurf mit der neuen Version, veröffentlichen.

### 7. Eine vorbereitete Auswahl

- Beide Seiten bieten Vorbereitetes an: 13 Profilfelder (Geburtsdatum, Telefon, Anschrift, Notfallkontakt, Allergien, Medikamente, Erkrankungen, Krankenkasse, Ernährung, Schwimmen, Ausweisnummer, Kleidergröße, interne Notiz) und 5 Einwilligungstexte (Fotos und Videos, Verwendung von Gesundheitsangaben, ärztliche Behandlung im Notfall, Schwimmen und Baden, freie Zeit in Kleingruppen).
- **Ein vorbereiteter Eintrag füllt nur das Formular.** Gespeichert wird erst, was jemand prüft und speichert; nichts entsteht bei der Installation oder von selbst. Die Organisation kann alles anpassen oder eigene Felder und Texte anlegen.
- Die vorbereiteten Felder bringen eine Schutzstufe mit, die der Art der Angabe entspricht: Gesundheitsangaben „medizinisch“, Krankenkasse, Ernährung und Ausweisnummer „sensibel“, die interne Notiz „intern“. Wer die Stufe eines vorbereiteten Feldes nicht erreicht, bekommt statt des ausgefüllten Formulars einen Hinweis, und der Dienst lehnt das Anlegen auf dieser Stufe ab. Auf einer niedrigeren Stufe und von Hand kann das Konto ein Feld mit demselben Schlüssel trotzdem anlegen (Nummer 2); die Stufe ist dann die Entscheidung dieser Leitung.
- **Die vorbereiteten Einwilligungstexte sind ein Ausgangspunkt und keine Rechtsberatung.** Die Seite sagt das an der Stelle, an der man sie übernimmt. Die Organisation liest sie, passt sie an und veröffentlicht sie unter eigenem Namen. Nach der Zweitprüfung sagen drei Texte genauer, was geschieht: Gesundheitsangaben stehen im Profil der Person, bis sie geändert oder gelöscht werden, und gelten nicht nur für eine Veranstaltung; Bilder auf einer Website sind weltweit abrufbar und lassen sich nicht sicher zurückholen; der Text zum Schwimmen ist eine Erlaubnis und keine Erklärung über die Schwimmfähigkeit mehr (die steht im Profilfeld).
- Die Texte stehen in der Sprache der Website zur Verfügung (Deutsch und Englisch). Gespeichert wird der Wortlaut, nicht ein Verweis auf die Vorlage: Eine spätere Version des Plugins ändert keinen gespeicherten Text.

### 8. Protokoll und Ereignisse

- Jeder Schritt steht im Protokoll, mit dem Konto, dem Schlüssel des Feldes oder Textes und, wo es darauf ankommt, der Nummer der Version. Die Änderung eines Profilfeldes hält die Schutzstufe vorher und nachher fest und was Person und Vertretung vorher und nachher durften (`previous_access`, `access`, zum Beispiel `subject:none delegate:none`): Das Protokoll zeigt, wer ein geschlossenes Feld wann geöffnet und wieder geschlossen hat. Wortlaute und Bezeichnungen stehen nicht im Protokoll.
- Die Seite eines Einwilligungstextes zeigt zu jeder Version den Benutzernamen des Kontos, das sie veröffentlicht hat. Das sehen alle, die die Seite sehen, also wer `privacy.manage` hat.
- Neue Ereignisse über den Hook `uop_domain_event`: `profile.field_changed`, `profile.field_archived`, `profile.field_restored`, `consent.definition_created`, `consent.definition_renamed`, `consent.version_published`, `consent.definition_archived`, `consent.definition_restored`. Sie tragen die öffentliche Kennung, keine Inhalte.

### 9. Niemand öffnet ein Feld für das eigene Konto

- ADR 315 Nr. 15 legt fest: Was ein Feld für die Person schließt, ändert die Person nicht über eine eigene Zuständigkeit. Die Zweitprüfung hat gezeigt, dass sich das über die Festlegung umgehen ließ: Eine Organisationsleitung, die selbst als Person geführt wird, öffnete ein geschlossenes Feld, änderte ihre eigene Antwort und schloss es wieder (Befund R-01).
- **Wer als Person der Organisation geführt wird, öffnet kein Feld für die Person. Wer jemanden vertritt, öffnet keines für die Vertretung.** „Öffnen“ heißt: sehen oder ändern erlauben, wo es vorher nicht erlaubt war. Die Änderung nimmt eine zweite Leitung vor, die weder das eine noch das andere ist, oder der Administrator der Website; für ihn gilt die Regel nicht, damit eine Organisation mit nur einer Leitung nicht festsitzt.
- Schließen darf jede Leitung jederzeit. Bezeichnung, Schutzstufe, Zweck und Auswahlmöglichkeiten öffnen ein Feld für niemanden und bleiben ohne diese Einschränkung.
- Ein neues Feld ist davon nicht betroffen: Es hat noch keine Antwort, die jemand vor sich selbst schützen müsste.
- Geprüft wird im Dienst (`ProfileService::require_distance`), nach der Prüfung der Schutzstufe und nur, wenn sich wirklich etwas ändert. Die Seite sagt, warum abgelehnt wurde und wer die Änderung vornehmen kann.
- Das ist eine Verschärfung. Sie folgt dem Muster aus ADR 319: Auch eine Vertretung des eigenen Kontos entzieht nur eine zweite Leitung.

### 10. Eine Eingabe wird gespeichert, wie sie geschrieben wurde, oder abgelehnt

- **Die Seiten nehmen aus einer Eingabe nichts heraus und fügen nichts hinzu.** Sie machen aus den Zeilenenden des Browsers Zeilenumbrüche und lassen Leerraum am Anfang und am Ende weg (`FormText::entered`); alles andere entscheidet der Dienst, und der lehnt ab, statt zu reparieren. Eine Bezeichnung mit spitzen Klammern wird also als Text gespeichert und als Text gezeigt, nicht ohne die Klammern.
- **Gezeigt wird Zeichen für Zeichen, was gespeichert ist.** Die Ausgabefunktionen von WordPress lassen eine Zeichenfolge wie `&amp;` oder `&#8211;` stehen, und der Browser zeigt dann `&` oder einen Gedankenstrich. Für den Wortlaut einer Einwilligung wäre das ein Unterschied zwischen dem, was vereinbart wurde, und dem, was zu sehen ist. Die Seiten bereiten gespeicherten Text deshalb so vor (`FormText::literal`), dass jede solche Folge als das erscheint, was eingegeben wurde. Ein Formular, das unverändert gespeichert wird, ändert dadurch auch nichts mehr.
- Eine abgelehnte Eingabe behält die Seite nicht: Nach der Ablehnung zeigt das Formular wieder den gespeicherten Stand. Die Meldung sagt das und nennt den Weg zurück über „Zurück“ im Browser. Siehe „Grenzen“.

## Grenzen

- Die Seiten arbeiten mit der Organisation der Website (`uop_default_organization_id`).
- **Die Antworten einer Person** (ihr Geburtsdatum, ihre Angaben zu den Profilfeldern) zeigt und ändert die Verwaltung noch nicht. Dieses Paket verwaltet, wonach gefragt wird. Die Angaben einer Person in der Verwaltung kommen mit Paket 0.4-F (die Roadmap ist entsprechend ergänzt); ADR 319 hatte sie für dieses Paket angekündigt.
- Für Profilfelder und Einwilligungstexte gibt es noch keine REST-Adressen. Der Formular-Editor (0.3-F, ADR 321) kommt ohne aus: Er liest die Einwilligungstexte über `ConsentReadService`.
- Für Bezeichnungen und Auswahlmöglichkeiten eines Profilfeldes gilt die strenge Regel aus Nummer 4. Seit Paket 0.3-F gilt sie auch für Titel, Bezeichnungen und Auswahlmöglichkeiten eines Formulars (ADR 321 Nummer 7; bekannt aus der Zweitprüfung von 0.3-A, [Issue 123](https://github.com/orgavela/Orgavela-Plugin/issues/123)).
- Eine abgelehnte Eingabe wird nicht zwischengespeichert (Nummer 10). Bei einem langen Einwilligungstext hilft „Zurück“ im Browser; verlassen kann man sich darauf nicht in jedem Browser. Die Eingabe über die Ablehnung hinweg zu behalten, ist offen.
- Die Regel aus Nummer 9 fragt, ob das Konto als Person geführt wird oder eine nicht entzogene Vertretung hält. Sie fragt nicht, ob eine nahestehende Person betroffen ist, und sie gilt nicht für den Administrator der Website. Was geöffnet wurde, steht im Protokoll.
- Ein archiviertes Profilfeld, nach dem ein veröffentlichtes Formular fragt, wird beim Veröffentlichen des nächsten Entwurfs bemerkt, nicht beim Archivieren. Einen Hinweis „dieses Feld wird von Formularen verwendet“ gibt es für Profilfelder noch nicht.
- Der Hinweis auf ältere Versionen sieht sich die 200 zuletzt veröffentlichten Formulare einer Organisation an und sagt es, wenn es mehr gibt (Nummer 6). Die Seite eines Einwilligungstextes zeigt die 100 neuesten Versionen; ältere bleiben gespeichert.
- Einwilligungstexte kennen keine Formatierung und keine Verweise. Wer auf eine Datenschutzerklärung verweisen will, schreibt ihre Adresse als Text aus.
- Ein Einwilligungstext hat eine Sprache: die, in der er geschrieben ist. Versionen je Sprache gibt es nicht.
- Was aus einer erteilten Einwilligung wird, wenn ihr Text archiviert wird oder eine neue Version bekommt, regelt 0.4-B (Nachweis und Widerruf). Dieses Paket erteilt und widerruft nichts.
- Die Aufbewahrungsklasse eines Profilfeldes ist ein Name ohne Wirkung, bis es Aufbewahrungsregeln gibt (0.7.0).
- Einen Test im Browser gibt es für die Seiten noch nicht; geprüft sind ihre Ausgabe und jeder Schritt ihrer Formulare.

## Offen für den Betreiber

1. **Wer Profilfelder festlegt.** Nur die Organisationsleitung und der Administrator der Website, und nur bis zur eigenen Schutzstufe (Nummer 1 und 2). Für einen kleinen Verein heißt das: Wer Gesundheitsfelder anlegen soll, braucht die Stufe „medizinisch“. Empfehlung: so lassen.
2. **Formatierung in Einwilligungstexten.** Heute reiner Text mit Absätzen (Nummer 5). Sollen später Hervorhebungen und Verweise möglich sein? Empfehlung: vorerst nein. Jede Formatierung macht es schwerer zu belegen, was genau jemand gesehen hat; Verweise führen zu Seiten, die sich ändern.
3. **Die vorbereiteten Einwilligungstexte.** Sie sind ein Ausgangspunkt und nicht rechtlich geprüft (Nummer 7). Vor der Veröffentlichung des Plugins im Verzeichnis sollte jemand mit juristischem Blick darüberlesen, oder die Texte werden als Beispiele deutlicher gekennzeichnet. Empfehlung: vor 1.0.0 prüfen lassen.
4. **Ein Feld für sich selbst öffnen.** Eine Leitung, die selbst als Person geführt wird oder jemanden vertritt, kann ein geschlossenes Feld nicht für die Person oder die Vertretung öffnen; das macht eine zweite Leitung oder der Administrator der Website (Nummer 9). Für einen kleinen Verein mit einer Leitung, die zugleich Mutter oder Vater eines Kindes ist, heißt das: Diese eine Einstellung nimmt der Administrator der Website vor. Empfehlung: so lassen. Die Alternative wäre, es zu erlauben und nur zu protokollieren.

## Kompatibilität, Migration, Abnahme

- Keine Migration. Felder, die es gibt, behalten ihre Einstellungen.
- `ProfileService::define` wendet jetzt die Voreinstellung aus Nummer 3 an und prüft die Reichweite aus Nummer 2. Wer bisher ein internes Feld ohne Angaben zur Person festgelegt hat, bekam ein für die Person offenes Feld und bekommt jetzt ein geschlossenes.
- `ProfileService::change` lehnt jetzt ab, wenn das Konto ein Feld für sich selbst öffnen würde (Nummer 9), und `ConsentService::publish` in einer archivierten Organisation (Nummer 5). `FieldRules::validate` lehnt für Profilfelder ab: „ändern ohne sehen“, einen leeren Wert für Schutzstufe oder Befugnis, ein Geburtsdatum unter „persönlich“ und Bezeichnungen, Auswahlmöglichkeiten und Zwecke, die keine lesbare Zeile sind. Felder, die schon anders gespeichert sind, bleiben, wie sie sind; die Regeln greifen bei der nächsten Änderung.
- Acht neue Ereignisse (Nummer 8). Der Eintrag `profile.field_changed` im Protokoll hat zwei neue Angaben (`previous_access`, `access`).
- Abnahme: `tests/Integration/FieldsConsentsTest.php` (die Abläufe beider Seiten am gestarteten Plugin mit echten Rollen und einer zweiten Organisation: festlegen, ändern, archivieren, die Grenze der eigenen Schutzstufe, die Voreinstellung für interne Felder, Versionen, die sich nie ändern, der Hinweis auf veröffentlichte Formulare mit älterer Version, die vorbereitete Auswahl, Signatur der Formulare und maskierte Ausgabe; nach der Zweitprüfung dazu: niemand öffnet ein Feld für das eigene Konto, Eingaben werden gespeichert wie geschrieben oder abgelehnt und Zeichen für Zeichen gezeigt, die Regeln gelten auch für den Dienst allein, ein Feld über der eigenen Stufe antwortet immer gleich, eine archivierte Organisation bekommt nichts Neues, der Hinweis sagt, wie weit er gesehen hat, Meldungen werden vorgelesen, zwei gleichzeitige Veröffentlichungen, und die elf Gegentests der Prüfung) und die Rechte-Matrix (`tests/Integration/PermissionMatrixTest.php`: jeder neue Dienst, jede Leseanfrage und jeder Schritt beider Seiten als jede Art von Konto, darunter eine Organisationsleitung mit der Schutzstufe „persönlich“). Die unabhängige Zweitprüfung und der Umgang mit ihren Befunden stehen im [Bericht](../operations/zweitpruefung-0.3.0.md), Abschnitt 5.

## Umkehr

- Die Grenze der eigenen Schutzstufe aufheben: `ProfileService::require_reach()` entfernen. Nur mit einem neuen ADR, denn dann kann eine Leitung mit niedriger Stufe ein Feld für sich öffnen.
- Die Regel aus Nummer 9 aufheben: `ProfileService::require_distance()` entfernen. Nur mit einem neuen ADR; die Angaben im Protokoll bleiben dann der einzige Schutz.
- Die Voreinstellung für interne Felder umkehren: eine Zeile in `FieldRules::with_defaults`. Bestehende Felder bleiben in beiden Richtungen unberührt.
- Der Veranstaltungsleitung das Festlegen von Profilfeldern erlauben: eine eigene Aktion mit eigenem Recht statt `organization.manage`, mit einem neuen ADR; die Grenze der Schutzstufe bliebe.
- Formatierung in Einwilligungstexten: eine zweite Art von Inhalt neben dem reinen Text, mit eigener Prüfung und eigenem Fingerabdruck. Bestehende Versionen bleiben reiner Text.
