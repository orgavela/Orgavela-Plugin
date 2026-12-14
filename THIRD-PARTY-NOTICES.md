# Third-party notices

## Licence of the package

The code of UOP Core, that is everything outside `vendor/`, is licensed under the GNU General Public License, version 2 or, at your option, any later version (GPL-2.0-or-later). The text is in `LICENSE`.

The installable package also contains the components below. Action Scheduler is licensed under version 3 or later of the same licence. A package that combines both can only be passed on under terms that satisfy both, which means version 3 or any later version. This note describes the combination; it is not legal advice.

## Bundled components

| Component | Where | Licence | Note |
|---|---|---|---|
| Action Scheduler (Automattic), in the version recorded in `vendor/composer/installed.json` | `vendor/woocommerce/action-scheduler` | GPL-3.0-or-later; text in `license.txt` in that directory | Bundled and loaded by the plugin. When another active plugin ships a newer copy, WordPress runs that copy instead. |
| cron-expression (Michael Dowling and contributors), shipped inside Action Scheduler | `vendor/woocommerce/action-scheduler/lib/cron-expression` | MIT; text in `LICENSE` in that directory | |
| Composer autoloader (Nils Adermann, Jordi Boggiano) | `vendor/autoload.php`, `vendor/composer` | MIT; text in `vendor/composer/LICENSE` | Generated when the package is built. |

## Services

No external service is enabled by UOP Core. Composer and npm contact registries only during development and build.
