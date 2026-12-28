🇬🇧 [English version](README.md)

# IntraPress

[![CI](https://github.com/RamonKaes/intrapress/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/RamonKaes/intrapress/actions/workflows/ci.yml)
[![Status: frühe Entwicklung](https://img.shields.io/badge/status-early%20development-orange)](#intrapress)
[![WordPress 6.7+](https://img.shields.io/badge/WordPress-6.7%2B-21759b?logo=wordpress&logoColor=white)](#voraussetzungen)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4?logo=php&logoColor=white)](#voraussetzungen)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-2a5ea7)](phpstan.neon.dist)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

IntraPress macht aus WordPress ein Intranet, in dem alle genau die Inhalte ihrer Standorte, Abteilungen und Gremien sehen.

> **Status:** frühe Entwicklung. Version 0.1.0 ist das Grundgerüst, mit Standorten, Regionen und einem Protokoll der Rechte. Inhalte für bestimmte Standorte gibt es noch nicht. IntraPress ist ein Arbeitstitel.

## Voraussetzungen

- WordPress 6.7 oder neuer
- PHP 8.3 oder neuer

Mehr brauchst du nicht, um IntraPress zu nutzen. Nur wenn du am Code mitarbeiten willst, brauchst du außerdem:

- Composer für die Coding Standards, PHPStan und die Unit-Tests
- Node.js 22.13 oder neuer und Docker für die Integrationstests und Plugin Check; beide laufen in [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/), der offiziellen Testumgebung von WordPress

## Installation

Lege diesen Ordner unter dem Namen `intrapress` in `wp-content/plugins/` ab und aktiviere das Plugin:

```bash
wp plugin activate intrapress
```

## Aktualisieren, deaktivieren und löschen

Nach einem Update bringt IntraPress seine Tabellen beim nächsten Seitenaufruf auf den neuen Stand. Beim Deaktivieren wird nichts gelöscht.

Auch wenn du das Plugin löschst, bleiben die Daten erhalten, obwohl WordPress ankündigt, „Dateien und Daten“ zu löschen: Installierst du es wieder, ist alles da. Gelöscht werden die Daten nur, wenn du das vorher gewählt hast. Bis es dafür eine Einstellung gibt, geht das mit WP-CLI; auf einer Multisite entscheidet jede Website für sich:

```bash
wp option update intrapress_delete_data_on_uninstall 1
```

Was wo gespeichert ist, steht in [docs/data-model.md](docs/data-model.md) (auf Englisch).

## Standorte und Regionen

Unter **Organization > Locations** erfassen Administratoren die Orte, an denen gearbeitet wird, mit Adresse, Land, Zeitzone und Sprachen. **Regions** fassen sie zusammen, zum Beispiel nach Land oder Vertriebsgebiet. Alle anderen sehen davon bisher nichts. Ein Standort, dem jemals Personen zugeordnet waren, kann in den Papierkorb, aber nicht endgültig gelöscht werden. So lässt sich auch später sagen, wer wo gearbeitet hat. Mehr dazu in [docs/locations.md](docs/locations.md) (auf Englisch).

Die Namen der Länder und Sprachen kommen aus der PHP-Erweiterung `intl`, die auch WordPress empfiehlt. Ohne sie siehst du Kürzel wie `DE`.

## Protokoll

Unter **Werkzeuge > Audit Log** sehen Administratoren, wer wann welche Rolle vergeben oder entzogen, einen Standort angelegt oder gelöscht oder eine Einstellung geändert hat. Lesen wird nie protokolliert, IP-Adressen und Browser auch nicht. Einträge werden nach einem Jahr gelöscht; einen anderen Zeitraum wählst du unter **Einstellungen > IntraPress**. Mehr dazu in [docs/audit-log.md](docs/audit-log.md) (auf Englisch).

## Aufbau

| Pfad | Inhalt |
| --- | --- |
| `intrapress.php` | Plugin-Header, Konstanten und Start |
| `uninstall.php` | Läuft, wenn das Plugin gelöscht wird |
| `includes/` | Klassen im Namensraum `IntraPress` |
| `docs/` | [Datenmodell](docs/data-model.md), [Standorte](docs/locations.md), [Protokoll](docs/audit-log.md), [Hooks](docs/hooks.md) und die [Prüfmatrix](docs/review.md), alle auf Englisch |
| `tests/support/` | Gemeinsamer Code der Wachen |
| `tests/unit/` | Tests ohne WordPress |
| `tests/integration/` | Tests mit der WordPress-Testsuite |
| `tests/measure/` | Messung der Tabellen gegen die Strukturen von WordPress |
| `.github/workflows/` | Continuous Integration |

Der Autoloader folgt den Dateinamen von WordPress: `IntraPress\Audience\Rule_Set` liegt in `includes/audience/class-rule-set.php`.

## Hooks

Die Hooks für andere Plugins stehen in [docs/hooks.md](docs/hooks.md) (auf Englisch).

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
| `npm run measure` | Vergleicht auf der Entwicklungssite Tabellen mit den Strukturen von WordPress, etwa zwei Minuten; siehe [docs/data-model.md](docs/data-model.md#measurement) |
| `npm run measure:audit-log` | Dasselbe für das Protokoll, mit `-- 100000 1000000` etwa drei Minuten |
| `npm run env:stop` | Stoppt beide Sites |

## Hilfe und Mitarbeit

| Anliegen | Ort |
| --- | --- |
| Funktionen besprechen, Fragen stellen | [easyq.info](https://easyq.info/ask) |
| Fehler melden | [GitHub Issues](https://github.com/RamonKaes/intrapress/issues/new/choose) |
| Sicherheitslücke melden | Nicht öffentlich, siehe [SECURITY.md](SECURITY.md) |
| Code beitragen | [CONTRIBUTING.md](CONTRIBUTING.md) |

Für alle, die mitmachen, gilt der [Verhaltenskodex](CODE_OF_CONDUCT.md).

## Lizenz

[GPL-2.0-or-later](LICENSE)
