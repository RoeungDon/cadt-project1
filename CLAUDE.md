# CLAUDE.md — cadt-project1 (RTR Room demo copy)

Read this before changing anything in this repo.

## What this repo is

- A **public** demo copy of RTR Room (rental management): Laravel 13 API (`laravel-app/`), Vue 3 + AdminLTE (`vuejs-app/`), MySQL 8, Docker (`compose.yaml`, `docker/`).
- **Demo data only.** Every name, phone, ID card, account and amount is invented. Never add real tenant data.
- The real system is the private repo `RTRroom`. Changes here must never touch it.
- The tenant phone app is a separate repo, `cadt-project1-mobile`. It uses `POST /api/mobile/tenant-login` and `/api/portal/*`, so don't break those routes.
- The owner (PuDon) reads Khmer. Reply in technical Khmer, give only the changed files or snippets, and say where each change goes.

## CI — `.github/workflows/ci.yml`

Every push to `main`/`master`, every pull request, and every Monday at 01:00 UTC run the jobs below. **CI must stay green.** A change is not finished until all jobs pass.

| Job | What fails it |
|---|---|
| Security · forbidden files | A tracked `.env`, `*.sqlite`, `*.sql(.gz)`, `docker/caddy/certs/*`, `*.pem/*.key/*.p12/*.pfx`, SSH key, `storage/app/private/*`, or tenant pictures/PDFs in `storage/app/public`. Also a real key or password in `laravel-app/.env.example` (empty and `null` are fine). |
| Security · secret scan | Gitleaks finds a password, token or key anywhere in the git history. |
| Laravel tests + audit | Any failing test (the security tests run first: TwoFactor, Login, Auth, Role, Permission, Private, Payment, Portal, Token), or `composer audit --locked` finds a vulnerable package. Abandoned packages only warn. |
| Vue build + audit | `npm run build` fails, or `npm audit --omit=dev --audit-level=high` finds a problem. |
| Security · CodeQL | Not blocking. Results appear in Security → Code scanning. Fix any new alert in your change. |
| Security · Docker/config scan | Trivy (config scan, HIGH/CRITICAL) finds a problem in a Dockerfile or `compose.yaml`. Accepted findings live in `.trivyignore`, one reason each. |
| Security · dependency review | Pull requests only. A new dependency with a known high-severity problem. |

### Run the same checks before you push

```bash
docker compose exec laravel php artisan test
docker compose exec laravel composer audit --locked
docker compose exec vuejs npm run build
docker compose exec vuejs npm audit --omit=dev --audit-level=high
git ls-files | grep -E '(^|/)\.env$|\.sqlite$|\.sql$|\.(pem|key)$|storage/app/private/.+'
```

The last command must print nothing. CI runs the tests on an in-memory SQLite database (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`), so tests must not depend on MySQL-only behaviour or on data that is already in the database.

### Rules for editing the workflow

- Keep `permissions: contents: read` at the top. Give a job more rights only where it needs them, as CodeQL does with `security-events: write`.
- **Pin third-party actions by full commit SHA**, with the version in a comment. `aquasecurity/trivy-action` is pinned that way already, because its old `0.x` tags were hijacked and then deleted in March 2026. Look up the SHA with `git ls-remote https://github.com/<owner>/<repo> refs/tags/<tag>^{}`. Never write a tag from memory.
- Never add `continue-on-error: true` to a security step to make CI green. Fix the cause, or add an ignore entry with a written reason (`.trivyignore`, an audit ignore in `composer.json` / `package.json`).
- Never put secrets in the workflow. CI needs none; it uses `.env.example` and `php artisan key:generate`.
- Keep job names as they are. Branch protection on `main` may require them by name.

### When a CI job fails

1. Read the failing step's log. Don't guess.
2. `composer audit` failure: `composer update "<vendor>/*" --with-all-dependencies`, run the tests, and commit only `laravel-app/composer.lock`.
3. `npm audit` failure: `npm audit fix` (never `--force` without checking), rebuild, and commit `vuejs-app/package-lock.json`.
4. Forbidden file: `git rm --cached <file>`, add it to `.gitignore`. If it held a secret, **rotate that secret**: it stays in the public history.
5. Trivy finding: fix the Dockerfile. Only a dev-only finding may go in `.trivyignore`, with a reason.

## Security rules (always)

- Services bind to `127.0.0.1` in `compose.yaml`. Never publish a port to `0.0.0.0` or the Internet.
- Tenant files stay in `storage/app/private` and are served only through signed links.
- New API routes need auth plus a role check (`owner` / `staff` / `viewer` / tenant portal), and a feature test that proves a lower role gets 403.
- Never display or commit `.env` values or database passwords.
- The dev Docker images run as root (accepted in `.trivyignore` for local use only). A production image must use a non-root `USER`.

## Git

- Work on `main` in small commits with clear English messages.
- Before a large change, make a backup: `./scripts/backup.sh`.
