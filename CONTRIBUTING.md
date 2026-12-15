# Contributing to Thelia

Thanks for helping improve Thelia. This guide covers how to send a pull request and the checks it needs to pass.

## Where to contribute

Pull requests for the framework go to [thelia/thelia](https://github.com/thelia/thelia). Modules live under [thelia-modules](https://github.com/thelia-modules); open the pull request on the module's own repository. To report a bug or suggest a feature, open an issue.

## Working on a change

Fork the repository, then create a branch for your work:

```bash
git checkout -b fix/short-description
```

Use a descriptive name prefixed by the type of change (`feat/`, `fix/`, `chore/`, `docs/`, `refactor/`, `test/`). The [README](Readme.md) explains how to set up a local environment and install Thelia.

## Coding standard

Thelia follows PSR-12. The project ships a php-cs-fixer configuration, so you do not have to apply the rules by hand:

```bash
ddev exec composer cs        # fix the code style
ddev exec composer cs-diff   # check without changing files
```

Write code that reads like the code around it. Avoid abbreviations in names, and keep PHPDoc only where the types are not already clear from the signature.

## Checks before opening a pull request

Run the checks and make sure they are green:

```bash
ddev exec composer cs-diff    # coding standard
ddev exec composer phpstan    # static analysis
ddev exec composer test       # PHPUnit suites: unit, integration, api, http-flexy, http-backoffice
```

`composer ci` runs the three in order. The continuous integration workflow runs them again on your pull request, on PHP 8.3, 8.4 and 8.5.

There, the integration tests run in three parallel jobs. To replay one part locally, for example the second:

```bash
ddev exec 'composer test:integration -- $(php bin/test-shard tests/Integration 2 3 --durations=.github/test-durations.json)'
```

To get the test result sooner while you work, `composer test:parallel` plays the same five suites on several processes at once, each on its own database (`test_1`, `test_2`, ...), and prints one line per work unit and the totals. On two processes the tests take about half the time; each process more needs a CPU core and the memory of one more test run. `--processes=N` sets the number of processes (default: 4 at most, one per core), `--no-prepare` reuses the databases of the previous run, and `--dry-run` lists the work units without running anything. `composer test` remains the reference: run it before you open a pull request.

Write commit messages in English, in the imperative, with a type prefix, for example `fix: prevent double tax on free shipping`. Keep one concern per commit.

Each pull request also gets an evidence report (tests seen failing without the change, public surface changes, new duplicated code) and a review tier label. Neither blocks the merge for now.

Maintainers merge through the merge queue: it replays the checks on top of the latest `main`, so a pull request does not need to be rebased by hand before it is merged.

## Writing tests

The suites, from the cheapest to the most expensive test (orders of magnitude measured on `main`):

- `unit` (`tests/Unit`): plain PHP objects, no kernel and no database. Under 1 ms per test.
- `integration` (`tests/Integration`): the kernel and the test database, usually through `Thelia\Test\IntegrationTestCase`. About 0.1 s per test.
- `api` (`tests/Api`): HTTP requests to the API, through `Thelia\Test\ApiTestCase`. About 0.15 s per test.
- `http-flexy` and `http-backoffice` (`tests/Http`): front office and back office pages. About 0.3 s per test.

Prove a business rule once, at the lowest level that can prove it: a unit test when the rule reads neither the database nor the container, an integration test otherwise. The levels above do not replay the rule.

- An API test checks the HTTP contract: status code, shape of the response, access rights, and one refusal per route.
- An HTTP test checks the wiring and the rendering: the page displays, the form posts with its CSRF token, the redirect goes where it should. Write one nominal path and one refusal per screen.
- A data provider lists equivalence classes, not the cartesian product of the inputs. The same invariant over N values is one test with a loop.
- Do not test a getter, a constant or the default value of a DTO.
- A test that takes more than a second says why in a comment, for example a real timeout or real concurrency.

Before adding a test, look for the one that already proves the rule and extend it. The evidence report on your pull request shows how many test methods you add or remove at each level.

## Mutation testing

Mutation testing checks that the unit tests would notice a bug. [Infection](https://infection.github.io) makes small changes to the core code, for example negating a condition or moving a boundary, and runs the unit tests again. When no test fails, the change is an escaped mutant: a test is missing, or it does not check the result closely enough.

```bash
ddev exec composer test:mutation   # the core lines your branch changes since origin/main
```

If your clone names the main repository differently, pass its branch: `ddev exec composer test:mutation -- --git-diff-base=upstream/main`. The report counts separately the changed lines that no unit test executes, because mutation testing cannot check them. `ddev exec php vendor/bin/infection` checks every core line the unit tests execute and takes a few minutes.

Infection reads the code coverage through PCOV. The DDEV configuration installs it and keeps it off for everything else; run `ddev restart` after pulling a change to `.ddev/`.

Pull requests that change `core/lib/Thelia` get the same check from the `mutation` workflow. It annotates the changed lines on the pull request and does not block the merge.

## Database and schema changes

The SQL files in `setup/` are generated, not edited by hand. If you change reference or demo data, edit `setup/insert.sql.tpl` and regenerate the SQL:

```bash
ddev exec php Thelia generate:sql
```

A new configuration variable needs its purpose as well as its row: the variables screen shows `config_i18n.title`, and a variable seeded without one is listed with an empty purpose. Add the variable to the `config` block of `setup/insert.sql.tpl` and its `intl()` row to the `config_i18n` block, put the wording in the catalogs of `setup/I18n` (a key missing there is seeded `NULL`), and give the update script of the release the same titles for the shops that upgrade (the `config_title_seed` block of `setup/update/sql/3.3.0.sql` shows the form). `tests/Unit/Install/UpdateScriptTest.php` refuses a visible variable without a title on either path.

If you change a Propel schema, regenerate the model classes and SQL as described in the database section of the [documentation](https://doc.thelia.net). For a module, `php Thelia module:generate:model` and `php Thelia module:generate:sql` rebuild its model and schema. Do not commit the generated `setup/insert.sql`, `setup/thelia.sql` or Propel base classes without the matching source change.

## Translations

Keep user-facing strings in English in your pull request. Translations into other languages are coordinated by the maintainers before each release. To help translate Thelia, reach out through the community channels below.

## Community

- Documentation: <https://doc.thelia.net>
- Discord: <https://discord.gg/YgwpYEE3y3>
- Forum: <https://forum.thelia.net/>
