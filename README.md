# UOP Core – WordPress-Organisations- und Teilnehmermanagement (OrgaVela)

Eigenständiges WordPress-Plugin für Organisationen, Personen, Rollen/Berechtigungen, Events, Formulare, Registrierungen, Kapazitäten/Wartelisten, Consent-Evidence, Datenschutz und Kommunikation. Entwicklungs-/Testwebsite: **https://orgavela.com** bei IONOS; **nicht** mit Dreamloud verwechseln.

## Stand und Planung

**Stand 14.12.2026: in Entwicklung, keine freigegebene Version.** Die Testwebsite wurde zurückgesetzt; dort ist derzeit kein geprüfter Stand installiert.

- Das Projekt wurde im Dezember 2026 vollständig geprüft: [Ergebnisse der Evaluation](docs/evaluation/README.md).
- Der [Entwurf der Roadmap bis 1.0.0](docs/evaluation/E7_ROADMAP_1.0.0_ENTWURF.md) wartet auf die Freigabe des Betreibers.
- Auf `main` liegt bisher das Fundament (Installation, Datenbank, Personen, Rollen und Rechte). Der Code für Veranstaltungen, Anmeldungen, Einwilligungen und Verwaltung liegt auf Branches außerhalb von `main` und wird versionsweise übertragen, geprüft und korrigiert.

Bis zur Freigabe der Roadmap bleiben die bisherigen Plandokumente maßgeblich:

- [V1-Masterplan](docs/operations/V1_ACCEPTANCE_PLAN.md) · [Zentrales Abnahme-Issue #15](https://github.com/orgavela/Orgavela-Plugin/issues/15)
- [Maschinenlesbarer Fortschritt](docs/operations/V1_PROGRESS.json) und [erläuternde Roadmap](docs/project/V1_MASTER_PLAN.md)
- [V1-Status](docs/project/V1_STATUS.md) und [Abnahmematrix](docs/project/V1_ACCEPTANCE_MATRIX.md)
- [Arbeitsprotokoll](docs/operations/ASSISTANT_WORK_LOG.md)
- [Arbeitsregeln für Assistenten](AGENTS.md)

Mitarbeit: [CONTRIBUTING.md](CONTRIBUTING.md) · Sicherheitsmeldungen: [SECURITY.md](SECURITY.md)

## Architektur und Spezifikation

Die bindenden Quellen stehen unter [docs/specification](docs/specification/README.md). Rangfolge: Phase 3 Specification Freeze > Phase 2 V1-Spezifikation > Phase 1 Strategie. Der normierte Meilensteinplan umfasst **M0 bis M7**. M6-10 bezeichnet **das zehnte Arbeitspaket von Milestone 6**, kein eigenes M10.

## Projektarbeit und nachvollziehbare Übergaben

Vor jeder Arbeit an UOP Core gelten [AGENTS.md](AGENTS.md) und der aktuelle [Masterplan](docs/project/V1_MASTER_PLAN.md) sowie die [Statusseite](docs/project/V1_STATUS.md). Jede beauftragte Tätigkeit wird mit Auftrag, verifizierten Ergebnissen, Entscheidungszusammenfassung, Commits/Tests und nächsten Schritten in GitHub protokolliert. Am Ende jeder UOP-Antwort werden ein knapper, aktueller Fortschrittsblock und diese Plandokumente erneut verlinkt. Änderungen erfolgen nur während tatsächlich ausgeführter Arbeiten, nicht automatisch im Hintergrund.

**Umgebungen strikt getrennt:** alte WordPress.com-latin1-Umgebung [Issue #12](https://github.com/orgavela/Orgavela-Plugin/issues/12) ist kein aktuelles UOP-Deploy-Ziel; die eigene IONOS-Umgebung OrgaVela und deren Deploymenthistorie siehe [Issue #13](https://github.com/orgavela/Orgavela-Plugin/issues/13). Kein Dreamloud-Zugriff, keine kostenpflichtigen Verträge ohne gesonderte Freigabe und keine echten Teilnehmerdaten in Entwicklungsumgebungen.
