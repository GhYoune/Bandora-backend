# Bandora backend

Laravel 13 + Filament 5 API for the Next.js app in `../Bandora`. `README.md` is the runbook; this file records the gotchas that are easy to miss.

## Setup and commands

- Requires PHP 8.3+ (not on PATH in this checkout), Composer, and Node for Vite/Filament assets. No `.env`, `vendor/`, or `node_modules/` is present yet.
- Listening audio splitting needs **ffmpeg and ffprobe** on PATH for the web server user (`sudo apt install ffmpeg`). When they are missing, `RecordingSplitter` shows that explicitly; the teacher can still upload one file per part.
- The tracked root `bandora` file is a stale SQLite DB: its schema predates the custom-practice/decks migration. Do not migrate or seed against it. Copy `.env.example` to `.env`, point `DB_DATABASE` at a fresh `database/database.sqlite`, then `php artisan migrate --seed` and `php artisan storage:link`.
- `composer test` clears the config cache before `php artisan test`; prefer it over a bare `php artisan test` after config changes. Focus with `php artisan test tests/Feature/Api/AttemptTest.php` or `--filter=<name>`.
- `phpunit.xml` forces in-memory SQLite, sync queue, and array mail/cache/session, so tests need no external services.
- `vendor/bin/pint --test` is the only lint/format check; there is no CI workflow or pre-commit config in the repo.
- AI marking is queued: run `php artisan queue:work` beside `php artisan serve` locally (`QUEUE_CONNECTION=database`). `composer dev` delegates to Laravel's `dev` command.
- `MAIL_MAILER=log`: password-reset emails land in `storage/logs/laravel.log`. New accounts are auto-verified, so no verification email is sent.

## Boundaries and contracts

- `routes/api.php` is the `/api/v1` surface; browser redirects (Google OAuth, email verification, recording playback) are in `routes/web.php`. `../contract/openapi.yaml` holds the shapes and business rules but is not checked out here; when it is absent, `app/Http/Presenters/Api.php` and the feature tests are the executable spec.
- Responses are shaped in `app/Http/Presenters/Api.php` (one method per contract schema, camelCase keys). Keep it in sync with the frontend mock handlers. Refusals use `BusinessException` → `{message, code}` (default 403); tests assert exact code strings.
- SPA auth is Sanctum stateful cookies (`statefulApi()` in `bootstrap/app.php`). In tests use the `$this->spa` headers, `$this->student()` / `$this->actAs()` helpers, and `$this->seedCatalog()` wherever packs/admin/sample tests are needed; `TestCase` uses `RefreshDatabase`.

## Domain rules that are easy to break

- Teacher tests are authored in Filament and compiled by `app/Services/Tests/TestCompiler.php`: answers inline as `[[answer]]`, alternatives with `|`, correct options ticked. The compiler strips answers into a separate key, numbers questions 1–40, and writes generated IDs back into `Test.form` so edits keep IDs stable.
- Listening/Reading tests need exactly 40 questions (admin list shows them red until then). Seeded sample tests reuse one content file and point audio at frontend placeholders.
- `MARKING_DRIVER=fake` is the only bound `AiMarker` driver (`AppServiceProvider` throws on an unknown value); a real provider must be registered there. `MarkAttempt` is queued and refunds credits if marking fails.
- Dashboard bands average the last 3 attempts and exclude practice attempts (`DashboardService`).
- The seeder creates the admin from `ADMIN_EMAIL`/`ADMIN_PASSWORD`, demo student `student@demo.dz`, packs, and sample tests; it is safe only on a fresh DB.

`CLAUDE.md` still contains the old Laravel Boost bootstrap stub; treat `AGENTS.md` and `README.md` as canonical.
