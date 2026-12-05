# Contributing to StoneScriptPHP

Thanks for helping out. This is the core framework library. New applications start from the
[StoneScriptPHP-Server](https://github.com/progalaxyelabs/StoneScriptPHP-Server) skeleton.

## Before you start

- Search the [issues](https://github.com/progalaxyelabs/StoneScriptPHP/issues) first.
- For anything larger than a small fix, open an issue to discuss the change before writing code.
- Report security problems privately, as described in [SECURITY.md](SECURITY.md).

## Setup

Requires PHP 8.5 or newer with the `pdo_pgsql` extension, and Composer.

```bash
composer install
composer test        # runs phpunit
composer analyse     # runs PHPStan with both configs
```

The PHPStan configs live in `tools/phpstan/`. `phpstan.neon` (level 5, with `phpstan-baseline.neon` for known
issues) covers all of `src/`, and `phpstan-binding.neon` (level max) covers the typed-request-binder code.
`rules.neon` stays in the repo root because apps include it by path.

## Code guidelines

- PHP 8.5, PSR-12 style.
- Business logic lives in PostgreSQL functions. Models wrap them with PHP types, and routes handle HTTP validation
  and authentication.
- Add tests under `tests/` for every new feature, and a regression test for every bug fix.
- Do not edit files under `vendor/`.

## Documentation

- Feature guides go in `docs/guides/`, upgrade notes in `docs/upgrading/`, and design documents in `docs/design/`.
  Add new pages to [docs/README.md](docs/README.md).
- Add an entry to [CHANGELOG.md](CHANGELOG.md) for every user-visible change. If a release needs migration steps,
  add `docs/upgrading/UPGRADING-<version>.md`.

## Pull requests

- Keep each pull request focused on one change.
- Make sure the tests pass and the PHPStan baseline does not grow.
- If you change a file that ships with the package, regenerate the manifest as the last step:
  `php scripts/build-framework-manifest.php`. A unit test fails when it is stale.
- Describe what changed and why, and link the issue.

## License

By contributing you agree that your contributions are licensed under the [MIT License](LICENSE).
