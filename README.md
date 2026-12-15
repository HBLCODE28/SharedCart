# SharedCart

## Third-party assets

The interface uses [Tabler Icons](https://tabler.io/icons), licensed under the MIT License.

**Shared shopping lists for households, flatmates, and teams.**

SharedCart is a mobile-friendly PHP web application for keeping a group shopping list in sync. Create a group, invite people, add what is needed, and let everyone see when an item has been picked up.

## What it does

- Create shopping groups from an empty list or a quick-start template.
- Invite people with a link or QR code; group managers can approve join requests.
- Add items with quantities, optional images, suggestions, and staple-item support, including a configurable days-or-weeks return schedule for completed staple items.
- Convert regular items to staples or back through the item menu after confirmation, preserving the item and comments while clearing completion and repeat settings. Conversion text ships with the menu in all 11 languages to tolerate older language bundles.
- Mark items as bought, track group activity, and keep members notified.
- Capture or choose a kitchen image to help build a list.
- Use the Progressive Web App shell with offline action syncing and retry controls.
- Manage accounts, groups, reports, moderation, audit data, and system health from an administrator dashboard.
- Offer a multilingual interface whose layout follows the selected language direction.

## How a shared list flows

1. A member creates a group—optionally starting with a household, weekly-shopping, or Friday-meal template.
2. They share an invitation link or QR code with the people who should participate.
3. Members add items and quantities; the list keeps a record of activity and can notify affected members.
4. When someone buys an item, they mark it complete so the group has one current view of what remains.

## Technology

| Area | Used in this project |
| --- | --- |
| Application | PHP, browser JavaScript, HTML, CSS |
| Data | MySQL/MariaDB via PDO |
| Client experience | Progressive Web App manifest and service worker |
| Icons | Tabler Icons sprite |
| Quality checks | Playwright and axe-core |

## Project layout

```text
.
├── htdocs/              Web root: pages, styles, client code, and the API
│   ├── api/             Router, helpers, and feature-specific API routes
│   ├── index.html       Main shared-list experience
│   ├── admin.html       Administrator interface
│   └── sw.js            Service worker
├── docs/                Repository documentation assets
├── qa/                  Playwright test helpers and guidance
├── schema.sql           Initial database schema
└── migration-share.sql  Migration for the sharing-related schema
```

## Local setup

### Prerequisites

- PHP with PDO and a MySQL-compatible database driver
- MySQL or MariaDB
- Node.js and npm (for the quality checks)

### Configure the application

1. Create a database and import [`schema.sql`](schema.sql). Apply [`migration-share.sql`](migration-share.sql) when upgrading an existing installation.
2. Create the configuration file required by `htdocs/api/index.php` outside this repository. It must provide the database connection and any mail settings used by the application.
3. Configure a PHP-capable web server with `htdocs/` as its document root.
4. Open the site in a browser and create an account.

### Recipe-import configuration

Keep the following values only in the protected server `config.php`; never put the API key in browser code, a service worker, or this repository.

```php
const OPENAI_API_KEY = 'your-secret-key';
const OPENAI_RECIPE_MODEL = 'gpt-6-luna';
const OPENAI_TRANSCRIPTION_MODEL = 'gpt-transcribe';
// USD per 1 million tokens. Keep only the models actually used by this app.
const RECIPE_IMPORT_MODEL_RATES_USD = [
    'gpt-6-luna' => [
        'input' => 0.10,
        'cached_input' => 0.01,
        'output' => 0.50,
    ],
];
const RECIPE_IMPORT_MONTHLY_BUDGET_USD = 15.00;
const RECIPE_IMPORT_MAX_COST_USD = 0.03;
const RECIPE_IMPORT_DAILY_QUOTA = 4;
```

The rate keys are model IDs and the values are USD per one million tokens.
Use the exact model returned by OpenAI, including any dated model suffix. If a
model has no configured rate, SharedCart deliberately records its cost as
unknown instead of treating it as zero. The example rates are OpenAI standard
processing rates for `gpt-6-luna`; review the official OpenAI pricing page
before changing models or processing modes.

The recipe-import API reserves at most `$0.03` before processing each recipe and stops accepting new imports when the shared `$15` monthly budget is exhausted. Administrators can export the content-free JSON cost report from `GET /api/recipe-imports?report=1`.

Verify that the worker can authenticate to OpenAI and access the configured recipe model without submitting a recipe or generating model tokens:

```bash
sudo -u www-data /usr/bin/php /var/www/sharedcart.h1la.com/bin/recipe-import-worker.php --health-check
```

For safe server-side recipe-import QA and diagnostics (no recipe content, API key, image, or full URL is printed), run:

```bash
sudo -u www-data /usr/bin/php /var/www/sharedcart.h1la.com/bin/recipe-import-qa.php
sudo -u www-data /usr/bin/php /var/www/sharedcart.h1la.com/bin/recipe-import-qa.php --with-openai
```

The second command additionally runs the read-only OpenAI model health check. The diagnostic report contains job states, recent sanitized failures, OpenAI HTTP status/timing/request IDs, and remaining-rate-limit headers when available. Diagnostic records are automatically kept for 30 days.

Configuration, credentials, uploads, and generated reports are intentionally excluded from Git. Do not commit them.

### Browser-push configuration

Browser notifications are optional. SharedCart presents the native browser permission prompt from its notification call-to-action. If a user has already blocked it, the profile provides device-specific instructions for enabling it again. SharedCart then sends a browser notification to the person who added an item when another group member marks that item as taken.

Install the server-side library in the project root (this creates the private `vendor/` directory):

```bash
composer require minishlink/web-push
```

Generate one VAPID key pair once, store it securely, and reuse it:

```bash
php -r "require 'vendor/autoload.php'; print_r(\Minishlink\WebPush\VAPID::createVapidKeys());"
```

Add the generated values only to the protected server `secret/config.php`:

```php
const VAPID_SUBJECT = 'mailto:admin@h1la.com';
const VAPID_PUBLIC_KEY = 'generated-public-key';
const VAPID_PRIVATE_KEY = 'generated-private-key';
```

Never expose or commit the private key. HTTPS is required. A user who previously denied notifications must re-enable them in Chrome's site permissions before opening the notifications bell again.

## Quality checks

Install dependencies, copy `qa/.env.example` to `qa/.env`, provide disposable non-administrator test-account values, then run:

```bash
npm ci
npm run qa:smoke
npm run qa:e2e
npm run qa:security
# or run every suite
npm run qa:full
```

See [`qa/README.md`](qa/README.md) for the test-data policy and the known invitation-method security test.

## Deployment notes

- Deploy the contents of `htdocs/` as the public web root.
- Keep PHP configuration, database credentials, mail credentials, user uploads, and runtime logs out of the repository.
- Serve the application over HTTPS in production, especially when using the service worker, camera access, and authentication flows.
- If Cloudflare Bot Fight Mode or a managed challenge is enabled, exempt `manifest.webmanifest`, `sw.js`, and the app's static assets. Chrome cannot install or update the PWA when a challenge is returned for these files.
- Restrict the administrator interface to authorized accounts and review its system-health findings routinely.

## Security

The application includes authentication, content moderation, audit records, request limiting, reports, and a system-health/security dashboard. These features complement—not replace—secure server configuration, secret management, TLS, database least privilege, and regular dependency updates.

## License

No license has been selected. All rights reserved; do not redistribute without the owner’s permission.

Native Android clients support renewable 90-day sessions; see [Android sessions and deployment](_CODEX/ANDROID_SESSIONS.md).

## Profile photos and Android update release (2026-12-13)

The header profile avatar replaces the authenticated language button on both home and group screens. Profile offers a large photo preview, camera/gallery/removal, name editing, language and the existing account actions. Member photos are shown beside names. A fresh page with exactly one group opens its list; returning home remains on home until the next startup.

Apply `migrations/20261213_profile_photo.sql` once before deploying the new profile/groups routes. PHP GD is required. Private photo files live in `profile-photos/` beside `htdocs/`, created by the PHP worker; deploy only `htdocs/` as the web document root. Reads go through the authenticated API and require ownership or membership in a current shared group. JPEG/PNG/WebP uploads are re-encoded to a maximum 640px JPEG without EXIF data. Replacing or deleting a photo removes its previous file.

See [_CODEX/PROFILE_RELEASE.md](_CODEX/PROFILE_RELEASE.md) for activation, exact files, and QA commands. All tests, screenshots, fixture state, reports and release staging under `_CODEX/` are local tooling and must not be uploaded as a directory. The generated release folder contains only the files explicitly intended for the server.
