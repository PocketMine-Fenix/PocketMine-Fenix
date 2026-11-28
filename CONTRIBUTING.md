# Contributing to PocketMine-Fenix

Code contributions are welcome! Please submit changes using GitHub Pull
Requests against the `stable` branch (or `minor-next` for larger API changes).

## Repository layout

| Path | Contents |
|------|----------|
| `src/` | Server source code (the `pocketmine` namespace) |
| `src/fenix/` | Code that only exists in PocketMine-Fenix (see [UPSTREAM.md](UPSTREAM.md)) |
| `generated/` | Code generated from data files — regenerate with `composer update-codegen` |
| `tests/` | PHPUnit tests, PHPStan rules and integration test plugins |
| `tools/` | Developer utilities |

PocketMine-Fenix is based on [NetherGamesMC/PocketMine-MP](https://github.com/NetherGamesMC/PocketMine-MP),
which builds on [Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP), the continuation of PocketMine-MP.
Protocol and game data libraries come from those projects through Composer. Keep changes to upstream
files as small as possible (a call into `src/fenix/` instead of new logic in place), so that
upstream releases keep merging cleanly. [UPSTREAM.md](UPSTREAM.md) explains the procedure.

## Branches

- `stable` - releases and bug fixes
- `minor-next` - next minor release (new features, API additions)

## Coding standards

- **Code must follow the project's PHP-CS-Fixer configuration** (`.php-cs-fixer.php`). CI runs `php-cs-fixer fix --dry-run --diff`.
- **PHPStan level 9 must pass** with no errors: `vendor/bin/phpstan analyze`.
- **PHPUnit tests must pass**: `vendor/bin/phpunit --bootstrap vendor/autoload.php tests/phpunit`.

## Pull requests

1. Fork the repository on GitHub.
2. Create a new branch for your changes.
3. Make your changes and add tests where appropriate.
4. Run the checks above locally.
5. Open a pull request describing what you changed and why.

Thanks for helping improve PocketMine-Fenix!
