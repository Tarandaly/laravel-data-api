# Contributing

Thank you for helping. Issues and pull requests are welcome.

## Before you start

* For a bug, open an issue with the steps to reproduce it, or a failing test.
* For a feature, open an issue first: the package implements the
  [Tarandaly Data API](https://github.com/Tarandaly/data-api-spec), and changes to the protocol are discussed there.
* Report security problems privately, as described in [SECURITY.md](SECURITY.md).

## Development

```bash
composer install
composer test      # Pest
composer analyse   # Larastan, level 8
composer format    # Pint
```

Every change needs tests. A pull request passes the test matrix (PHP 8.2 to 8.5, Laravel 12 and 13), static
analysis and the code style check.

## Commits and releases

* Commits follow [Conventional Commits](https://www.conventionalcommits.org): `feat:`, `fix:`, `docs:`, `test:`,
  `refactor:`, `ci:`, `chore:`; a body explains what changed and why.
* Add a line under `Unreleased` in [CHANGELOG.md](CHANGELOG.md) for every change users notice.
* Releases follow [Semantic Versioning](https://semver.org) and are tagged `vX.Y.Z`.

By contributing, you agree that your contributions are licensed under the Apache License 2.0.
