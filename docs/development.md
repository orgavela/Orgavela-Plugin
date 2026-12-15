# Development

The source priority is Phase 3, Phase 2, Phase 1, including the owner's table-count correction: 28 tables. `main` holds the foundation: installation, persistence, queue, identity and policy. Product workflows are not on `main` yet; the order of the next packages is in the roadmap docs/ROADMAP.md, which the operator approved on 2026-12-14. The state of every package is in docs/status.json; `node bin/status.mjs --write` generates docs/STATUS.md from it, `node bin/status.mjs --check` runs in the CI and fails if the page, the status file and the package list of the roadmap disagree, and `node bin/status.mjs` prints the compact progress block.

## Requirements and commands

PHP 8.3+ with the mysqli extension, Composer 2, Node 22+, npm, MySQL 8.0+ or MariaDB 10.11+. WordPress requires InnoDB and utf8mb4.

```sh
composer install
composer validate --strict
composer audit
composer lint
composer analyse
composer test
npm ci
npm audit --audit-level=high
npm run lint
npm run build
```

Integration tests require an installed disposable WordPress, with this checkout at wp-content/plugins/uop-core. Set WP_ROOT to its absolute path and UOP_TEST_ALLOW_DATABASE=1, then run composer test:integration. Never run integration tests against production data.

Every integration test class extends `tests/Integration/IntegrationTestCase.php`; a unit test refuses a class that does not. The tests start the plugin many times in one PHP process, and WordPress keeps the hooks of every start until the process ends. The base class therefore begins each test like a new request: the plugin is not started, and every hook callback that holds an object of the plugin is removed. What the plugin registers once per process (the option filter, the Site Health entry) holds no object and stays. A test that needs the started plugin starts it itself with `Bootstrap::boot()`.

The CI workflow creates independent disposable databases for PHP 8.3/8.4/8.5 on MySQL 8.0 and MariaDB 10.11, the supported minimum. PHP 8.3 exercises WordPress 6.9; PHP 8.4/8.5 exercise 7.1.4. Two more cells run PHP 8.5 on MySQL 8.4 and on MariaDB 11.8 with the WordPress release that is current on the day of the run; the log line "WordPress under test" names it. These two cells show early when a new WordPress or database release changes behaviour the plugin relies on. Browser smoke tests use a generated test administrator credential supplied via environment.

## Build

The version number has one source, package.json. `node bin/version.mjs --set <version>` writes it to the plugin header, the `UOP_CORE_VERSION` constant, readme.txt and the lockfile; `node bin/version.mjs --check` fails when they differ and runs in CI. In a clean checkout set COMPOSER_ROOT_VERSION to that version (`export COMPOSER_ROOT_VERSION="$(node bin/version.mjs)"`), then run npm ci, npm run build, composer install --no-dev --optimize-autoloader, and php bin/package.php. Pinning the root version keeps Composer metadata independent of the checkout branch or source archive. The archive uses sorted paths, stable timestamps and an explicit allowlist; it contains the plugin source, uninstall.php, the translations, the runtime dependencies, schema/manifest.json and the licence texts. Build metadata (composer.json, lock files, package.json) and the tests, documentation, tooling or repository data of a dependency are left out, whichever way Composer fetched that dependency. tests/packaging.php names every file pattern the package may contain and fails on anything else, at any depth. schema/manifest.json stays in the package because the plugin reads it at runtime; it holds the table definitions, which are public in this repository anyway. There are no frontend assets in M0. Install the generated dist/uop-core.zip on a disposable WordPress to smoke-test the actual artifact. Restore development dependencies with composer install before running tests.

## Versions and releases

Allowed version forms are X.Y.Z, X.Y.Z-alpha.N, X.Y.Z-beta.N and X.Y.Z-rc.N; Composer rewrites other forms, which would break the reproducible package check. Every notable change gets a line under "Unveröffentlicht" in CHANGELOG.md. A release is prepared by a pull request that renames that heading to `## [<version>] – <date>`; `node bin/version.mjs --notes` prints the section and fails if it is missing, empty or links to a file that does not exist. The section becomes the text of the GitHub release. A release page cannot resolve a path into the repository, so CHANGELOG.md links to repository files by their path from the repository root and the workflow calls `--notes --links <url>`, which puts the address of the released commit in front of each such path; tests/release-notes.mjs checks this and runs in install-path-check.yml. The operator then starts the workflow release.yml on main with the version as input. It refuses to run unless the CI is green for that commit and the tag v<version> does not exist yet, builds the package with build-package.yml and publishes tag and GitHub release with the ZIP and its SHA-256. A version number is published once. After a release, the first change to a file of the package raises the version with `node bin/version.mjs --set <version>`, so that main never carries the number of a published package with different content.

The package is installed by hand: the operator uploads the ZIP of a GitHub release in the WordPress backend (docs/operations/installation-von-hand.md). The repository holds no credentials for any host and no workflow that reaches one. The workflow install-path-check.yml builds the package and checks the release script on pull requests that touch this path.

## Foundation contracts

- Bootstrap captures environment information read-only; the same gate guards web and CLI activation and normal boot.
- Missing dependencies fail activation; incompatible environments never construct the kernel.
- Services are explicit, lazy, singleton factories. Cycles and duplicate registration fail.
- Deactivation preserves data and cancels every planned job of the plugin (group `uop`, whatever the job is called) and the timer of the queue library. Deleting the plugin keeps the data too. Only a full removal that an administrator prepared on the Plugins page takes the data along (ADR 316, section "Texts, removal and background runs" below).
- Every PHP file under src/ ends at once when it is requested directly, as does the plugin entrypoint. tests/Unit/ArchitectureTest.php runs each file to prove it.
- Action Scheduler 4.2 is locked, bundled and loaded by the plugin entry file right after the autoloader, following the library's own loader pattern. When several plugins ship it, WordPress runs the newest copy. UOP Core queues nothing while a copy older than 4.0.0 is running, and Site Health says so.
- Time is read through `UOP\Core\Clock` only. SQL statements receive the time as a bound value (`UOP\Core\SqlTime`) instead of calling UTC_TIMESTAMP(), so tests and later schedulers control it. The architecture test fails on time(), gmdate(), date(), new DateTimeImmutable() without a value and on SQL time functions outside SystemClock.
- The result of the environment check is remembered in the option uop_environment_verified together with a fingerprint of the PHP, WordPress, database and plugin versions and the connection character set. While the fingerprint matches, a page view costs no information_schema query. A changed fingerprint is checked again on the next administrator, WP-CLI or WP-Cron request; visitor requests never write the option. Activation, the migration runner and Site Health always check live.
- Notices about an unsupported environment, a pending migration or a database that is newer than the plugin are shown to administrators only.
- WordPress Coding Standards are blocking, with only the filename convention adjusted for the mandated PSR-4 structure. No static-analysis baseline hides errors.

M1 may begin only after M0 activation, incompatible-environment, build, quality and matrix tests pass.

## Texts, removal and background runs (ADR 316)

**Texts.** The code is English. Every text a person sees goes through `__()`, `esc_html__()` or `esc_attr__()` with a literal text and the text domain `uop-core`. The German translation ships as `languages/uop-core-de_DE.l10n.php`, a PHP array from English to German; it serves every German locale. A new text needs its German entry in the same change, with the same placeholders: `tests/Unit/TranslationTest.php` reads the texts from the code and fails on a missing, unchanged or unused entry. Texts with a plural form or a context are refused by that test until the first one is needed; extend test and file together then. Never ask for a translation while the plugin starts: build a message inside the hook that prints it (see `Bootstrap::notice()`), otherwise WordPress logs a fault for loading translations too early.

**Removal.** `uninstall.php` runs when WordPress deletes the plugin and calls `UOP\Core\DataRemoval`. Without a preparation it removes nothing. With one (`UOP\Core\RemovalSwitch`, 30 minutes, right `delete_plugins`, signed form) it drops the 28 tables, deletes the settings, takes the roles and rights from every role and account and deletes the plugin's jobs; the storage of the queue library goes only when nothing else uses it. Accounts are never deleted. A setting stored under a new name must be added to `DataRemoval::OPTIONS`; the architecture test compares that list with the code. Anything else a later package stores for good (files, values on accounts) has to be added to the removal in the same package.

**Background runs.** The host of the test site starts background runs only when a page is visited. Whether something is allowed, valid or over is decided in the request from the stored facts and the clock, never by a job that is expected to have run. A job only catches up on what is already stored: it delivers events and cleans up. Code under `src/Application` and `src/Domain` must not know the queue. Every place that plans a background run is listed in `ArchitectureTest::BACKGROUND_RUNS` with what happens when the run never comes; a new place fails the test until it is listed. `tests/Integration/FoundationsTest.php` runs the plugin without any background run and checks that every decision is still right.

## Persistence contracts (M1)

M0 passed on commit 196d0998d8ea6a2768b145516d60308a862bbc36 before M1 work began; see verification-m0.md.

The runtime schema is schema/manifest.json. It contains all 26 Phase 2 tables plus email_templates and export_jobs, including template_revision, template_hash and locale in email_messages. Run node bin/schema-manifest.mjs --check to detect divergence from the authoritative documents. Integer display widths are normalized between MySQL and MariaDB; types, column order, nullability, defaults, auto-increment, full index columns, uniqueness, InnoDB, collation and absent foreign keys are verified against the real database.

Activation and normal upgrade boot share the environment gate. The gate requires the mysqli handle of WordPress itself; a database drop-in that replaces it with something else is reported as mysqli_required instead of failing later. WordPress options must also use InnoDB because checkpoints and the organization seed share a transaction. No unsupported-environment path writes UOP state. The explicit Installer composition root wires persistence services; no business feature is wired.

The migration runner uses a connection-owned, database/site-specific advisory lock. It records each verified DDL checkpoint in WordPress options, re-verifies completed checkpoints on resume, and promotes uop_db_version/uop_data_version only after verification. DDL is additive and resumable, not represented as rollback-capable. Transactional DML steps include their checkpoint in the same transaction. There is no destructive down-migration. The schema version of the code is the position of the last entry in Installer::MIGRATIONS; the table count comes from the manifest. Neither number is written down a second time.

When a migration runs:

- Activation always runs it at once and reports a failure to the person activating.
- With the plugin active and the database behind the code, the migration runs in WP-CLI, in WP-Cron or on the next page view of an administrator in wp-admin. A visitor request never creates or changes tables; on such a request the plugin does nothing.
- After a failure the next automatic attempt waits: 30 seconds after the first failure, doubling up to one hour. During the wait a request costs one option read.
- A database whose version is higher than the code's is left untouched. The plugin does nothing, tells administrators that newer plugin files are needed, and Site Health reports database_newer_than_plugin.

A failed attempt retains progress and records in uop_migration_status: the version, the phase or step, a reason code, the table concerned, exception type and code, the number of attempts and the time. Site Health shows these values and the time of the next automatic attempt; SQL, values and traces are never included. The schema inspector compares every column's character set and collation, the sort order of every index column, prefix lengths, engine and the absence of foreign keys, and names the table and the kind of deviation.

After resolving the cause, an administrator can retry without waiting by deactivating and activating the plugin or by running the following command on the intended site:

```sh
wp eval '\UOP\Infrastructure\Database\Installer::migrate_if_due( true );'
```

The transaction manager forbids nested calls, performs at most three complete retries after errno 1213, discards callbacks from failed attempts, and executes successful callbacks only after commit. Other errors are not retried. The wpdb adapter pins the connection identity and runs every statement with mysqli errors raised as exceptions, so wpdb cannot reconnect and repeat a statement outside the lost transaction or advisory lock. It does not probe the connection before each statement. A lost connection surfaces as DatabaseException with code 2006. The adapter of the running plugin may move to a new session between two transactions; see "Identity and permission contracts".

Binary values, such as the 16-byte public IDs, are bound with the placeholder %b. The adapter sends them as a hexadecimal literal (UNHEX), which is independent of the connection character set; %s is for text only.

Repository queries require a non-null OrgScope, validated PublicId, explicit columns, allowed filters and bounded keyset pagination (default 50, maximum 100). The base query currently supports indexed ID ordering in either direction. Internal rows/cursors stay in persistence/mapping; they are not public DTOs. OrgScope is the storage boundary; actor authorization and field projection remain M2 work.

## Identity and permission contracts (M2-01 to M2-07)

The normative rules are in specification/adr-315-rechte-und-zugangswege.md. For code that calls the permission check:

- `PolicyService::can()` takes the actor, an action from `PolicyService::actions()`, a `PolicyObject` and, for a field, its `FieldDefinition`. An unknown action is denied. `ProjectionService::project()` evaluates the object once and then every field, so a list or an export costs the same number of queries whatever the number of fields.
- Every action maps to exactly one capability, is marked as reading or changing, and lists the delegation permission sets that allow it. A new action is added to that table and to ADR 315; nothing else decides about capabilities.
- The check reads the facts itself through `PolicyFactsRepository`: whether the organization exists and is active, the person and event of a registration, the subject of a delegation, whether an event belongs to the organization. A `PolicyObject` of type `registration` or `delegation` needs only its ID. What the caller adds can only restrict; a contradiction with the stored state is denied. For the object types `form` and `audit` there is nothing to look up yet, so the caller remains responsible for the person or event it names; a new object type gets its lookup together with the feature that introduces it.
- The three ways of access (self, delegation, assignment) add up field by field; none widens another. Sensitive and medical fields are reached through an assignment only by an org manager or event manager of the same organization with a sufficient ceiling and the sensitive capability.
- Archived organizations, people and registrations are read-only except for the actions listed in ADR 315.
- A service checks the permission before it looks at anything else the caller names. Whoever is refused gets one and the same answer, whatever account, person, event or entry the call names; only who may act is told what is wrong with the request (ADR 315, number 13). `PermissionMatrixTest::test_a_refusal_does_not_tell_what_exists` calls every service with every kind of target.
- An account that WordPress no longer knows is denied before anything is read. `AccountDeletionListener` removes its link, delegations and assignments on `deleted_user`, on `remove_user_from_blog` for the current site, at activation and in the daily maintenance run; every single revocation gets an audit entry and an event.
- Services never contain SQL. `ArchitectureTest` fails when a class holds a database connection without taking an `OrgScope` first; the listed exceptions each carry their reason.
- Audit metadata takes the keys in `AuditWriter::METADATA_KEYS` with a number, a flag, nothing or a short identifier. A new key is added there deliberately; names, addresses and free text never are.
- Validity periods are built with `ValidityWindow::between()`, which refuses malformed, empty and already expired periods. Granting again states the period anew.
- `DailyMaintenance` (`uop_daily_maintenance`, once a day in the queue group `uop`) is for safety nets only. Correctness must never depend on it running on time.
- The plugin refuses activation for a whole network. On a single site of a network it works as on a single site.

Transactions: `TransactionManager::run()` first checks whether other code has a transaction open on the shared connection (the statement `SET TRANSACTION READ WRITE` fails with error 1568 in that case and changes nothing otherwise). If so it throws a `LogicException` and sends neither START TRANSACTION nor COMMIT nor ROLLBACK. The adapter of the running plugin is created as long-lived: when WordPress has replaced the database session, it continues on the new session, but only while no transaction is open. Adapters used for migrations stay pinned to their session.

## Events and queue (M2-08, M2-09)

The order for every change is: commit, public post-commit hooks, then the attempt to queue the event. `OutboxRepository::append()` arranges the last step itself through `TransactionManager::after_hooks()`, so no service can forget it. A queue that fails at that moment changes nothing about the saved data: the event stays unpublished and the sweep queues it later.

- Jobs live in the Action Scheduler group `uop`. `uop_outbox_consume` delivers one event; its arguments are the organization ID and the event UUID. `uop_outbox_sweep` runs every five minutes and queues what is still unpublished, at most 200 events per organization and run, so one organization cannot use up a run. Jobs are queued as unique; since Action Scheduler 4.0 that comparison includes the arguments, which is why older copies are refused.
- The sweep is planned at activation, on administration page views and whenever the queue runs. Ordinary page views cost no query for it. Deactivation removes the planned sweep and the waiting jobs; stored events stay and are queued again after the next activation.
- Delivery is at-least-once. An attempt is counted before the receivers of `uop_domain_event` run, so a run that dies inside a receiver uses up an attempt too. After five attempts an event is set aside: it is neither queued nor delivered again. Site Health reports the number; a tool for releasing such events does not exist yet. One failing receiver makes the whole event count as failed, so the other receivers see it again on the next attempt and must tolerate that.
- Tools > Site Health has a second test, "UOP Core" (queue): which copy of the library runs, when the next sweep is due, how many events wait and since when, how many were set aside, and the last error of a post-commit callback. It turns to "recommended" when the sweep is not planned or more than 15 minutes late, when events have been waiting for more than 15 minutes, or when events were set aside; it turns to "critical" when the library is missing or too old.
- On a host without a real cron job, background runs start only when the site is visited. Nothing may therefore depend on a background run being punctual; that rule and its test follow with the next foundation package.

The integration tests load the real library the way the entry file does (tests/integration-bootstrap.php) and drive the real queue runner. The library measures its time limit of 30 seconds from the start of the PHP process; the tests switch that limit off for their queue runs, because a real background run is a new process and the test process is as old as the suite. `UOP_LOAD_EVENTS=5000 composer test:integration -- --filter test_load` repeats the load test with a larger volume.

Tests use disposable fixtures only. They cover initial installation, exact physical schema, repeat with unchanged DDL/seed, interruption after DDL before checkpoint, resume, competing connections and lock recovery, transactional-step rollback, connection loss, cross-organization queries and intentional schema drift. No person, event, form, registration, email, consent, export or other product service is implemented.

## Events (0.3-B, ADR 317)

- **Post and plugin.** The post of type `uop_event` holds what visitors read. Organization, time zone, registration period, form and dates are rows of the plugin (`event_settings`, `event_occurrences`); nothing operational is post meta. Whether an event is public is the status of its post and nothing else; the column `visibility` is written once and never read, and a test fails if any code reads it.
- **Rights.** `EventPostType` registers the type with capability names no role holds and answers them in `map_meta_cap`: with `uop_manage_events` and, for one post, with `PolicyService::can( 'event.manage' )` for exactly this event. A question about one post is recognized by the post (number or object; a revision by its parent), not by the capability names: for the author of a post WordPress asks for `read` only. Reading a published event passes unchanged. A new way to change event posts needs no code of its own as long as it asks WordPress for rights.
- **Lists.** WordPress asks no right per post for a list. `EventPostType::limit()` (`posts_where`) adds a condition to every `WP_Query` that names the type, `any` or no type: an event that is not public is found only for an account that may manage it. `watch()` (`pre_get_posts`) switches the filters back on for such a query, and `limit_neighbour()` does the same for the previous and next post. A query with `'uop_manageable' => true` gets only what the account manages; the list of the page uses it. Not covered: `wp_count_posts()` and direct SQL. A new list of events in the plugin goes through `WP_Query` or through a service, never through `$wpdb`.
- **Trash and type.** An event somebody registered for is kept out of the trash and from deletion on three ways: `pre_trash_post`, `pre_delete_post` and `wp_insert_post_data` (a post saved with the status `trash`, as the classic editor, bulk edit and XML-RPC do). The last one also keeps the type `uop_event` for a post with settings. `keep()` and `forget()` go by the stored settings row, not by the type the post names. Deleting an event for good revokes the responsibilities and delegations granted for it.
- **Addresses.** `make_addresses_known()` flushes the rewrite rules when the note `uop_rewrite_version` is missing, and in the administration also when the stored rules name no event. `Bootstrap::deactivate()` deletes the note and the stored rules.
- **Services.** `EventService` (set up, settings with optimistic version, dates) and `EventReadService`. Times enter the services as local time with explicit offset and are checked against the zone by a round trip (`OccurrenceWindow`, and `OccurrenceWindow::instant()` for the registration period); they are stored in UTC. `OccurrenceWindow::with_offset()` turns the value of a `datetime-local` field into that form and takes the earlier of two readings.
- **Screen.** `EventScreen` is the page "Registration and dates": plain signed forms sent to `admin-post.php`, one step each, then a redirect with the name of a notice from a fixed list. `process()` decides nothing itself; it reads the event as the acting account first, so an account that may not manage the event gets one answer, `unavailable`, for every step and every target. `denied` is only for an account that manages the event and asks for more. A text of a refusal is never passed through from a service to the page. Each time field has a hidden twin (`open_shown`, `start_shown` and so on) with the moment the page showed; a field sent back unchanged keeps it, and the services check it like any time.
- **Removal.** `DataRemoval::remove_posts()` deletes the posts through WordPress. While it does, `EventPostType::stand_aside()` switches the rules above off: the removal may run in the request in which the plugin was deactivated, with its hooks still attached.
- **Tests.** `tests/Integration/M3EventTest.php` covers services, post type, lists and screen on the booted plugin with real roles and a second organization, with a second database connection for the row locks; `tests/Unit/EventDomainTest.php` the times in every time zone. The integration tests of the screen call `process()`, `render()` and `handle()` directly; a browser test follows with the test site. Each test starts without event posts.

## REST interface (0.3-C, ADR 318)

- **One place.** `RestApi` (`src/Infrastructure/Rest`) is the only class that calls `register_rest_route`; a test fails for any other. An address is an `Endpoint`: method, path, permission check, handler, whether a refusal is hidden, and the schemas of the parts of the path, the query and the body. Permission and `hidden` have no default. Classes of routes (`EventRoutes`, `FormRoutes`) return lists of endpoints and are named in `RestModule`.
- **What `RestApi` does for every address.** 401 without a signed-in account. `permit()` asks the endpoint's check and answers 404 (hidden) or 403. `serve()` reads the parts of the path from the path (never from the merged parameters of WordPress, where the body comes first), the declared parts of the query from the query, and the body as one JSON object with exactly the declared attributes and strict types (`ErrorContract::strict()`); then it calls the handler and turns the outcome into the answer. A handler returns the answer, or null for "nothing here" (404), or throws.
- **Order.** WordPress checks the JSON syntax and the declared `args` before the permission callback, so a malformed request is 400 even without signing in. The strict check of the plugin runs after the permission check. WordPress calls the permission callback twice per request (the second time for the `Allow` header).
- **Errors.** `ErrorContract` knows nothing of WordPress: nine kinds with status and code, `REFUSALS` (message of a refusal to kind and reason), `classify()` for exceptions and `foreign()` for codes of WordPress. `RestError` builds the `WP_Error` with one of nine fixed sentences; the message of an exception is never sent. `RestError::unify()` (`rest_post_dispatch`) rewrites errors WordPress raised under `/uop/v1`; `RestApi::refuse_early()` (`rest_pre_dispatch`) refuses a JSON body that is no object before WordPress stumbles over it. An endpoint may give a refusal another meaning (`overrides`).
- **Adding an address.** Describe it in a class of routes. If it uses another service, list the file of the service in `RestContractTest::SERVED` and give its refusals a place in `ErrorContract::REFUSALS`. Add a row to the matrix in `RestTest::test_every_address_decides_like_the_matrix_before_anything_happens`; the test fails for an address nobody asked. A service method that takes an `Actor` also has to be listed in `PermissionMatrixTest`.
- **Addressing.** Events, dates and forms by public id, lowercase only; WordPress matches routes without regard to case, `RestApi::parts()` matches the path again exactly. `/posts/{post}/event` names the public id of the event of a post. `EventDirectory::locate()` finds organization and post of an event.
- **Not there yet.** No `command_id` (the schema has no table for it), no rate limit, no address for visitors, forms of the organization of the website only.
- **Tests.** `tests/Unit/RestContractTest.php` checks the contract without WordPress. `tests/Integration/RestTest.php` dispatches requests through the server of WordPress and applies `rest_post_dispatch`, as serving does; real HTTP, cookies and application passwords are exercised on the test site only.

## Permission matrix (M2-10)

`tests/Integration/PermissionMatrixTest.php` asks the started plugin, with real WordPress roles and the real database, for every combination of 32 kinds of account, 25 objects and 21 actions (16,800 decisions), for every field class, and through every service method that takes an actor, the reading ones included. The expected answers exist twice, both written without looking at the code of the plugin:

- as rules in the test (`RULES`, `ROLE_RIGHTS`, `expect()`, `expect_field()`), taken from ADR 315;
- as a table for people, `tests/Integration/permission-matrix.txt`: one letter per decision, with a legend, the accounts and the objects at the top.

Plugin, rules and table must agree in every cell. In addition the test checks statements that hold whatever the table says: an account that does not exist gets nothing; nobody acts across organizations; a contradiction with the stored state is never allowed; archived means read-only; a viewer never changes anything; a refused call changes no table, no account and no job; a refusal is the same whatever the call names; the decision does not depend on whether the request came through WP-CLI, cron, the administration or a visitor; a withdrawn right is gone at the next check; a shared family address gives no access.

Working with it:

- **A rule changes on purpose.** Change ADR 315, the plugin and the rules in the test, then run `UOP_MATRIX_WRITE=1 composer test:integration -- --filter PermissionMatrixTest` once and commit the table. The diff of the table is what a reviewer reads: every changed letter is a changed permission. Without `UOP_MATRIX_WRITE` the test never writes; a difference fails.
- **A new action, right or role** fails the first test until it is in `RULES` or `ROLE_RIGHTS`.
- **A new service method that takes an `Actor`** fails until it is listed in `ways_in()` with the cell of the matrix that decides it, and in the refusal test with every kind of target.
- **A new REST route, post type, meta box, admin page, shortcode, block, AJAX action, WP-CLI command or rewrite rule** fails a tripwire until it is listed with the test that covers it. Such a way in gets its own rows: called as every account, compared with the matrix. Covered so far: the post type of events (`test_wordpress_decides_about_event_posts_like_the_matrix`) and the page "Registration and dates" (`test_the_page_for_events_decides_like_the_matrix`). It must not pass on the reason of a refusal or a differing message to a caller who is refused; reason codes are for tests and diagnosis (Phase 2, "Reason Codes").
- **A new kind of account or object** is one entry in `actors()` or `objects()` plus its set-up in `build()`.

Limits: Decisions are taken one after another in one process. A test in which a right is withdrawn on a second database connection while a request is running does not exist yet; it belongs to the first way in from outside (version 0.3.0). For a refused account the reason code still differs between "archived", "not there" and "no right"; that is intended for diagnosis and stays inside the plugin.
