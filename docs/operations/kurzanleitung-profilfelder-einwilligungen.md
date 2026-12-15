# Kurzanleitung: Profilfelder und Einwilligungstexte

**Gilt ab** Version 0.3.0 (Roadmap-Paket 0.3-E). Hintergrund und Regeln: [ADR 320](../specification/adr-320-profilfelder-und-einwilligungstexte.md) und [ADR 315](../specification/adr-315-rechte-und-zugangswege.md).

Zwei Seiten im Menü der Verwaltung legen fest, wonach die Organisation fragt und worin jemand einwilligt:

- **„Profilfelder“**: die Angaben, die die Organisation über Personen führt, zum Beispiel Geburtsdatum, Notfallkontakt oder Allergien.
- **„Einwilligungstexte“**: die Erklärungen, denen jemand bei einer Anmeldung zustimmt, zum Beispiel zu Fotos.

Formulare greifen auf beides zurück. Eingetragen werden Antworten und erteilt werden Einwilligungen erst mit der Anmeldung (Version 0.4.0).

## Wer das darf

| Wer | Profilfelder | Einwilligungstexte |
|---|---|---|
| Administrator der Website | alles | alles |
| Organisationsleitung | festlegen, ändern, archivieren, bis zur eigenen Schutzstufe | alles |
| Veranstaltungsleitung | die Seiten nicht; beim Bauen eines Formulars stehen ihr Felder und Texte zur Auswahl | ebenso |
| Mitarbeit, Lesezugriff, Konto ohne Zuständigkeit | nichts | nichts |

**Bis zur eigenen Schutzstufe** heißt: Eine Organisationsleitung, deren Zuständigkeit bis „persönlich“ reicht, legt kein sensibles oder medizinisches Feld an und ändert an einem solchen Feld nichts. Die Seite bietet nur die Stufen an, die das eigene Konto erreicht. Wer Gesundheitsfelder anlegen soll, braucht die Schutzstufe „medizinisch“; vergeben wird sie auf der Seite „Personen“.

## Profilfelder

### Die Schutzstufen

| Stufe | Wofür | Beispiel |
|---|---|---|
| öffentlich | darf jeder in der Verwaltung sehen | Kleidergröße, wenn die Organisation das so will |
| intern | Notizen der Organisation über eine Person | interne Notiz |
| persönlich | gewöhnliche persönliche Angaben | Telefon, Anschrift, Notfallkontakt |
| sensibel | Angaben, die besonderen Schutz brauchen | Krankenkasse, Ausweisnummer, Ernährung |
| medizinisch | Gesundheitsangaben | Allergien, Medikamente, Erkrankungen |

Wer in der Verwaltung mitarbeitet, sieht eine Antwort nur, wenn die eigene Zuständigkeit bis zur Stufe des Feldes reicht.

### Ein Feld aus der vorbereiteten Auswahl übernehmen

1. „Profilfelder“ öffnen. Unter „Vorbereitete Felder“ stehen 13 häufige Angaben, jeweils mit ihrer Schutzstufe.
2. Eines wählen. Das Formular „Profilfeld hinzufügen“ ist dann ausgefüllt: Schlüssel, Typ, Bezeichnung, Schutzstufe, Zweck und, wo nötig, Auswahlmöglichkeiten.
3. Prüfen, anpassen, „Profilfeld hinzufügen und speichern“. Erst jetzt wird etwas gespeichert.

Die Auswahl zeigt die vorbereiteten Felder, die es in der Organisation noch nicht gibt. Reicht die eigene Zuständigkeit nicht bis zur Schutzstufe eines Feldes, steht statt des ausgefüllten Formulars ein Hinweis da: Dann legt es jemand an, dessen Zuständigkeit so weit reicht.

### Ein eigenes Feld anlegen

Im Formular „Profilfeld hinzufügen“:

- **Schlüssel:** ein kurzer Name in Kleinbuchstaben, Ziffern und Unterstrichen, zum Beispiel `instrument`. Er lässt sich später nicht ändern.
- **Typ:** eine Zeile Text, mehrere Zeilen Text, E-Mail-Adresse, Telefonnummer, Zahl, Datum, Auswahl aus einer Liste, Auswahl einer Möglichkeit, Auswahl mehrerer Möglichkeiten, ja oder nein. Auch der Typ lässt sich später nicht ändern.
- **Bezeichnung:** so heißt das Feld in Formularen und im Profil.
- **Schutzstufe:** siehe oben.
- **Die Person** und **Eine Vertretung:** ob die Person selbst und jemand, der sie vertritt (zum Beispiel ein Elternteil), die Antwort sehen und ändern, nur sehen oder weder sehen noch ändern. „Wie die Schutzstufe es vorsieht“ bedeutet für ein internes Feld: Die Person sieht und ändert es nicht. Für jede andere Stufe: Sie sieht und ändert es.
- **Auswahlmöglichkeiten:** nur für die drei Typen mit Auswahl, eine Möglichkeit je Zeile.
- **Zweck, Hinweis zur Rechtsgrundlage, Aufbewahrungsklasse:** wofür die Organisation die Angabe braucht. Freiwillig, aber für die spätere Auskunft über gespeicherte Daten nützlich.

### Ein Feld ändern, archivieren, zurückholen

- In der Liste das Feld öffnen. Ändern lassen sich Bezeichnung, Schutzstufe, was die Person und eine Vertretung dürfen, Zweck, Hinweis, Aufbewahrungsklasse und die Auswahlmöglichkeiten.
- **Schlüssel und Typ bleiben.** Wer einen anderen Typ braucht, legt ein neues Feld an und archiviert das alte.
- **Auswahlmöglichkeiten** lassen sich ergänzen und umsortieren, aber nicht entfernen: Es könnte schon eine Antwort dazu geben.
- **„Profilfeld archivieren“** nimmt das Feld aus dem Gebrauch. Gespeicherte Antworten bleiben. **„Profilfeld wieder in Gebrauch nehmen“** holt es zurück. Gelöscht wird nichts.
- Die Meldung „veraltet“ heißt: Jemand anderes hat das Feld inzwischen geändert. Die Seite neu öffnen und die Änderung noch einmal eintragen.

### Das Geburtsdatum

Für Altersregeln braucht eine Organisation das Feld mit dem Schlüssel `date_of_birth`; es steht in der vorbereiteten Auswahl. Es ist ein Datum, das weder die Person noch eine Vertretung ändert. Eintragen kann es, wer für die Organisation arbeitet. In der Verwaltung geht das ab Paket 0.4-F.

## Einwilligungstexte

### Einen Text anlegen und veröffentlichen

1. „Einwilligungstexte“ öffnen. Entweder unter „Vorbereitete Einwilligungstexte“ einen wählen oder im Formular „Einwilligungstext hinzufügen“ Schlüssel und Titel eintragen. „Einwilligungstext hinzufügen und weiter“.
2. Die Seite des Textes öffnet sich. Unter „Text der Einwilligung“ den Wortlaut eintragen; bei einem vorbereiteten Text steht ein Vorschlag da.
3. Lesen, anpassen, „Erste Version veröffentlichen“.

**Die vorbereiteten Texte sind ein Ausgangspunkt und keine Rechtsberatung.** Jede Organisation prüft, ob der Text zu dem passt, was sie tatsächlich tut, und veröffentlicht ihn unter eigenem Namen.

Der Wortlaut ist reiner Text mit Absätzen. Formatierung und spitze Klammern gibt es nicht; die Seite lehnt sie mit einer Meldung ab und ändert nichts stillschweigend.

### Einen Text ändern

- Den Wortlaut ändern und „Neue Version veröffentlichen“. Die bisherige Version bleibt gespeichert, wie sie war; unter „Versionen“ stehen alle mit Datum, dem Konto, das sie veröffentlicht hat, und einem Fingerabdruck des Wortlauts.
- **Eine veröffentlichte Version lässt sich nicht ändern und nicht löschen.** Darauf beruht der Nachweis, worin jemand eingewilligt hat.
- Der Titel lässt sich ändern, ohne dass eine neue Version entsteht.

### Formulare mit älterer Version

Ein veröffentlichtes Formular zeigt die Version, die beim Veröffentlichen des Formulars gewählt wurde. Eine neue Version des Textes ändert das Formular nicht von selbst.

Die Liste der Einwilligungstexte nennt deshalb je Text, wie viele veröffentlichte Formulare noch eine ältere Version zeigen, und die Seite des Textes nennt diese Formulare. Um ein Formular umzustellen: im Formular-Editor einen neuen Entwurf mit der neuen Version anlegen und veröffentlichen.

### Archivieren

„Einwilligungstext archivieren“ nimmt den Text aus der Auswahl für neue Formulare. Seine Versionen bleiben. „Einwilligungstext wieder in Gebrauch nehmen“ holt ihn zurück.

## Gut zu wissen

- **Nichts entsteht von selbst.** Die vorbereitete Auswahl füllt nur Formulare. Nach der Installation hat eine Organisation kein Profilfeld und keinen Einwilligungstext, bis jemand sie anlegt.
- **Grenzen:** höchstens 500 Profilfelder und 200 Einwilligungstexte je Organisation, archivierte mitgezählt; ein Einwilligungstext hat höchstens 100.000 Bytes.
- **Jeder Schritt steht im Protokoll,** mit dem Konto und dem Schlüssel des Feldes oder Textes. Wortlaute stehen dort nicht.
- **Noch nicht möglich:** die Antworten einer Person in der Verwaltung ansehen und eintragen (Paket 0.4-F); Einwilligungen erteilen und widerrufen (Version 0.4.0); Profilfelder oder Einwilligungstexte löschen (Version 0.7.0).
