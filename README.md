# SharedCart

**Shared shopping lists for households, flatmates, and teams.**

SharedCart is a mobile-friendly Progressive Web App (PHP + vanilla JavaScript + MySQL/MariaDB) for keeping group shopping lists synchronized in real time. Create a group, invite members with a link or QR code, add items or import ingredients from recipes, and stay updated as items are picked up.

## Features

- **Group lists & templates:** Start from an empty list or quick-start templates (household, weekly shopping, Friday meal).
- **Easy invitations & access control:** Share an invite link or QR code, with optional manager approval and expiring join requests.
- **Smart items & staples:** Add items with quantities, optional photos, autocomplete suggestions, and staple items with configurable day/week repeat schedules. Convert items between regular and staple states while preserving notes and comments.
- **Kitchen photo & AI recipe import:** Capture or upload a kitchen photo, or import ingredients from a recipe link/text with per-request cost caps, daily quotas, and a shared monthly budget guard.
- **Profile & member avatars:** Upload or capture profile photos (re-encoded server-side without EXIF metadata) shown in the header and beside group members.
- **Notifications:** Optional Web Push browser notifications and Firebase Cloud Messaging (FCM) support for native mobile clients. Item-taken, recipe-ready and join-expiry messages use the recipient’s preferred language across all 11 supported languages. Deploy `htdocs/api/push_messages.php` together with `htdocs/api/push_helper.php`; message copy is tested with `php bin/test-push-messages.php`.
- **PWA & offline resilience:** Installable Progressive Web App with service worker caching, offline action queuing, and retry controls.
- **Multilingual LTR/RTL UI:** Supports 11 languages with automatic layout direction switching.
- **Admin & diagnostics dashboard:** Manage users, groups, moderation reports, audit logs, and system health from `admin.html`.

## How It Works

1. Create a shopping group (empty or from a template).
2. Share the group invite link or QR code with household members or teammates.
3. Add items, quantities, staples, or recipe ingredients — activity and notifications keep everyone aligned.
4. Mark items as bought so the whole group always sees what is still needed.

## Tech Stack

| Layer | Technology |
| --- | --- |
| Backend | PHP 8+ (PDO, GD) |
| Database | MySQL / MariaDB |
| Frontend | Vanilla JavaScript, HTML5, CSS3, PWA (Service Worker + Manifest) |
| Notifications | Web Push (`minishlink/web-push`), FCM (optional) |
| Icons | [Tabler Icons](https://tabler.io/icons) (MIT License) |
| Automated checks | PHP/Node unit scripts, Playwright & axe-core |

## Project Structure

```text
.
├── htdocs/              # Public web root (deploy this directory)
│   ├── api/             # API router, helpers, and feature route handlers
│   ├── index.html       # Main shared-list web app
│   ├── admin.html       # Administrator & diagnostics dashboard
│   ├── about.html       # Multilingual about page
│   └── sw.js            # Progressive Web App service worker
├── bin/                 # Background workers, diagnostics, and test scripts
├── migrations/          # Incremental SQL schema migrations
└── docs/                # Specifications and deployment notes
```

## Local Setup

### Prerequisites

- PHP 8+ with `pdo_mysql` and `gd` extensions
- MySQL 8+ or MariaDB 10.5+
- Composer (optional, for Web Push notifications)
- Node.js & npm (optional, for automated UI/E2E checks)

### Configuration

1. Create a MySQL/MariaDB database and apply the base schema and incremental SQL files in [`migrations/`](migrations/).
2. Create your private server configuration file outside the public web root (never commit it to Git) with your database credentials and optional mail, OpenAI, VAPID, and FCM settings.
3. Point your PHP-capable web server's document root to `htdocs/`.
4. Open the application in a browser and register an account.

### Optional: AI Recipe Import

Configure the following constants only in your private server `config.php` (never in client code or Git):

```php
const OPENAI_API_KEY = 'your-secret-key';
const OPENAI_RECIPE_MODEL = 'your-model-id';
const OPENAI_TRANSCRIPTION_MODEL = 'your-transcription-model';
const RECIPE_IMPORT_MODEL_RATES_USD = [
    'your-model-id' => [
        'input' => 0.10,
        'cached_input' => 0.01,
        'output' => 0.50,
    ],
];
const RECIPE_IMPORT_MONTHLY_BUDGET_USD = 15.00;
const RECIPE_IMPORT_MAX_COST_USD = 0.03;
const RECIPE_IMPORT_DAILY_QUOTA = 4;
```

You can verify OpenAI connectivity and inspect sanitized worker diagnostics on the server without exposing recipe content or keys:

```bash
php bin/recipe-import-worker.php --health-check
php bin/recipe-import-qa.php --with-openai
```

### Optional: Web Push Notifications

Install the server-side Web Push library in the project root:

```bash
composer require minishlink/web-push
```

Generate a VAPID key pair once and store it only in your private server `config.php`:

```bash
php -r "require 'vendor/autoload.php'; print_r(\Minishlink\WebPush\VAPID::createVapidKeys());"
```

```php
const VAPID_SUBJECT = 'mailto:admin@example.com';
const VAPID_PUBLIC_KEY = 'generated-public-key';
const VAPID_PRIVATE_KEY = 'generated-private-key';
```

## Deployment Notes

- Publish **only** `htdocs/` as the public web root. Keep configuration files, credentials, `vendor/`, `profile-photos/`, uploads, and logs outside the web root and out of Git.
- Always serve over **HTTPS** in production (required for the PWA service worker, camera access, and Web Push).
- If using Cloudflare Bot Fight Mode or managed challenges, exempt `manifest.webmanifest`, `sw.js`, and static app assets so PWA installation and updates work reliably.
- Restrict `admin.html` and admin API routes to authorized administrator accounts.

## Security

SharedCart includes session authentication, content moderation, audit logging, rate limiting, and an admin security/health dashboard. Pair these with least-privilege database accounts, TLS, strict file permissions, and regular dependency updates.

## Third-Party Assets

- Interface icons are provided by [Tabler Icons](https://tabler.io/icons) under the MIT License.

## License

No license has been selected yet. All rights reserved — do not redistribute this project without the owner's permission.
