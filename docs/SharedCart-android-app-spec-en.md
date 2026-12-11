# SharedCart Native Android App Specification

## 1. Product boundary

Build a standalone native Android client for SharedCart. It connects to the production SharedCart API and therefore shares the same accounts, groups, lists, activity, and notifications as the web app.

- Android application ID: `com.h1la.sharedcart`.
- Implementation: Kotlin, Jetpack Compose, Material 3, Navigation Compose, Hilt, Retrofit/OkHttp, Kotlinx Serialization, Room, WorkManager, and DataStore.
- It is a native application only. Do not use WebView, Trusted Web Activity, or browser-hosted application screens.
- First-run language is English. Users can change language in onboarding and Profile; the preference is synchronized with the API's `preferred_language` when signed in.
- The app provides every ordinary user-facing SharedCart feature described below. It deliberately has no company-information page or privileged-management-console UI.
- Initial builds call `https://sharedcart.h1la.com/api/`. Use dedicated disposable test accounts; never use a real user's credentials for development or QA.

The Android project is a separate repository, `SharedCartAndroid`. This document is the contract between that project and the existing PHP application at `/mnt/VMSHARE/projects/MyOwnProjects/SharedCart`.

## 2. Platform, distribution, and build requirements

- `minSdk = 26`, `compileSdk = 35`, and `targetSdk = 35`.
- Build both a debuggable/sideloadable APK and a Play release AAB from the same source tree.
- Release builds are signed outside Git. Keystores, passwords, signing properties, `google-services.json`, Firebase service-account files, integrity tokens, QA tokens, and other credentials must never be committed.
- Use product flavors or build types to distinguish debug/internal from Play production. The production build uses Play Integrity; debug/internal builds use the rotating server verification secret described in section 8.
- Enable R8 for release builds and keep only classes required by libraries used at runtime.
- Use Android Keystore-backed encrypted storage for the JWT. Do not log it, add it to crash reports, or store it in backups.

## 3. Language and bidirectional-layout requirements

Support exactly these eleven UI languages:

| Code | Language | Direction |
| --- | --- | --- |
| `en` | English | LTR |
| `he` | Hebrew | RTL |
| `zh` | Chinese | LTR |
| `hi` | Hindi | LTR |
| `es` | Spanish | LTR |
| `fr` | French | LTR |
| `ar` | Arabic | RTL |
| `bn` | Bengali | LTR |
| `pt` | Portuguese | LTR |
| `ru` | Russian | LTR |
| `ur` | Urdu | RTL |

Use Android per-app locales and apply `LocalLayoutDirection` throughout Compose. RTL means more than translated text: navigation affordances, start/end alignment, icons with directional meaning, dialogs, menus, list rows, text fields, and QR/invite controls all mirror appropriately. Do not hard-code left/right where start/end is required. Bundle Heebo weights 400, 500, 600, and 700 for Hebrew/Latin parity, with appropriate system fallbacks for CJK, Indic, Arabic, and Urdu scripts.

Generate Android string resources from the existing `htdocs/i18n/{he,en,zh,hi,es,fr,ar,bn,pt,ru,ur}.js` keys, with an auditable helper script in the Android repository. Native-only strings are translated for all eleven languages. Do not add strings for the excluded pages.

## 4. Visual system

Match the existing web experience rather than an arbitrary Android redesign:

- Primary `#2878A8`; dark primary `#1B4965`; light primary `#CAE9FF`; teal `#267E8F`.
- Background `#BEE9E8` with the web app's soft white/sky gradient treatment.
- Surfaces are white or translucent white (`rgba(255,255,255,0.9)`) with a subtle `rgba(27,73,101,0.15)` border.
- Primary text `#0F172A`, secondary text `#475569`, danger `#EF4444`.
- Cards use 20dp corners; pill controls, chips, and inputs use 50dp corners.
- Derive the adaptive launcher icon from the existing icon assets on a `#BEE9E8` background. Convert the existing Tabler icon set to Android Vector Drawables; preserve their semantic meaning and accessible labels.

## 5. Client architecture and session contract

- Retrofit calls `https://sharedcart.h1la.com/api/` over HTTPS. An OkHttp interceptor adds `Authorization: Bearer <jwt>` when a valid JWT exists.
- Repositories are the only layer that accesses network and Room. View models expose screen state; composables do not perform I/O.
- Cache groups, active/completed list items, members, activity, notifications, and profile data in Room for useful offline display.
- On a `401` or local JWT expiry, clear authenticated in-memory state and encrypted token storage, retain only non-sensitive pending-action diagnostics, and route to sign-in with a clear “session expired” notice. The user must sign in again. Do not implement refresh tokens or silent token renewal.
- Use server response fields and server timestamps as authoritative. Device time must not decide conflicts.

## 6. Required user features

### Authentication and onboarding

Provide language selection, login by username or email and password, registration, password-reset request, six-digit code verification, and password replacement. The signed-in response for Android includes a JWT as specified in section 8. Show a native first-run welcome/auth screen with the SharedCart identity, benefits, and language switcher.

### Groups and invitations

Show the user's groups with item/count/status information and pull-to-refresh. Create groups from a blank form or quick templates (household, weekly shopping, Friday meal). Join through pasted invite links, Android App Links, or CameraX + ML Kit QR scanning. Show pending-approval state and invite-expiry messages.

For group creators/managers, provide rename, member limit, group email-notification setting, pending-join approval/rejection, manager grant/revoke, and member removal. Show members, generate invite links, share them with the native Android share sheet, and generate QR codes with ZXing.

### Shopping lists and offline work

For the active group, provide active and completed items; add, edit, delete, bought/unbought, comments, image viewing, product suggestions, and staple recurrence. The add-item surface accepts name, quantity 1–999, optional camera/gallery photo, and configurable day/week return timing.

Use a durable Room action queue plus WorkManager. Queue add, toggle, edit, and delete operations while offline and visibly identify pending synchronization. Retry automatically when connectivity returns and provide an explicit manual retry.

Conflict algorithm:

1. Send queued work in original order per affected entity where possible.
2. If the server rejects an action because data changed, was deleted, access changed, or validation fails, do not overwrite server data.
3. Stop that failed action and dependent actions for that entity; mark them `needs_resolution` with the server error and local intent.
4. Refresh the affected server resource, preserve server truth in the local cache, and show a persistent retry/resolution notice.
5. The user may discard the failed local intent or explicitly retry/reapply it against the refreshed state. Never loop indefinitely or silently drop the failure.

### Kitchen and recipe import

Allow CameraX capture or gallery selection for the kitchen-to-list workflow through `/api/kitchen`. Implement recipe import through `/api/recipe-imports` for URLs, pasted text, images, and video: start/import, poll status, display extracted ingredients, translate them, choose items, and add them to a group.

Register `ACTION_SEND` and `ACTION_SEND_MULTIPLE` intent filters for text, URLs, images, and supported videos. Content shared from Chrome, YouTube, Instagram, Gallery, WhatsApp, and similar applications opens a native choice flow that can start recipe import or handle the shared content appropriately.

### Activity, notifications, profile, and reporting

Show chronological group activity from `/api/activity`; notification bell, unread badge, list, and mark-read from `/api/notifications`; profile editing and password change through `/api/profile`; language and push controls; logout; and the existing content-report flow through `/api/reports`.

Request `POST_NOTIFICATIONS` only with clear user context on Android 13+. If notifications are blocked, explain the state and deep-link to Android system notification settings. Logging out or disabling native push unregisters the FCM token before the local JWT is cleared where practical.

## 7. Deep links and push behavior

Handle verified `https://sharedcart.h1la.com/` App Links, especially invitation URLs, and route authenticated users directly to the appropriate native flow. If authentication is required, retain the sanitized destination and resume it after sign-in. Validate host/path/parameters before navigation; do not execute arbitrary URLs.

FCM data payloads include a stable notification ID plus a restricted deep-link target (for example, group ID and item/notification ID). Tapping a notification opens the matching app route and refreshes relevant data. Foreground notifications update in-app state without duplicating alerts unnecessarily. No notification payload may contain a JWT, password, private recipe content, or other sensitive data.

## 8. Backward-compatible PHP API requirements

All changes occur under `htdocs/api/` and must preserve existing browser behavior. Existing cookie authentication, cookie-setting responses, Cloudflare Turnstile verification, browser Web Push, and current JSON contracts remain unchanged unless an Android client explicitly opts in.

### Android authentication responses and verification

- For `/api/auth/login` and `/api/auth/register`, an explicitly identified Android request (`client: "android"` JSON field or `X-Client-Platform: android`) receives the normal response plus `token`, containing a server-issued JWT accepted by the existing Bearer authorization path.
- Browser requests retain their current cookie and Turnstile behavior. Do not bypass or weaken Turnstile for browser traffic.
- Android login, registration, and password-reset initiation accept a production Google Play Integrity token. The backend verifies it server-to-server with the Google API, validates package name `com.h1la.sharedcart`, the appropriate app-recognition/licensing/verdict policy, request binding where available, and replay protection. Reject unverifiable, malformed, replayed, or policy-failing tokens and log a security event without logging the token.
- Debug/internal requests use a rotating verification secret supplied by an untracked Gradle property (for example `SHAREDCART_INTERNAL_VERIFICATION_SECRET`) and sent only over HTTPS. The server compares it against protected configuration in `secret/config.php`, rate-limits and security-logs it, accepts only allowed non-production build identifiers, and supports rotation with overlap only when configured. It is never hard-coded, committed, shown in UI, or included in APK source/resources.
- Do not expose a general “mobile bypass.” Keep existing rate limits, login lockouts, CSRF/cookie rules where applicable, security logging, and response-shape compatibility.

### FCM token APIs and sender

Add authenticated, Android-specific endpoints without changing the existing browser subscription endpoint:

- `POST /api/push/fcm/register`: validate token/device ID/platform, then upsert the current user's token.
- `POST /api/push/fcm/unregister`: remove only the supplied current-user token/device association; it is idempotent.

Provide a paste-safe migration named `migrations/migration-fcm-tokens.sql`. It creates an `fcm_tokens` table with a primary key, `user_id`, `token`, `device_id`, `platform`, `created_at`, `updated_at`, appropriate uniqueness/indexes, a user foreign key compatible with the existing schema, and no secrets.

Extend `push_helper.php` so each event that currently calls `sendBrowserPush()` also attempts FCM HTTP v1 delivery to eligible Android tokens. Reuse the existing localized payload formatter for all eleven languages. Use service-account credentials only from protected `secret/config.php` or an equivalent non-versioned server secret; cache OAuth access tokens safely, use timeouts, remove permanently invalid FCM tokens, and log sanitized delivery failures. A failed FCM attempt must not prevent browser push, normal API response, in-app notification, or email behavior.

### App Links publishing template

Provide a non-secret template for `htdocs/.well-known/assetlinks.json` containing package name `com.h1la.sharedcart` and a placeholder for the release signing SHA-256 fingerprint. The deployed file must contain the real release fingerprint and be served as `application/json`, without redirects, at `https://sharedcart.h1la.com/.well-known/assetlinks.json`.

### Cloudflare/WAF policy

Cloudflare/WAF must allow legitimate native HTTPS traffic to `/api/*`, including authorization headers, Android auth verification fields, multipart uploads, and normal API JSON. It must not globally skip WAF, bot protection, rate limits, cookie protection, or Turnstile for browser sessions. Scope any rule as narrowly as possible to validated native API characteristics and monitor it; the Android verification endpoints remain rate-limited and server-verified.

## 9. Owner-run Firebase and Play setup checklist

The owner performs these console actions for a new Firebase project named **SharedCart**:

1. Create the Firebase project **SharedCart** and add Android app `com.h1la.sharedcart`.
2. Enable Firebase Cloud Messaging and download the Android configuration only to a secure local build environment. Treat `google-services.json` as untracked; provide an ignored template/instructions rather than committing the file.
3. Configure Play Integrity for the package in Google Play Console and link/configure it with the production backend's verification credentials. Define production integrity verdict policy and test it with an internal Play track.
4. Create a least-privilege service account usable by the server for FCM HTTP v1; keep its non-versioned credential material solely in protected server configuration. Do not commit it to SharedCart or SharedCartAndroid.
5. Generate the release signing key through the approved signing workflow. Supply its SHA-256 certificate fingerprint securely to the deployment owner; substitute it into the deployed `assetlinks.json` template and verify Android App Links.
6. Record non-secret Firebase project identifiers/configuration in the secure deployment runbook. Rotate/revoke any credential that is exposed accidentally.

## 10. Implementation milestones

1. Audit current web API routes, schema, auth helper, push helper, i18n, and client behavior; write contract tests for existing browser responses before backend changes.
2. Add and test backend Android JWT opt-in, Android verification, FCM migration/endpoints/sender, and App Links template. Prove browser cookie and Turnstile flows still pass.
3. Create the Android foundation: Compose theme, navigation, locale system, secure JWT handling, Retrofit client, API models, and native authentication.
4. Implement groups, invitations/QR, shopping-list CRUD, comments, staples, Room cache, and offline queue/recovery.
5. Implement kitchen capture, recipe import/share intents, activity, members, group management, profile, reporting, FCM, and App Links.
6. Produce debug APK and signed Play-ready AAB configuration, then execute acceptance checks.

## 11. Acceptance checks

- A native Android build interoperates with the production API using dedicated disposable accounts: web and Android see the same groups, item changes, members, activity, and notifications.
- Browser login, registration, password reset, cookie sessions, and Turnstile remain functional and unchanged; Android-only additions are opt-in and Bearer authenticated.
- JWT expiration requires sign-in again, with no refresh-token request or silent reauthentication.
- Offline additions, toggles, edits, and deletions survive process restart; reconnect synchronizes them. A server conflict stops the failed queued work, refreshes server truth, and displays a retry/resolution notice.
- FCM registration/unregistration works, an event sends a localized FCM HTTP v1 notification, and a tap deep-links into the correct group/content.
- Verified App Links open invitation URLs in the installed release app; the browser fallback remains usable when the app is absent.
- Every screen is usable in all eleven languages at phone and tablet sizes. Hebrew, Arabic, and Urdu receive complete RTL layout behavior; no clipped, overlapping, or left/right-assumption controls remain.
- Share intents accept text/links, images, and supported video and route into the native recipe-import flow.
- Debug/internal APK and Play-ready AAB build successfully without any secret, Firebase credential, keystore, `google-services.json`, or QA token tracked by Git.
- There is no native UI for the intentionally excluded company-information page or privileged management console.
