# Railway production deployment

Cooksy should run as three Railway services in one project:

1. `cooksy-web`: the Vite build served by Caddy and the only service with a public domain.
2. `cooksy-api`: the private Laravel service built by Railpack.
3. `Postgres`: Railway's managed PostgreSQL service.

Caddy proxies the API, Sanctum, Google OAuth, and health-check paths to Laravel. Keeping browser traffic on the public web domain is required by Cooksy's cookie-based Sanctum authentication. Do not point the browser directly at a second public API domain.

## Before deployment

- Run the backend and frontend verification commands documented in `README.md`.
- Commit and push the complete working tree. Railway's GitHub source deploys committed code, not local changes.
- Keep `backend/.env` private. Never paste secrets into Git, build arguments, or Vite variables.
- Generate a production `APP_KEY` locally with `php artisan key:generate --show` and store it only in Railway.

## PostgreSQL

Create a Railway PostgreSQL service named `Postgres`. The Laravel service needs these reference settings:

```dotenv
DB_CONNECTION=pgsql
DB_URL=${{Postgres.DATABASE_URL}}
```

Laravel reads `DB_URL`; Railway's database exposes `DATABASE_URL`, so the reference mapping is intentional. Migrations run in the backend pre-deploy command. Set `RAILPACK_SKIP_MIGRATIONS=true` to prevent Railpack from also running them during application startup.

## Laravel service

Create a service named `cooksy-api` from the Cooksy GitHub repository.

- Root directory: `/backend`
- Config-as-code path: `/backend/railway.toml`
- Fixed private port: `PORT=8080`
- Public domain: none
- Private networking: enabled by default

Configure these variables. Values marked as URLs must use the final HTTPS domain generated for `cooksy-web`.

### Application and browser authentication

```text
APP_NAME
APP_ENV
APP_KEY
APP_DEBUG
APP_URL
FRONTEND_URL
FRONTEND_URLS
SANCTUM_STATEFUL_DOMAINS
SESSION_DRIVER
SESSION_DOMAIN
SESSION_SECURE_COOKIE
SESSION_SAME_SITE
SESSION_ENCRYPT
CACHE_STORE
QUEUE_CONNECTION
LOG_CHANNEL
LOG_LEVEL
PORT
RAILPACK_SKIP_MIGRATIONS
```

Production settings should use the web HTTPS URL for `APP_URL`, `FRONTEND_URL`, and `FRONTEND_URLS`; the web hostname without a scheme for `SANCTUM_STATEFUL_DOMAINS`; a host-only cookie by leaving `SESSION_DOMAIN` unset; secure cookies; `lax` SameSite; and database-backed sessions and cache. Use `LOG_CHANNEL=stderr` so application logs appear in Railway. Cooksy currently sends verification notifications synchronously, so it does not need a queue worker; `QUEUE_CONNECTION=sync` is sufficient.

### Recipe and AI providers

```text
GEMINI_API_KEY
GEMINI_MODEL
GEMINI_FALLBACK_MODEL
OPENROUTER_API_KEY
OPENROUTER_MODEL
OPENROUTER_SITE_URL
OPENROUTER_APP_NAME
SPOONACULAR_API_KEY
```

`OPENROUTER_SITE_URL` should be the public web HTTPS URL. OpenRouter remains optional if the configured Gemini quota is sufficient.

### Email verification

Railway Free, Trial, and Hobby plans block outbound SMTP. Cooksy therefore includes a direct Brevo HTTPS transport for verification codes. Create a Brevo API key and verify the sender address or domain in Brevo, then configure:

```text
MAIL_MAILER=brevo
BREVO_API_KEY
MAIL_FROM_ADDRESS
MAIL_FROM_NAME
```

The optional `BREVO_CONNECT_TIMEOUT`, `BREVO_TIMEOUT`, and `BREVO_ATTEMPTS` variables default to 5 seconds, 8 seconds, and two total attempts. Keep the defaults unless there is a measured need to change them.

Resend is also possible if its Laravel transport package and a verified sender domain are configured.

For an HTTPS Resend deployment, configure:

```text
MAIL_MAILER
RESEND_API_KEY
MAIL_FROM_ADDRESS
MAIL_FROM_NAME
```

On Railway Pro or above, SMTP is available and uses:

```text
MAIL_MAILER
MAIL_SCHEME
MAIL_HOST
MAIL_PORT
MAIL_USERNAME
MAIL_PASSWORD
MAIL_TIMEOUT
MAIL_FROM_ADDRESS
MAIL_FROM_NAME
```

Do not configure both approaches. Seal API keys and passwords in Railway after confirming delivery.

### Google sign-in

```text
GOOGLE_CLIENT_ID
GOOGLE_CLIENT_SECRET
GOOGLE_REDIRECT_URI
```

In Google Cloud, add the public web HTTPS URL as an authorized JavaScript origin and add this exact callback as an authorized redirect URI:

```text
https://WEB_DOMAIN/auth/google/callback
```

Set `GOOGLE_REDIRECT_URI` to the same callback. Google OAuth applications left in testing mode allow only configured test users.

## Frontend service

Create a service named `cooksy-web` from the same GitHub repository.

- Root directory: `/frontend`
- Config-as-code path: `/frontend/railway.toml`
- Generate the project's public Railway domain here.
- Set `BACKEND_URL` to the private Laravel origin, with no trailing slash:

```dotenv
BACKEND_URL=http://${{cooksy-api.RAILWAY_PRIVATE_DOMAIN}}:${{cooksy-api.PORT}}
```

Do not set `VITE_API_URL` or `VITE_AUTH_URL` in production. Their absence makes Cooksy use same-origin `/api`, `/sanctum`, and `/auth` URLs, which Caddy proxies privately.

After Railway generates the web domain, update all URL and hostname variables on `cooksy-api`, update Google Cloud OAuth, and redeploy both services.

## Release verification

Verify the following against the public `cooksy-web` HTTPS domain:

1. `/up` responds successfully.
2. A new email/password account receives a verification code.
3. Verification signs the user in and remains signed in after a page refresh.
4. Google sign-in returns to Cooksy without an OAuth state error.
5. Ingredient search and named-recipe search both return recipes.
6. Favorites and profile preferences remain after a redeploy.
7. Laravel errors appear in Railway logs without exposing credentials.

No persistent filesystem volume is currently required. User data, sessions, cache, favorites, and recent searches live in PostgreSQL; Google profile images remain remote URLs. Railway's ephemeral filesystem is acceptable for temporary files and logs.
