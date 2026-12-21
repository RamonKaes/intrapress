🇩🇪 [Deutsche Version](LIESMICH.md)

# IntraPress

[![CI](https://github.com/RamonKaes/intrapress/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/RamonKaes/intrapress/actions/workflows/ci.yml)
[![Status: early development](https://img.shields.io/badge/status-early%20development-orange)](#intrapress)
[![WordPress 6.7+](https://img.shields.io/badge/WordPress-6.7%2B-21759b?logo=wordpress&logoColor=white)](#requirements)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4?logo=php&logoColor=white)](#requirements)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-2a5ea7)](phpstan.neon.dist)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

IntraPress turns WordPress into an intranet in which everyone sees exactly the content of their locations, departments and committees.

> **Status:** early development. Version 0.1.0 is the foundation only and has no features for users yet. IntraPress is a working title.

## Requirements

- WordPress 6.7 or newer
- PHP 8.3 or newer

That is all you need to use IntraPress. Only if you want to work on its code, you also need:

- Composer for the coding standards, PHPStan and the unit tests
- Node.js 22.13 or newer and Docker for the integration tests and Plugin Check, which run in [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/), the official test environment of WordPress

## Installation

Put this folder into `wp-content/plugins/` under the name `intrapress` and activate the plugin:

```bash
wp plugin activate intrapress
```

## Structure

| Path | Content |
| --- | --- |
| `intrapress.php` | Plugin header, constants and start |
| `includes/` | Classes in the namespace `IntraPress` |
| `docs/` | [Hooks](docs/hooks.md) and the [review matrix](docs/review.md) |
| `tests/support/` | Shared code of the guards |
| `tests/unit/` | Tests without WordPress |
| `tests/integration/` | Tests with the WordPress test suite |
| `.github/workflows/` | Continuous integration |

The autoloader follows the WordPress file names: `IntraPress\Audience\Rule_Set` is in `includes/audience/class-rule-set.php`.

## Hooks

The hooks for other plugins are described in [docs/hooks.md](docs/hooks.md).

## Development

```bash
composer install
npm install
```

| Command | Purpose |
| --- | --- |
| `composer lint` | WordPress Coding Standards and PHP compatibility |
| `composer lint:fix` | Fix what can be fixed automatically |
| `composer analyse` | PHPStan at the strictest level |
| `composer test:unit` | Unit tests |
| `npm run env:start` | Start the development site (http://localhost:8890) and the test site (http://localhost:8891) |
| `npm run test:php` | Integration tests; they reset the database of the test site |
| `npm run test:php:multisite` | Integration tests on a multisite |
| `npm run plugin-check` | Plugin Check on the release archive of the last commit |
| `npm run env:stop` | Stop both sites |

## Help and contributing

| Topic | Place |
| --- | --- |
| Discuss features, ask questions | [easyq.info](https://easyq.info/ask) |
| Report a bug | [GitHub issues](https://github.com/RamonKaes/intrapress/issues/new/choose) |
| Report a vulnerability | Privately, see [SECURITY.md](SECURITY.md) |
| Contribute code | [CONTRIBUTING.md](CONTRIBUTING.md) |

Everyone who takes part follows the [code of conduct](CODE_OF_CONDUCT.md).

## License

[GPL-2.0-or-later](LICENSE)
