# Contributing to IntraPress

Thank you for helping. IntraPress follows the WordPress way in everything: the coding
standards, the handbooks and how core does a thing where the handbooks are silent.

## Where to go

| Topic | Place |
| --- | --- |
| Ideas for features and improvements | [easyq.info](https://easyq.info/ask), with the tag `feature-request` |
| Questions about setup and use | [easyq.info](https://easyq.info/ask) |
| Bugs | [GitHub issues](https://github.com/RamonKaes/intrapress/issues/new/choose) |
| Security vulnerabilities | Privately, see [SECURITY.md](SECURITY.md) |

Features are discussed on easyq.info, not in GitHub issues. Post one idea per question,
name IntraPress as the project and describe the problem you want solved, not only the
solution you have in mind. Search first: if the idea is already there, vote for it or
add what is missing. Posting needs an account.

## Before you write code

- Small fixes: open a pull request right away.
- New features and larger changes: wait until the idea is agreed on easyq.info, so that
  nobody works for nothing. Link the discussion in the pull request.

## Development

The setup and all commands are described in [README.md](README.md#development). In short:

```bash
composer install
npm install
npm run env:start
```

## Pull requests

- One topic per pull request, with tests: integration tests for what needs WordPress
  (`tests/integration`), unit tests for the rest (`tests/unit`), and tests with Node for what
  a script does without a browser (`tests/js`).
- Before you push, run at least `composer lint`, `composer analyse` and the tests of the
  parts you changed. The continuous integration runs everything, including Plugin Check.
- Never show or reveal content to people outside its audience, on any path: pages,
  search, REST API, feeds, emails and files. A change that affects who sees what needs a
  test for the people who must not see it.
- New routes, post types, hooks and files are checked by guards that read them from the
  plugin. A red guard is answered in the code, not by loosening the guard. What is checked
  and what is open stands in [docs/review.md](docs/review.md).
- No requests to external services and no tracking.
- Do not build what WordPress already brings.
- Code, comments and documentation are in English. Every file, class, method, function,
  property, constant and hook has a docblock with `@since`.
- Translatable strings use the text domain `intrapress`, whole sentences and a translator
  comment for every placeholder. After changing texts run `npm run i18n` and translate them
  in `languages`. If you do not speak German, say so in the pull request.
- A change to `README.md` is made in its German translation `LIESMICH.md` as well. If you
  do not speak German, say so in the pull request.

Everyone who takes part follows the [code of conduct](CODE_OF_CONDUCT.md).

## License

By contributing you agree that your contribution is licensed under GPL-2.0-or-later, the
license of IntraPress.
