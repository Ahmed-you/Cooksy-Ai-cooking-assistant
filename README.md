# Cooksy

Cooksy is a responsive AI cooking assistant built with React/Vite and Laravel. The application supports conversational recipe discovery, filters, recipe details and nutrition, guided cooking, verified authentication, Google sign-in, favorites, recent searches, and profile preferences.

## Run locally

Start the API:

```powershell
cd backend
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8000
```

Start the frontend in a second terminal:

```powershell
cd frontend
npm install
npm run dev
```

The Vite development server proxies `/api` and `/sanctum` to `http://127.0.0.1:8000`. Keep the existing Gemini and Spoonacular secrets private. For local SQLite development, make sure `DB_URL` is blank so it does not override `DB_CONNECTION` and `DB_DATABASE`.

Cooksy uses `gemini-3.5-flash-lite` as its low-latency structured-extraction model and keeps `gemini-3.6-flash` as the smarter fallback. Gemini API quota and billing belong to the Google Cloud project attached to the API key; a Google AI Pro consumer subscription does not automatically activate paid API quota.

Always open the local application as `http://127.0.0.1:5173`, not `http://localhost:5173`. Google OAuth uses a host-scoped session cookie, so the hostname used to begin sign-in must match the `127.0.0.1` callback hostname.

## Email verification for Cooksy accounts

New email/password accounts receive a six-digit, one-time verification code. Codes are hashed in the database, expire after 10 minutes, are replaced when resent, and stop working after five incorrect attempts. Registration does not create an authenticated session until the code is verified. Favorites, profile settings, and authenticated recent searches require a verified account.

This verification is for accounts registered with email and password; it is separate from Google sign-in. The default local mailer writes messages to `backend/storage/logs/laravel.log` and **does not deliver them**. Cooksy now rejects registration with `EMAIL_DELIVERY_NOT_CONFIGURED` while a non-delivery mailer is active, instead of falsely claiming that a code was sent.

### Deliver verification codes with Brevo on Railway Hobby

Railway Hobby blocks outbound SMTP, so Gmail and SMTP relay settings cannot deliver from the deployed app. Cooksy includes a direct Brevo HTTPS transport that works without an SMTP connection.

1. Create a Brevo account at [brevo.com](https://www.brevo.com/).
2. In Brevo's sender settings, add and verify the email address or domain Cooksy will send from.
3. Open **SMTP & API > API Keys**, create an API key, and copy it immediately.
4. Configure these private variables on the Railway Laravel service:

```dotenv
MAIL_MAILER=brevo
MAIL_FROM_ADDRESS=your-verified-sender@example.com
MAIL_FROM_NAME="Cooksy"
BREVO_API_KEY=xkeysib-your-private-api-key
```

Cooksy posts verification messages to Brevo's HTTPS transactional-email endpoint with short connection/request timeouts and one retry for connection errors, rate limits, or server failures. Do not add the API key to Vite variables or commit it to Git.

### Deliver verification codes with Resend

Resend's free plan is suitable for development and a graduation-project launch. To send to arbitrary customer addresses, Resend requires a domain you own and can configure.

1. Create an account at [resend.com](https://resend.com/).
2. In **Domains**, choose **Add domain**. Prefer a sending subdomain such as `updates.yourdomain.com`.
3. Copy Resend's SPF and DKIM records into the DNS settings at your domain provider, then wait until Resend shows **Verified**.
4. In **API Keys**, create a sending key and copy it immediately; it is shown only once.
5. Put the following values in the private `backend/.env` file, replacing the example domain and API key:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=null
MAIL_HOST=smtp.resend.com
MAIL_PORT=587
MAIL_USERNAME=resend
MAIL_PASSWORD=re_your_resend_api_key
MAIL_TIMEOUT=10
MAIL_FROM_ADDRESS=verify@updates.yourdomain.com
MAIL_FROM_NAME="Cooksy"
```

6. From `backend`, run `php artisan config:clear`, register a new Cooksy account, and confirm that the six-digit code arrives. Check Resend's **Emails** log if it does not.

For testing before a domain is verified, Resend only permits mail to the Resend account owner's address. Never commit the API key.

### Gmail SMTP alternative

For temporary local testing, enable 2-Step Verification on the sender's Google account, create a Google App Password, and configure:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=null
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=your-address@gmail.com
MAIL_PASSWORD=your-16-character-app-password
MAIL_TIMEOUT=10
MAIL_FROM_ADDRESS=your-address@gmail.com
MAIL_FROM_NAME="Cooksy"
```

Never commit the App Password. Use a transactional mail provider for production volume and deliverability.

## Google sign-in

Google sign-in is optional and does not replace Cooksy's verification codes. Create its credentials as follows:

1. Open the [Google Cloud Console](https://console.cloud.google.com/) and select or create a project for Cooksy.
2. Open **Google Auth Platform**. Complete **Branding** with the app name, support email, and developer email.
3. Under **Audience**, choose **External**. While the app is in testing, add every Google account that should be able to sign in as a test user.
4. Under **Data Access**, keep only the basic OpenID scopes: `openid`, `email`, and `profile`.
5. Open **Clients**, click **Create client**, and choose **Web application**.
6. Name it `Cooksy Web`. Under **Authorized JavaScript origins**, add `http://127.0.0.1:5173`.
7. Under **Authorized redirect URIs**, add this exact URI (same protocol, host, port, path, and no trailing slash):

```text
http://127.0.0.1:8000/auth/google/callback
```

8. Click **Create**, copy the Client ID and Client Secret, and add them only to `backend/.env`:

```dotenv
GOOGLE_CLIENT_ID=your-client-id
GOOGLE_CLIENT_SECRET=your-client-secret
GOOGLE_REDIRECT_URI=http://127.0.0.1:8000/auth/google/callback
```

9. Run `php artisan config:clear` in `backend`, restart the Laravel server, open `http://127.0.0.1:5173/login`, and select **Continue with Google**.

Production must use an HTTPS redirect URI on a domain you control. Google sign-in uses a full browser redirect and requests only the OpenID, email, and profile scopes; OAuth tokens are not stored by Cooksy.

On Windows, Cooksy explicitly gives Socialite the trusted CA bundle at `backend/storage/certs/cacert.pem`. Keep TLS verification enabled; do not work around certificate errors with `verify=false`.

## AI search providers and quota fallback

Cooksy uses a strict structured JSON contract with two searchable modes:

- `recipe_name` maps the named dish to Spoonacular's `query` parameter.
- `ingredients` maps the ingredient list to `includeIngredients` and ranks by maximum used ingredients.

Conversation-only messages use an empty mode and never call Spoonacular. Gemini is the primary parser. If Gemini reaches quota, Cooksy can use OpenRouter and finally a local parser for direct dish and ingredient requests, so the application does not misreport quota exhaustion as a misunderstood message.

To enable the optional OpenRouter fallback, create a key at [openrouter.ai](https://openrouter.ai/) and add it only to `backend/.env`:

```dotenv
OPENROUTER_API_KEY=your_openrouter_key
OPENROUTER_MODEL=openrouter/free
OPENROUTER_SITE_URL=http://127.0.0.1:5173
OPENROUTER_APP_NAME=Cooksy
```

Then run `php artisan config:clear`. The free router is useful as a fallback but has variable model availability and lower limits; it should not be treated as unlimited production capacity. Google AI Pro consumer benefits do not automatically change the Gemini Developer API quota for this project. Higher Gemini API tiers are managed through the API project's billing and quota settings.

## Verification

```powershell
cd backend
php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml
php vendor/bin/pint --test

cd ../frontend
npm run lint
npm test
npm run test:e2e
npm run build
```

The Playwright suite runs the core flows at the Figma desktop and mobile viewports and compares Chat Start and Search Results with committed visual snapshots. It uses the locally installed Chrome browser.

The main routes are `/`, `/search`, `/recipes/:id`, `/recipes/:id/cook`, `/favorites`, `/login`, `/register`, `/verify-email`, and `/profile`.
