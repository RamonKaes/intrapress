🇬🇧 [English version](README.md)

# IntraPress

IntraPress macht aus WordPress ein Intranet, in dem alle genau die Inhalte ihrer Standorte, Abteilungen und Gremien sehen.

> **Status:** frühe Entwicklung. Version 0.1.0 ist nur das Grundgerüst und hat noch keine Funktionen für Benutzer. IntraPress ist ein Arbeitstitel.

## Voraussetzungen

- WordPress 6.7 oder neuer
- PHP 8.3 oder neuer

Für die Entwicklung brauchst du außerdem Composer, Node.js 22.13 oder neuer und Docker.

## Installation

Lege diesen Ordner unter dem Namen `intrapress` in `wp-content/plugins/` ab und aktiviere das Plugin:

```bash
wp plugin activate intrapress
```

## Aufbau

| Pfad | Inhalt |
| --- | --- |
| `intrapress.php` | Plugin-Header, Konstanten und Start |
| `includes/` | Klassen im Namensraum `IntraPress` |
| `tests/unit/` | Tests ohne WordPress |
| `tests/integration/` | Tests mit der WordPress-Testsuite |
| `.github/workflows/` | Continuous Integration |

Der Autoloader folgt den Dateinamen von WordPress: `IntraPress\Audience\Rule_Set` liegt in `includes/audience/class-rule-set.php`.

## Hooks

| Action | Wann |
| --- | --- |
| `intrapress_loaded` | IntraPress ist geladen, während `plugins_loaded` |

## Entwicklung

```bash
composer install
npm install
```

| Befehl | Zweck |
| --- | --- |
| `composer lint` | WordPress Coding Standards und PHP-Kompatibilität |
| `composer lint:fix` | Behebt, was sich automatisch beheben lässt |
| `composer analyse` | PHPStan auf der strengsten Stufe |
| `composer test:unit` | Unit-Tests |
| `npm run env:start` | Startet die Entwicklungssite (http://localhost:8890) und die Testsite (http://localhost:8891) |
| `npm run test:php` | Integrationstests; sie setzen die Datenbank der Testsite zurück |
| `npm run test:php:multisite` | Integrationstests auf einer Multisite |
| `npm run plugin-check` | Plugin Check auf dem Release-Archiv des letzten Commits |
| `npm run env:stop` | Stoppt beide Sites |

## Lizenz

[GPL-2.0-or-later](LICENSE)
