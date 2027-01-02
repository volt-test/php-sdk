# Contributing

Thanks for wanting to help with the VoltTest PHP SDK. This page covers how to pick something to work on, which branch to use, and what I check before merging.

## Pick something first

Have a look at the pinned [SDK 2.0 roadmap](https://github.com/volt-test/php-sdk/issues/49) issue. It lists what's done, what I'm building myself, and what's open for help.

When you find something you want to take, comment on its issue and wait until I assign it to you. That way two people don't end up building the same thing.

If you want to work on something that isn't on the roadmap, open a [discussion](https://github.com/volt-test/php-sdk/discussions) first and tell me what you have in mind. I'd rather agree on the approach before you spend time on it. I may close a pull request that has no issue or discussion behind it.

Small things, like a typo or a clear bug with a test, can go straight to a pull request.

## Branches

| Branch | What's on it | Use it for |
|---|---|---|
| `2.x` | SDK 2.0, a beta. This is the default branch. Names can change until 2.0.0. | New features and fixes for 2.0 |
| `release/v1.2.x` | 1.x, the stable version | Bug fixes for 1.x |
| `main` | The old 1.x branch | Nothing. Please don't open pull requests against it |

When a 1.x fix lands on `release/v1.2.x` and 2.0 has the same bug, I fix it on `2.x` too.

## Setup

You need PHP and Composer:

- `2.x` needs PHP 8.3 or newer.
- `release/v1.2.x` needs PHP 8.2 or newer, with the `pcntl` extension.

```bash
git clone https://github.com/<your-username>/php-sdk.git
cd php-sdk
composer install
```

A clone starts on `2.x`. For a 1.x fix, untick "Copy the `2.x` branch only" when you make your fork, and run `git checkout release/v1.2.x` before `composer install`.

`composer install` also downloads the VoltTest engine binary for your machine, so you need to be online.

## Checks

Run this before you open a pull request. CI runs the same thing.

```bash
composer check
```

That runs:

- `composer cs-check` for code style. `composer cs` fixes most style problems for you.
- `composer analyze` for PHPStan.
- `composer test` for PHPUnit.

On `2.x`, PHPStan runs at level max. Older code has known errors listed in `phpstan-baseline.neon`:

- Please don't add lines to that file. New code should pass without it.
- If your change fixes one of those errors, delete its line. CI fails when a line in the baseline no longer matches anything.

If PHPStan runs out of memory, give it more: `php -d memory_limit=-1 vendor/bin/phpstan analyze`.

## Pull requests

- Keep each pull request to one change. Small ones get reviewed faster.
- A bug fix needs a test that fails without the fix.
- A new public method needs tests and a short docblock.
- Write commit messages in the imperative, with a subject under about 72 characters, like `Quote the engine path when starting the process`. Add a line or two below it if the reason isn't obvious.
- Fill in the pull request template and link the issue it closes.

I review every pull request myself, and CI has to pass before I merge.

## Bugs and security

- For a bug, open an issue using the bug report template.
- For a security problem, please don't open a public issue. See [SECURITY.md](SECURITY.md).

## License

Anything you contribute is released under the [MIT License](LICENSE.md), like the rest of the SDK.

## Code of conduct

Please follow the [code of conduct](CODE_OF_CONDUCT.md).
