🇬🇧 [English version](README.md)

# IntraPress

[![CI](https://github.com/RamonKaes/intrapress/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/RamonKaes/intrapress/actions/workflows/ci.yml)
[![Status: frühe Entwicklung](https://img.shields.io/badge/status-early%20development-orange)](#intrapress)
[![WordPress 6.7+](https://img.shields.io/badge/WordPress-6.7%2B-21759b?logo=wordpress&logoColor=white)](#voraussetzungen)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4?logo=php&logoColor=white)](#voraussetzungen)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-2a5ea7)](phpstan.neon.dist)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

IntraPress macht aus WordPress ein Intranet, in dem alle genau die Inhalte ihrer Standorte, Abteilungen und Gremien sehen.

> **Status:** frühe Entwicklung. Version 0.1.0 ist das Grundgerüst, mit Standorten, Regionen, Abteilungen, Positionen, Zuordnungen von Personen, Rollen mit Rechten in einem Bereich, Regeln für Zielgruppen und einem Protokoll der Rechte. Inhalte, die diese Regeln nutzen, gibt es noch nicht. IntraPress ist ein Arbeitstitel.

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

Auch wenn du das Plugin löschst, bleiben die Daten erhalten, obwohl WordPress ankündigt, „Dateien und Daten“ zu löschen: Installierst du es wieder, ist alles da. Gelöscht werden die Daten nur, wenn du vorher unter **Einstellungen > IntraPress** das Häkchen bei **Delete all data when the plugin is deleted** setzt. Das lässt sich nicht rückgängig machen. Wählen kann das nur, wer Plugins löschen darf; auf einer Multisite sind das die Netzwerk-Administratoren, für jede Website einzeln.

Was wo gespeichert ist, steht in [docs/data-model.md](docs/data-model.md) (auf Englisch).

## Standorte und Regionen

Unter **Organisation > Standorte** erfassen Intranet-Administratoren die Orte, an denen gearbeitet wird, mit Adresse, Land, Zeitzone und Sprachen. Einer davon kann die Hauptstelle sein. **Regionen** fassen die Standorte zusammen, zum Beispiel nach Land oder Vertriebsgebiet. Die Zeitzone ändern nur sie, denn sie bestimmt, wann Rollen und Zuordnungen am Standort beginnen und enden. Ein Standort, dem jemals Personen zugeordnet waren, für den jemand eine Rolle hatte, an dem es eine Abteilung gibt oder für den ein Inhalt bestimmt ist, kann in den Papierkorb, aber nicht endgültig gelöscht werden. So lässt sich auch später sagen, wer wo gearbeitet hat. Mehr dazu in [docs/locations.md](docs/locations.md) (auf Englisch).

Die Namen der Länder und Sprachen kommen aus der PHP-Erweiterung `intl`, die auch WordPress empfiehlt. Ohne sie siehst du Kürzel wie `DE`.

## Abteilungen und Positionen

Unter **Organisation > Abteilungen** erfassen Intranet-Administratoren die Bereiche der Organisation mit ihren Unterabteilungen. Eine Abteilung gibt es an einem Standort, an mehreren oder an allen. Ein Team vor Ort, etwa der Vertrieb in Hamburg, ist keine eigene Abteilung, sondern die Abteilung Vertrieb zusammen mit dem Standort Hamburg. **Positionen** sagen, was jemand in einer Abteilung ist, zum Beispiel Teamleitung. Zu einer Position kann eine Rolle gehören. Waren jemals Personen zugeordnet oder ist ein Inhalt für sie bestimmt, lassen sie sich nicht löschen, aber archivieren. Mehr dazu in [docs/departments.md](docs/departments.md) (auf Englisch).

## Zuordnungen

Unter **Organisation > Zuordnungen** legen Intranet-Administratoren und die Personalabteilung fest, wer in welcher Abteilung, an welchem Standort und in welcher Position arbeitet, und von wann bis wann. Jemand kann mehrere Zuordnungen gleichzeitig haben, zum Beispiel Teamleitung im Vertrieb in Hamburg und Stellvertretung im Vertrieb in München; eine davon ist die Hauptaufgabe. Eine Versetzung kannst du im Voraus eintragen: Die alte Zuordnung endet am Tag vor dem Beginn der neuen und bleibt lesbar. Die Tage gelten nach der Zeitzone des Standorts. Teamleitungen und Abteilungsleitungen sehen die Zuordnungen in ihrem eigenen Bereich und ordnen dort Personen zu. Von Zuordnungen anderswo erfahren sie nichts. Alle sehen in ihrem Profil die eigenen Zuordnungen; für die der anderen braucht es eine Rolle. Gelöscht werden sie zusammen mit dem Benutzerkonto. Mehr dazu in [docs/assignments.md](docs/assignments.md) (auf Englisch).

## Rollen und Rechte

Was jemand im Intranet darf, sagen Rollen wie Redaktion, Abteilungsleitung oder Revision. Eine Rolle gilt in einem Bereich, von einem ersten bis zu einem letzten Tag oder mit offenem Ende: Anna kann bis Jahresende Teamleitung im Vertrieb in Hamburg sein und in München keine Rechte haben. Rollen ergänzen sich, und ohne Rolle ist nichts erlaubt. Mit den Rollen von WordPress haben sie nichts zu tun, denn die kennen weder Bereiche noch Tage. Eine Rolle für eine Abteilung gilt auch für deren Unterabteilungen, wenn du das für die Abteilung nicht ausschaltest.

Eine Rolle bekommt man auf zwei Wegen:

- **Jemand vergibt sie.** Unter **Organisation > Vergebene Rollen** vergeben Intranet-Administratoren jede Rolle. Die Leitung einer Abteilung vergibt dort Redaktion und Teamleitung, die Leitung eines Standorts dort Redaktion. Niemand kann mehr geben, als sie oder er vergeben darf, nichts für länger, als die eigene Rolle gilt, und nichts sich selbst.
- **Sie gehört zu einer Position.** Unter **Organisation > Positionen** wählst du, welche Rolle zu einer Position gehört. Wer darin zugeordnet ist, bekommt die Rolle, sobald sie unter **Organisation > Positionsrollen** jemand bestätigt hat, der sie vergeben darf. So kann die Personalabteilung Personen zuordnen, ohne Rechte zu verteilen. Die Rolle endet mit der Zuordnung.

Wenn du das Plugin aktivierst oder von einer Version ohne Rollen aktualisierst, werden alle Intranet-Administratoren, die die Website verwalten. Der letzte lässt sich nicht löschen. Wer erst später Administrator von WordPress wird, ist damit noch kein Intranet-Administrator, kann die Rolle aber unter **Einstellungen > IntraPress** übernehmen; das steht dann im Änderungsprotokoll. Kann sich niemand mehr als Intranet-Administrator anmelden, [findest du hier den Weg zurück](docs/permissions.md#locked-out) (auf Englisch). Mehr dazu in [docs/permissions.md](docs/permissions.md) (auf Englisch).

## Zielgruppen

Eine Zielgruppe sagt, für wen ein Inhalt bestimmt ist: für die ganze Organisation, eine Abteilung mit oder ohne ihre Unterabteilungen, einen Standort, eine Position oder mehreres davon zusammen, zum Beispiel den Vertrieb in Hamburg. Ein Inhalt kann mehrere solche Regeln haben, und eine davon genügt. Ohne Regel ist er für niemanden. Wer Abteilung oder Standort wechselt, bekommt ab diesem Tag die Inhalte des neuen Orts und die des alten nicht mehr. Wer schreibt, wählt aus den Bereichen, an die sie oder er schreiben darf, und sieht, wie viele Personen das erreicht.

Auch Regionen können Zielgruppe sein. Das schaltest du unter **Einstellungen > IntraPress** ein. Mehr dazu in [docs/audiences.md](docs/audiences.md) (auf Englisch).

Einen Inhalt sieht seine Zielgruppe, wer ihn geschrieben hat, und wer ein Recht für alle Bereiche hat, die er nennt, zum Beispiel die Leitung der Abteilung. Für alle anderen gibt es ihn nicht: Er steht in keiner Liste, Suche, Zahl, keinem Feed, Menü und keiner Antwort der REST-API, und unter seiner Adresse steht „nicht gefunden“. Das gilt auch für die Administration von WordPress, und was für ein Gremium bestimmt ist, bleibt auch der Intranet-Administration verschlossen. Wird ein Inhalt gelöscht, bleiben seine Dateien verschlossen. Ein Test fragt auf jedem Weg, den WordPress hat, einmal mit und einmal ohne den Inhalt, und erwartet dieselbe Antwort. Was ein Plugin nicht verhindern kann und was ein Theme beachten muss, steht in [docs/visibility.md](docs/visibility.md) (auf Englisch).

## News

Unter **News** schreiben Personen Nachrichten für ihren Bereich: die Leitung einer Abteilung für die Abteilung, die Personalabteilung für alle. Jeder Beitrag nennt einen Absender, zum Beispiel „Vertrieb, Hamburg“, den alle lesen, die ihn bekommen, und eine Zielgruppe. Ohne beides geht nichts online, auf keinem Weg, den WordPress hat, und wer veröffentlicht, braucht das Recht für beides. Ein Beitrag kann bis zu seinem Ende dringend sein oder angeheftet; diese stehen in den Listen vorn. Nach seinem Ende steht er in keiner Liste mehr, seine Zielgruppe findet ihn aber weiter über die Suche und seine Adresse. In der Adresse steht eine Nummer und nicht der Titel, weil Adressen in Protokollen landen. Eine Website kann ihre News in Kanäle ordnen, zum Beispiel in eine Mitarbeiterzeitung; das ist zuerst aus. Für Seiten gibt es vier Listen auf Grundlage des Blocks „Abfrage-Loop“: dringend, für alle, für den eigenen Bereich und eines Kanals, dazu den Shortcode `[intrapress_news]` für den klassischen Editor. Jeder Beitrag zeigt seinen Absender, egal mit welchem Theme. Mehr dazu in [docs/news.md](docs/news.md) (auf Englisch).

News lassen sich unter **Einstellungen > IntraPress** ausschalten. Gelöscht wird dadurch nichts, siehe [docs/modules.md](docs/modules.md) (auf Englisch).

## Änderungsprotokoll

Unter **Werkzeuge > Änderungsprotokoll** sehen Intranet-Administratoren und die Revision, wer wann welche Rolle oder Berechtigung vergeben oder entzogen, einen Standort, eine Abteilung oder eine Position angelegt oder gelöscht, eine Abteilung verschoben, eine Zuordnung, eine Zielgruppe, eine Region, eine Zeitzone oder eine Einstellung geändert, eine Positionsrolle bestätigt oder die Rolle des Intranet-Administrators übernommen hat. Lesen wird nie protokolliert, IP-Adressen und Browser auch nicht. Einträge werden nach einem Jahr gelöscht; einen anderen Zeitraum wählst du unter **Einstellungen > IntraPress**. Mehr dazu in [docs/audit-log.md](docs/audit-log.md) (auf Englisch).

## Sprachen

Die Texte im Code sind englisch, eine deutsche Übersetzung mit „du“ liegt dem Plugin bei. Die Verwaltung erscheint in der Sprache, die im Profil des Benutzers steht, oder in der Sprache der Website, wenn dort keine gewählt ist. Deutsch mit „Sie“, Deutsch für Österreich und Deutsch für die Schweiz bekommen dieselbe Übersetzung. Eine Sprache muss in WordPress installiert sein, bevor man sie wählen kann: Das erledigt ein Administrator unter **Einstellungen > Allgemein > Sprache der Website** oder mit `wp language core install de_DE`.

## Aufbau

| Pfad | Inhalt |
| --- | --- |
| `intrapress.php` | Plugin-Header, Konstanten und Start |
| `uninstall.php` | Läuft, wenn das Plugin gelöscht wird |
| `includes/` | Klassen im Namensraum `IntraPress` |
| `blocks/` | Definitionen der Blöcke, je eine `block.json` |
| `assets/` | Skripte für den Browser, ohne Build-Schritt |
| `languages/` | Übersetzungen, geschrieben von `npm run i18n` |
| `docs/` | [Datenmodell](docs/data-model.md), [Standorte](docs/locations.md), [Abteilungen](docs/departments.md), [Zuordnungen](docs/assignments.md), [Rechte](docs/permissions.md), [Zielgruppen](docs/audiences.md), [Module](docs/modules.md), [News](docs/news.md), [Infoseiten](docs/info-pages.md), [Wer einen Inhalt sieht](docs/visibility.md), [Protokoll](docs/audit-log.md), [Hooks](docs/hooks.md) und die [Prüfmatrix](docs/review.md), alle auf Englisch |
| `tests/support/` | Gemeinsamer Code der Wachen |
| `tests/unit/` | Tests ohne WordPress |
| `tests/integration/` | Tests mit der WordPress-Testsuite |
| `tests/measure/` | Messung der Tabellen gegen die Strukturen von WordPress |
| `.github/workflows/` | Continuous Integration |

Der Autoloader folgt den Dateinamen von WordPress: `IntraPress\Audience\Rule_Type` liegt in `includes/audience/enum-rule-type.php`.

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
| `npm run test:js` | Tests für die Skripte des Editors, nur mit Node |
| `npm run env:start` | Startet die Entwicklungssite (http://localhost:8890) und die Testsite (http://localhost:8891) |
| `npm run test:php` | Integrationstests; sie setzen die Datenbank der Testsite zurück. Der Leck-Test braucht davon einige Minuten, mit `-- --exclude-group leak,ms-required` lässt du ihn beim Arbeiten weg. Mit `INTRAPRESS_LEAK_TEST=all` in der Umgebung von PHPUnit fragen alle auf jedem Weg, das dauert etwa eineinhalbmal so lange |
| `npm run test:php:multisite` | Integrationstests auf einer Multisite, ohne den Leck-Test mit `-- --exclude-group leak,ms-excluded` |
| `npm run plugin-check` | Plugin Check auf dem Release-Archiv des letzten Commits |
| `npm run i18n` | Aktualisiert die Übersetzungsdateien in `languages`, wenn sich Texte geändert haben. Danach übersetzt du das Neue in der PO-Datei und startest den Befehl noch einmal. |
| `npm run measure` | Vergleicht auf der Entwicklungssite Tabellen mit den Strukturen von WordPress, etwa zwei Minuten; siehe [docs/data-model.md](docs/data-model.md#measurement) |
| `npm run measure:audit-log` | Dasselbe für das Protokoll, mit `-- 100000 1000000` etwa drei Minuten |
| `npm run measure:assignments` | Fragt mit 5.000 Personen ab, wer wo arbeitet, weniger als eine Minute |
| `npm run measure:grants` | Vergleicht Wege, die vergebenen Rollen zu speichern, mit `-- 2000 20000` etwa zwei Minuten |
| `npm run measure:audiences` | Fragt mit 50.000 Inhalten ab, wer was sieht, etwa acht Minuten |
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
