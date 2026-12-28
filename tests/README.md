# Tests

Three suites, about 200 checks, all run against a **local test copy** of the API with a separate
test database and stand-in services (no real email, no Gemini or Pixabay calls, nothing paid).
They refuse to run against moneymentorng.com or Render.

| Suite | What it checks |
|---|---|
| `api_test.py` (106) | Every endpoint's normal job: articles, sign-up/login, learner features, admin tools, password reset, CORS, sitemap, share pages, weekly AI job |
| `security_test.py` (70) | Tokens (expiry, tampering, `alg: none`, role from the database), logout revocation, one user reaching another's budget/expenses/progress (also by adding `user_id`), every admin endpoint as anonymous and normal user, ~3,500 junk requests to all endpoints (no crashes, no PHP warnings), rate limits with faked IPs, write flooding, AI/newsletter limits, logging and alerts when the database goes down |
| `ai_test.py` (20) | Gemini drafting and its fallbacks, bad/missing keys, Claude as the alternative, the once-a-week guard |

The frontend has its own browser suite (58 checks): `npm run test:browser`, see the frontend README.

## One-time setup on Windows (XAMPP)
1. In phpMyAdmin create an empty database **`mm_test`**.
2. Make a **separate copy** of this project folder for testing, e.g. `C:\xampp\htdocs\moneymentor-test`
   (the tests change `.env` for a moment and create test users, so keep them away from your dev copy).
3. In the test copy, copy `tests\env.test.example` to `.env`.
4. In the test copy, create the tables and starter articles:
   ```
   C:\xampp\php\php.exe bin\migrate.php
   C:\xampp\php\php.exe bin\seed_articles.php
   ```

## Running them
Open three Command Prompt windows in the test copy:
```
:: 1. the API (errors are written to api.log, which the security suite reads)
C:\xampp\php\php.exe -S 127.0.0.1:8099 -t public 2> api.log

:: 2. the stand-in services
C:\xampp\php\php.exe -S 127.0.0.1:8097 tests\mock\router.php

:: 3. the tests
set TEST_MYSQL=C:\xampp\mysql\bin\mysql.exe -N -u root mm_test
set TEST_PHP_LOG=api.log
python tests\run_all.py
```
Each suite prints PASS/FAIL per check and a summary; `run_all.py` exits with an error if anything failed.
Run one suite with e.g. `python tests\security_test.py`.

Settings you can change with `set NAME=value`: `TEST_API_URL` (default `http://127.0.0.1:8099/api/`),
`TEST_MYSQL`, `TEST_PHP_LOG`, `TEST_MAIL_LOG`, `TEST_ADMIN_EMAIL`, `TEST_ADMIN_PASSWORD`.

**Run them before every deploy**, and add a check whenever you fix a bug, so it can't come back.
