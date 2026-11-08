# Testing Guide and Coverage Gates

This repository uses PHPUnit 11 for backend PHP testing, Node.js's built-in test runner for frontend JavaScript testing, and strict coverage and static analysis gates.

---

## 1. Test Commands

### PHP
- **Fast test run (no coverage overhead)**:
  ```bash
  composer test
  # or: php artisan test
  ```
- **Test suite with coverage gate (enforces ≥ 80% aggregate line coverage and generates durable reports)**:
  ```bash
  composer test:coverage
  # or: php artisan test --coverage --min=80 --coverage-clover=coverage/php/clover.xml --coverage-html=coverage/php/html
  ```
- **DB-free unit suite**:
  ```bash
  php artisan test --testsuite=Unit
  ```
- **Static analysis (PHPStan level 6 across `app/`, `database/factories/`, `tests/`)**:
  ```bash
  composer stan
  # or: php -d memory_limit=2G vendor/bin/phpstan analyse
  ```

### JavaScript
- **Fast test run (Node built-in test runner)**:
  ```bash
  npm test
  # or: node --test tests/JavaScript/*.test.js tests/JavaScript/*.test.mjs
  ```
- **Test suite with coverage gate (via `c8` with `--check-coverage`)**:
  ```bash
  npm run test:coverage
  ```
  The JavaScript line coverage floor is **13%** (explicitly committed with `--check-coverage`, never automatically recomputed in CI). Generates HTML and LCOV reports in `coverage/js/`.

---

## 2. Local PCOV Installation (Windows / Laravel Herd)

PCOV provides fast, low-overhead code coverage for PHP 8.2+:

1. Download the Windows PCOV extension DLL matching your PHP version, architecture, and thread-safety:
   - For PHP 8.2 NTS x64 (Herd default): `php_pcov-1.0.11-8.2-nts-vs16-x64.zip` from PECL.
2. Extract `php_pcov.dll` to your PHP extensions directory:
   ```
   C:\Users\<user>\.config\herd\bin\php82\ext\php_pcov.dll
   ```
3. Enable the extension in your `php.ini` (`C:\Users\<user>\.config\herd\bin\php82\php.ini`):
   ```ini
   extension=pcov
   ```
4. Verify driver availability:
   ```bash
   php -r "var_dump(extension_loaded('pcov'));" # bool(true)
   ```

---

## 3. Database Safety Rules

- Tests run strictly on the dedicated MySQL testing database: `sat_app_testing` under `APP_ENV=testing`.
- `AppServiceProvider` and `tests/TestCase.php` enforce database safety guards: destructive database commands are blocked if `APP_ENV !== 'testing'` or database is not `sat_app_testing`.
- Laravel's test lifecycle natively resets Carbon test clocks between tests.

---

## 4. Continuous Integration (CI)

The GitHub Actions CI workflow (`.github/workflows/ci.yml`) enforces all gates:
1. Composer dependency audit (`composer audit --locked`).
2. NPM audit (`npm audit --audit-level=high`).
3. JavaScript test coverage floor check (`npm run test:coverage`).
4. Production frontend build (`npm run build`).
5. PHPStan static analysis (`vendor/bin/phpstan analyse`).
6. PHPUnit test suite with 80% coverage check (`php artisan test --coverage --min=80 --coverage-clover=...`).
7. Durable coverage reports uploaded as CI artifacts (`coverage/`, including when threshold checks fail).
