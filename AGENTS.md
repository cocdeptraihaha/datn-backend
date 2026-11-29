<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>

## Test rules

Every test must catch a credible regression that nothing else catches.

Before adding a test method:
- Check whether an existing test in `tests/Feature/Contract/` already asserts
  the same endpoint + payload + JSON paths. If yes, extend it instead of adding
  a second test that re-asserts the same contract.
- Do not add a test whose only assertion is a value the test itself supplied
  (echoing an id or number back), or that compares a helper's output with the
  same helper called twice.

Forbidden patterns (found during the 2026-11 test audit):
- Assertion-free tests, and "does not throw" checks on paths that cannot throw.
- Asserting `Schema::hasTable(...)` or a seeded count when a flat SQLite test
  database makes the assertion true regardless of the code under test.
- Grepping source text or migrations when a runtime assertion would catch the
  same regression.
- A status-only test duplicated by a JSON-shape test for the same endpoint.
  (Exception: auth/host/permission boundaries, where the status code *is* the
  contract.)

Before deleting a test, name the retained test that asserts the same contract
more completely. If no keeper exists, port the unique assertion first.

Budget: keep net new test lines per change under ~400. Keep the test +
test-support lines below roughly half of all tracked lines
(`git ls-files`, counted separately for `tests/` and `app/`).

Gate: `composer test` and `composer lint` must both pass.

## DATN shared project memory

When this checkout is inside DATN, read the [vault handbook](../Obsidian/00-Bat-dau/Bo-nho-agent.md) and follow the workspace [AGENTS.md](../AGENTS.md); when cloning only this repo, read [docs/AGENT_CONTEXT.md](docs/AGENT_CONTEXT.md).
