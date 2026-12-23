# UOP Core – WordPress-Organisations- und Teilnehmermanagement (OrgaVela)

Eigenständiges WordPress-Plugin für Organisationen, Personen, Rollen/Berechtigungen, Events, Formulare, Registrierungen, Kapazitäten/Wartelisten, Consent-Evidence, Datenschutz und Kommunikation. Entwicklungs-/Testwebsite: **https://orgavela.com** bei IONOS; **nicht** mit Dreamloud verwechseln.

## Stand und Planung

**Stand 23.12.2026: in Entwicklung, keine freigegebene Version.** Auf der Testseite läuft die Vorabversion `0.3.0-alpha.2`. In der Verwaltung lassen sich damit Veranstaltungen, Termine, Personen, Zuständigkeiten, Vertretungen, Profilfelder, Einwilligungstexte und Formulare einrichten. Eine Anmeldung für Teilnehmende gibt es noch nicht; sie kommt mit 0.4.0.

- [Roadmap bis 1.0.0](docs/ROADMAP.md): der Plan in neun Versionen, vom Betreiber am 14.12.2026 freigegeben.
- [Status](docs/STATUS.md): wie weit jedes Paket ist.
- [Entscheidungen des Betreibers](docs/ENTSCHEIDUNGEN.md), auch die noch offenen.
- [Ergebnisse der Evaluation](docs/evaluation/README.md) vom Dezember 2026, auf denen die Roadmap beruht.
- [Arbeitsregeln für Assistenten](AGENTS.md)

Der Code für Veranstaltungen, Anmeldungen, Einwilligungen und Verwaltung liegt auf älteren Branches außerhalb von `main` und wird versionsweise übertragen, korrigiert und geprüft. Frühere Planstände und das alte Arbeitsprotokoll liegen im [Archiv](docs/archive/2026/README.md).

Mitarbeit: [CONTRIBUTING.md](CONTRIBUTING.md) · Sicherheitsmeldungen: [SECURITY.md](SECURITY.md)

## Architektur und Spezifikation

Die bindenden Quellen stehen unter [docs/specification](docs/specification/README.md). Rangfolge: Phase 3 Specification Freeze > Phase 2 V1-Spezifikation > Phase 1 Strategie. Welcher Teil davon zu 1.0.0 gehört, legen die Entscheidungen D1 fest. Die früheren Paketnummern (M0 bis M7) dienen in der Roadmap nur noch als Herkunftsangabe.

## Umgebungen

Die Testseite ist `orgavela.com` bei IONOS. Die alte Umgebung bei WordPress.com ([Issue #12](https://github.com/orgavela/Orgavela-Plugin/issues/12)) ist kein Ziel. Kein Zugriff auf Dreamloud, keine kostenpflichtigen Verträge ohne gesonderte Freigabe und keine echten Daten von Teilnehmenden in Entwicklung und Test.
