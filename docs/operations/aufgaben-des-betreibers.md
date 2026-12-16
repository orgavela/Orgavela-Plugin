# Aufgaben des Betreibers: Schritt für Schritt

**Stand:** 15.12.2026. Diese Anleitung beschreibt die Aufgaben, die nur der Betreiber erledigen kann, weil sie Einstellungen bei GitHub, bei CircleCI oder beim Hoster betreffen. Welche davon offen sind, steht in den [Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 3.

Der Assistent hat am 15.12.2026 versucht, die Aufgaben 1 und 2 selbst zu erledigen. Sein Zugang zu GitHub lässt weder das Löschen von Branches noch das Anlegen von Tags noch das Ändern von Regeln und Einstellungen des Repositorys zu; alle Versuche wurden abgelehnt, und nichts wurde verändert.

Die Oberflächen von GitHub, CircleCI und IONOS ändern sich. Die Schritte geben den Stand der Hilfeseiten vom Dezember 2026 wieder; heißt eine Schaltfläche anders, hilft die verlinkte Hilfeseite weiter.

## 1. Alte Branches löschen

**Erledigt am 15.12.2026.** Der Betreiber hat die Branches gelöscht; um 16:10 Uhr nachgelesen: Im Repository gibt es nur noch `main`. Die Schritte bleiben zum Nachlesen stehen.

Neben `main` liegen 21 alte Branches im Repository, zum Teil mit alten Workflows (Zweitprüfung 0.2.0, ZR-01 und ZR-07).

1. Im Repository die Seite **Branches** öffnen und den Reiter **All** wählen.
2. Bei jedem Branch außer `main` auf den Papierkorb klicken.

Ein Archiv-Tag ist vorher nicht nötig. Am 15.12.2026 abgelesen: Die Stände von 20 der 21 Branches bleiben auch ohne den Branch erreichbar, weil sie in einem vorhandenen Tag (`archive/p4-chain`, `archive/p4-02`, `archive/m3-port`, `v0.2.0-alpha.1`) oder in einem gemergten Pull Request (85, 86, 87, 101) enthalten sind. Der einundzwanzigste, `docs/v1-masterplan-zustaendigkeiten`, enthält drei Commits vom 06.11.2026 zum früheren Masterplan, den die Roadmap abgelöst hat; eine Kopie dieser drei Commits liegt außerhalb des Repositorys bei den Projektdateien.

Dependabot legt neue Branches an, sobald es neue Aktualisierungen gibt. Das ist gewollt; GitHub löscht sie nach dem Zusammenführen selbst, wenn unter **Settings → General** die Einstellung **Automatically delete head branches** angekreuzt ist.

## 2. Versions-Tags schützen

**Erledigt am 15.12.2026.** Der Betreiber hat die Regel berichtigt; um 16:10 Uhr nachgelesen: Die Regel „Versions-Tags“ gilt für `v*`, ist aktiv und verbietet Ändern und Löschen. Die Schritte bleiben zum Nachlesen stehen.

Ein Tag `v…` bezeichnet ein veröffentlichtes Paket. Niemand soll es verschieben oder löschen können (ZR-04).

1. **Settings → Rules → Rulesets** öffnen, **New ruleset**, dann **New tag ruleset**.
2. Name: `Versions-Tags`. **Enforcement status:** Active. Die **Bypass list** bleibt leer.
3. Unter **Target tags** auf **Add target**, **Include by pattern**, und `v*` eintragen.
4. Unter **Rules** nur **Restrict updates** und **Restrict deletions** ankreuzen. **Restrict creations** bleibt aus, sonst kann der Release-Workflow kein Tag mehr anlegen.
5. **Create**.
6. **Settings → General**, Abschnitt **Releases**: **Enable release immutability** ankreuzen.

Die Unveränderlichkeit gilt für künftige Releases. Der Release-Workflow kommt damit zurecht: Er legt das Release mit beiden Dateien in einem Schritt an und ändert es danach nicht mehr. Hilfe von GitHub: [Releases vor Änderungen schützen](https://docs.github.com/en/code-security/how-tos/secure-your-supply-chain/establish-provenance-and-integrity/prevent-release-changes).

## 3. Anbindung an CircleCI lösen

**Erledigt am 15.12.2026.** Der Betreiber hat die Anbindung gelöst; nachgelesen: Für einen Push um 17:31 Uhr hat CircleCI keinen Lauf mehr angelegt. Die Schritte bleiben zum Nachlesen stehen.

Das Repository wird nur noch mit GitHub Actions geprüft (ZR-02).

1. Bei CircleCI das Projekt öffnen, **Project Settings**, auf der Seite **Overview** ganz unten **Stop Building** wählen und bestätigen. Das entfernt bei GitHub auch den Webhook und den Deploy Key.
2. Fehlt die Schaltfläche, läuft die Anbindung über die GitHub-App von CircleCI: In den Einstellungen der Organisation bei GitHub unter **GitHub Apps** bei „CircleCI“ auf **Configure** und das Repository herausnehmen oder die App deinstallieren.
3. Kontrolle im Repository: Unter **Settings → Webhooks** und **Settings → Deploy keys** steht kein Eintrag von CircleCI mehr.

Hilfe von CircleCI: [Stop building a project](https://circleci.com/docs/guides/security/stop-building-a-project-on-circleci/).

## 4. Zeitgeber beim Hoster

Auf der Testseite startet WordPress Hintergrundläufe nicht selbst; der Hoster stößt sie an, und das geschah unregelmäßig (ZR-05). Gebraucht wird ein Aufruf von `wp-cron.php` mindestens alle fünf Minuten, spätestens ab 0.4.0, weil dann Mails verschickt werden.

1. Im Konto des Hosters: **Menü → Hosting**, Kachel **Cronjobs**, **Verwalten**, **Cronjob erstellen**.
2. Name frei wählen. Bei **HTTP GET** die Adresse der Testseite mit `/wp-cron.php` am Ende eintragen.
3. Als **Intervall** das kürzeste wählen, das angeboten wird, und speichern.
4. Dem Projekt melden, welches kürzeste Intervall angeboten wurde.

Die Hilfe des Hosters nennt monatlich, wöchentlich und täglich und erwähnt weitere Angaben zur genaueren Festlegung; ob fünf Minuten möglich sind, steht dort nicht. Reicht das Angebot nicht, entscheidet sich mit Paket 0.9-A, welcher andere Weg genommen wird (Roadmap, 0.9-A). Ohne pünktlichen Zeitgeber gehen keine Daten verloren; Benachrichtigungen kommen später. Hilfe des Hosters: [Cronjobs erstellen und verwalten](https://www.ionos.de/hilfe/hosting/cronjobs/cronjobs-erstellen-und-verwalten-im-ionos-konto/).

## 5. Umgebungstyp der Testseite

WordPress soll wissen, dass die Seite eine Testseite ist (ZR-18). Paket 0.4-C sieht vor, dass das Plugin außerhalb des Produktivbetriebs keine Mails an echte Adressen verschickt; dafür braucht es diese Angabe.

1. Im Konto des Hosters den Webspace öffnen und im Hauptordner von WordPress die Datei `wp-config.php` bearbeiten.
2. Oberhalb der Zeile, die mit `/* That's all, stop editing!` beginnt, diese Zeile einfügen und speichern:

   ```php
   define( 'WP_ENVIRONMENT_TYPE', 'staging' );
   ```

3. Kontrolle: **Werkzeuge → Website-Zustand → Bericht**, Abschnitt „WordPress“, Zeile „Umgebungstyp“ zeigt „staging“.

Lässt sich die Datei beim Hoster nicht bearbeiten, das dem Projekt melden. In die Datei gehört sonst nichts; sie enthält die Zugangsdaten der Datenbank und wird nirgends hinkopiert.

## 6. Adresse der Testseite

Die Seite meldet als eigene Adresse noch eine vorläufige Adresse des Hosters. Links in Mails und im Backend zeigen dann dorthin. Vor 0.4.0 soll die Seite ihre endgültige Adresse melden.

1. Prüfen, dass die endgültige Adresse mit `https://` die Seite ohne Warnung zum Zertifikat zeigt.
2. In WordPress unter **Einstellungen → Allgemein** die Felder **WordPress-Adresse (URL)** und **Website-Adresse (URL)** auf diese Adresse stellen und speichern. Danach neu anmelden.
3. Sind die Felder grau, verwaltet der Hoster die Adresse. Dann wird sie im Konto des Hosters bei der WordPress-Installation unter „Domain“ zugewiesen.

Ein Fehler an dieser Stelle kann das Backend unerreichbar machen. Deshalb vorher Schritt 1, und im Zweifel zuerst im Konto des Hosters nachsehen, welche Domain der Installation zugewiesen ist.

## 7. Pflichtprüfung auf „CI-Ergebnis“ umstellen

**Erledigt.** Der Betreiber hat die Regel umgestellt; am 16.12.2026 nachgelesen: Einzige Pflichtprüfung für `main` ist „CI-Ergebnis“. Die Schritte bleiben zum Nachlesen stehen.

Die CI prüft seit dem Pull Request „CI sparsam“ nur so viel, wie eine Änderung braucht: Ein Pull Request mit Code läuft mit zwei statt acht Datenbankzellen, einer mit reiner Doku ohne Datenbankzelle. Die acht Prüfungen, die bisher Pflicht sind, erscheinen deshalb nicht mehr bei jedem Pull Request, und GitHub würde auf die fehlenden warten. An ihre Stelle tritt eine einzige Prüfung, „CI-Ergebnis“. Sie ist nur grün, wenn jeder Job grün ist, den der Lauf brauchte, auch die beiden Zellen mit der neuesten WordPress-Version und der Paket-Test (Zweitprüfung 0.2.0, ZR-06).

Reihenfolge: zuerst diese Einstellung, dann wird der Pull Request gemergt. Dazwischen kann ein anderer offener Pull Request nicht gemergt werden, bis er den neuen Stand von `main` aufgenommen hat.

1. **Settings → Branches**, bei der Regel für `main` auf **Edit**.
2. Unter **Require status checks to pass before merging** die acht Einträge entfernen: `quality`, `artifact-smoke` und die sechs `integration (…)`.
3. Im Suchfeld darunter `CI-Ergebnis` eingeben und auswählen. GitHub kennt den Namen, weil die Prüfung im Pull Request „CI sparsam“ schon gelaufen ist.
4. Alle anderen Schalter bleiben, wie sie sind, auch **Do not allow bypassing the above settings**. **Save changes**.
5. Dem Projekt melden, dass die Einstellung geändert ist; danach wird der Pull Request gemergt.

Kontrolle: Bei einem Pull Request steht unter den Prüfungen „CI-Ergebnis“ als **Required**, die einzelnen Zellen ohne diesen Zusatz. Hilfe von GitHub: [Erforderliche Statusprüfungen](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches#require-status-checks-before-merging).
