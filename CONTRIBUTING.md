# Mitarbeiten

UOP Core (OrgaVela) wird von einer Person betrieben und überwiegend mit Coding-Assistenten entwickelt. Diese Seite fasst zusammen, wie Änderungen in das Repository kommen. Für Assistenten gilt zusätzlich [AGENTS.md](AGENTS.md).

## Grundregeln

- **Keine echten Daten.** In Tests, Issues, Pull Requests und Dokumenten nur erfundene Personen und Adressen (`example.invalid`). Das Repository ist öffentlich.
- **Keine Zugangsdaten** im Repository, auch nicht in Beispielen.
- **Nichts, was Geld kostet,** ohne ausdrückliche Zustimmung des Betreibers.
- Sicherheitsprobleme bitte vertraulich melden: [SECURITY.md](SECURITY.md).

## Ablauf einer Änderung

1. Einen kurzen Branch von `main` anlegen. Ein Pull Request umfasst ein überschaubares Thema.
2. Lokal prüfen (siehe [docs/development.md](docs/development.md)):

   ```sh
   composer lint
   composer analyse
   composer test
   npm run lint
   ```

3. Pull Request gegen `main` öffnen und die Vorlage ausfüllen: Zweck, was geprüft wurde, was offen bleibt.
4. Die CI muss auf dem letzten Commit vollständig grün sein. Tests werden nicht übersprungen oder abgeschaltet, um das zu erreichen.
5. Danach wird gemergt und der Branch gelöscht.

## Woran sich Code messen lassen muss

- Verbindlich ist die Spezifikation unter [docs/specification](docs/specification/README.md).
- Jede Funktion braucht Tests, die das Verhalten mit echten Rollen am gestarteten Plugin prüfen, nicht nur einzelne Klassen.
- Texte für Nutzer sind übersetzbar; Bedienoberflächen sind per Tastatur nutzbar.
- „Fertig“ heißt: auf `main`, CI grün, unabhängig gegengeprüft. Was nur auf einem Branch liegt, zählt nicht als erledigt.

## Planung

Der Plan steht in der [Roadmap](docs/ROADMAP.md), der Stand jedes Pakets im [Status](docs/STATUS.md), die Entscheidungen des Betreibers in [ENTSCHEIDUNGEN.md](docs/ENTSCHEIDUNGEN.md).
