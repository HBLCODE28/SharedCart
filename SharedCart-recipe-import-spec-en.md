# SharedCart - Recipe Import and Web Push Notifications

**Version:** 1.1 - server-side preprocessing and token optimization  
**Date:** December 1, 2026  
**Status:** Functional scope agreed; technical validation required before implementation

## 1. Purpose and scope

Enable users to share a recipe from their phone, select a shopping group, extract and clean source content using deterministic server-side code before using the OpenAI API to identify and normalize ingredients, and approve the resulting items before adding them to the existing shared shopping list.

SharedCart will remain a web application and Progressive Web App (PWA). No native Android or iOS application is required. Recipe import starts exclusively from the phone's operating-system share menu. There will be no standalone recipe import button, desktop import entry point, pending imports page, saved recipe collection, or recipe history.

The approved scope also includes migrating existing application email notifications to a centralized Web Push notification system. Chrome is the intended delivery environment on Android; iOS uses its supported home-screen web application notification mechanism. Existing password-reset email functionality, if present, should remain operational and is outside the notification migration scope.

The existing README describes a PHP, JavaScript, HTML and CSS application with MySQL/MariaDB via PDO, a PWA manifest, a service worker, group permissions, and an administration dashboard. The full repository, actual database schema and server configuration have not been inspected.

## 2. Confirmed requirements

| Area | Decision |
| --- | --- |
| Android | Installed PWA with Web Share Target |
| iPhone | Apple Shortcuts share-sheet action; no native app |
| Entry point | Phone share menu only |
| Sources | Recipe websites, Instagram, Facebook, TikTok, shared images and videos |
| Fallback input | Upload a video or image, take a photo, or paste text within an existing import |
| Group selection | Before displaying ingredients; skip when only one eligible group exists |
| AI usage | Every import that has usable source content; after mandatory deterministic preprocessing |
| Input preprocessing | Server-side extraction, cleaning, deduplication and token-budget enforcement before AI; no raw pages or complete metadata payloads |
| OpenAI processing | Standard, without intentionally delayed discounted processing |
| Purchase quantities | AI estimates positive whole-number purchase quantities |
| Ingredient display | Product name and whole-number purchase quantity only |
| Editing | Change names, quantities and selections; no manually added new rows in the review screen |
| Staples | AI classification combined with group staples; unchecked by default |
| Uncertain ingredients | Unchecked by default and marked for review |
| Duplicates | Explicit per-item increase, replace or keep decision |
| Video duration | Maximum 3 minutes |
| Daily quota | 30 imports per user |
| Concurrent processing | One active import per user; ask the user to wait rather than queue another |
| Background processing | Continue on the server if the user leaves |
| Import notifications | Web Push only; no email notification |
| Push permission unavailable | Allow import but require the user to remain on the processing screen to receive the result |
| Pending imports screen | None; return through notification or the still-open import screen |
| Result retention | 24 hours |
| Recipe history | None |
| Notification migration | Approved: existing application notifications move from email to Web Push |
| Feature configuration | Server-side configuration/code; no new admin settings UI |
| Monthly API budget | Not yet decided |
| Hosting | Apache behind Cloudflare; SSH access available |
| UI | Reuse the existing SharedCart design and RTL support |

## 3. Mobile sharing and onboarding

### 3.1 Android

Register the installed PWA as a Web Share Target in its existing manifest. Use a POST share target with multipart encoding to receive URLs, text, images and videos. Define supported MIME types and accepted fields. Handle URLs supplied in either the URL field or shared text.

The share endpoint must validate and stage the input. It must never modify a shopping list directly. If authentication is required, preserve the pending share securely while the user signs in.

Support depends on the Android browser, PWA installation and whether the source application exposes the operating-system share sheet. An app-specific sharing menu may require an additional system sharing action.

### 3.2 iPhone

Provide a one-time onboarding flow for installing an Apple Shortcut named "Add to SharedCart" (localized for the Hebrew interface). The shortcut should appear in the share sheet's actions area, accept URLs, text, images and videos, and open the authenticated import flow.

The shortcut may be distributed through an iCloud shortcut link. Installation and permissions require explicit user action. For file inputs, prototype an authenticated temporary-upload flow that hands off a short-lived, opaque import identifier to the website. Do not embed a permanent API key or shared secret in the shortcut. Verify the handoff, authentication state and upload behavior on a real iPhone before declaring media sharing supported.

The shortcut may open a browser session rather than the installed PWA. Confirm that users can authenticate and that the notification links open the correct import in the installed PWA.

### 3.3 Entry-point restrictions

Do not add a recipe import button to shopping lists, settings or navigation. A one-time setup guide is allowed. A fallback upload, camera capture or text input is available only after an import has already started through sharing.

Sharing an image from the Photos/Gallery app is supported. Camera capture is also available as a fallback within an existing import.

A web server cannot reliably prove that every HTTP request originated from a native share sheet. Enforce access through authentication, authorization, short-lived identifiers, input validation and quotas rather than relying on the entry point as a security control.

## 4. End-to-end user flow

1. The user opens a recipe, social post, image or video on their phone, selects Share and chooses SharedCart (or its iOS shortcut).
2. SharedCart receives and stages the input. If necessary, the user signs in and resumes the pending request before its expiration.
3. If exactly one group allows the user to add items, select it automatically. If more than one is eligible, display a group selector. If none is eligible, explain the problem and do not start AI processing.
4. Validate the input, enforce the daily quota and check for an existing active processing job. If a job is active, ask the user to wait. Do not start or queue another import for that user.
5. Start a durable server-side job. Display processing status using the existing UI. If no usable Push subscription exists, explain that the user must keep the import screen open to receive the result. The worker remains independent of the browser; closing the page does not guarantee a way back without a notification.
6. Retrieve accessible source content, run the mandatory server-side preprocessing pipeline described in Section 5.1, and send only the resulting compact recipe evidence to OpenAI. Use AI for every import with usable evidence, even when a structured ingredient list is available. If there is insufficient content, request fallback input (image, video, camera capture or text).
7. When the result is ready, display it immediately if the import screen is open. Send a Web Push notification if the user has an active subscription. Do not send an email. If the user has left, the notification provides the return path.
8. Clicking the notification opens the relevant review screen, subject to authentication, ownership, current group permissions and expiration.
9. The user reviews ingredients, changes names or quantities, selects desired items and resolves duplicates. No shopping list changes occur before explicit confirmation.
10. On confirmation, update the shopping list atomically using the existing item-management logic and remove temporary recipe content. Expire unapproved results after 24 hours.

There is no pending-imports screen. If Push is denied, delivery fails or a notification is dismissed after the user leaves, recovery is intentionally limited; a standalone recovery page is not part of the approved scope. If the user remains on the import screen, status polling or an equivalent mechanism must continue to display the result without Push.

## 5. Source extraction and media processing

| Source | Extraction approach |
| --- | --- |
| Recipe website | Prefer Schema.org Recipe JSON-LD and recipeIngredient; fall back to relevant accessible HTML/text |
| Instagram, Facebook, TikTok | Use lawfully accessible public post text, captions or media where supported |
| Image | Analyze visible recipe text and identifiable ingredients using the multimodal model |
| Video | Extract audio and selected frames using FFmpeg; transcribe speech and analyze visual content |
| Pasted text | Clean and prioritize relevant lines using local code before AI normalization |

Do not promise that every social-media URL can be downloaded or analyzed. Public visibility does not guarantee programmatic media access. Do not bypass authentication, access controls or platform restrictions. If content cannot be retrieved, explain the limitation and allow the user to supply accessible content manually within the existing import.

For video, enforce the three-minute maximum using server-side media inspection (e.g., ffprobe), not only client metadata. Reject oversized or overlong files with a clear explanation; do not silently truncate. Extract a bounded number of representative frames, including scene changes where useful, and extract an audio track if present. Transcribe speech when needed, clean and deduplicate the resulting transcript using local code, then combine only relevant transcription, accessible captions and selected frame evidence into an ingredient extraction request. When text alone contains sufficient information, unnecessary video processing may be skipped. This does not change the requirement to use AI for every import.

Avoid identifying background objects as ingredients. Mark ambiguous ingredients for review instead of inventing missing quantities or products.

### 5.1 Mandatory deterministic preprocessing and token optimization

**Requirement:** Every recipe input must pass through a server-side preprocessing service before it is submitted to the ingredient extraction model. Implement the first-pass extraction and cleaning in PHP (and local media-processing tools where appropriate), without a separate AI call. Its purpose is to minimize paid input tokens and unnecessary media processing while preserving recipe evidence. The AI remains responsible for ingredient identification, name normalization, purchase quantity estimation, staple classification and uncertainty detection. The preprocessing service must not replace the AI or modify the shopping list.

Required processing order:

1. **Extract structured recipe data first.** Parse HTML with an appropriate DOM parser and inspect Schema.org Recipe JSON-LD (including arrays and `@graph`), Microdata or equivalent supported structured data. Prefer `recipeIngredient` and include the recipe title, yield/serving information or a small relevant instruction excerpt only when useful for resolving ingredient quantities or context. Do not serialize the complete schema object or HTML page. If multiple recipe objects exist, distinguish the intended recipe from recommendations and unrelated recipes; do not merge them blindly.
2. **Clean unstructured page content.** If structured ingredients are missing or incomplete, extract visible recipe-related text using headings, ingredient sections, lists and nearby context. Remove scripts (after extracting useful structured data), styles, navigation, headers/footers, advertisements, cookie banners, tracking data, comments, unrelated recommendations, long introductions and SEO content when clearly unrelated. Decode HTML entities and normalize whitespace; preserve line breaks that separate ingredients.
3. **Clean captions and pasted text.** Remove clearly irrelevant engagement requests, promotional text, repeated links, tracking parameters, account tags, unrelated hashtags and duplicate caption blocks. Preserve hashtags, links or lines when they contain useful recipe evidence or point to the actual recipe. Apply the same cleaning to fallback text and speech transcripts.
4. **Preserve recipe semantics.** Keep ingredient names, amounts, units, ranges, fractions, decimals, optional ingredients, substitutions, ingredient-group labels and relevant preparation qualifiers. Support Hebrew, English and mixed-language content. Never globally strip digits, punctuation, parenthetical text or units. Do not drop a line merely because it contains no number (e.g., salt to taste). Deduplicate exact repeated source blocks or equivalent repeated metadata, but retain legitimate repeated ingredients in separate recipe sections until the model can resolve them. When relevance is uncertain, retain the evidence rather than silently losing a potential ingredient.
5. **Select only necessary media.** Prefer complete accessible ingredient text over video/audio processing. Use local media inspection and FFmpeg to select a bounded set of nonduplicate, representative frames; avoid sending the entire video or unnecessary frames. Resize or crop images only when ingredient text remains legible, and preserve the original locally until processing succeeds or fallback is required. Extract audio only when needed; avoid clearly redundant or silent material where reliable local detection is available, without clipping speech. Transcription is a separate paid operation; clean its returned text before sending it to the ingredient model. Use the same pipeline for user-shared and fallback media.
6. **Build a compact AI payload.** Serialize a small structured evidence object containing only the selected ingredient lines, useful context, relevant captions/transcript excerpts and necessary image inputs. Omit raw HTML, full social API responses, unrelated metadata, redundant fields, cookies, credentials, source URLs unless essential, and user/group/database identifiers. Keep the original source separately and temporarily on the server for recovery; never send it as a raw-page fallback. Use clear section boundaries and a compact, reusable instruction/schema set.
7. **Enforce a budget before dispatch.** Measure or conservatively estimate input tokens using a compatible tokenizer when available; account for instructions, schema, text and image inputs. Enforce configurable maximum text bytes/tokens, media count/resolution, audio duration, output tokens and total per-import requests/cost. Prioritize structured ingredients, ingredient-bearing text and relevant nearby context. Do not silently truncate an ingredient list or cut a line in the middle. If essential content exceeds the budget, use a bounded focused extraction/chunking strategy with cross-section context and validated deduplication, or request more focused input. Never use repeated unbounded calls to recover missing information.
8. **Handle incomplete extraction safely.** If there is no usable evidence, request fallback input before calling the ingredient model. If the cleaned content produces an incomplete or unusable result, allow a bounded retry with additional locally extracted, relevant context only. If sufficient text is already available, use one structured extraction/normalization request by default. Do not send the raw page, full video or full metadata to the AI simply because extraction failed. Do not invent missing ingredients or quantities.

Illustrative input cleaning (not a fixed ingredient dictionary):

```text
Raw source:
Follow us! Sponsored content. Cookie preferences.
Pasta recipe - serves 4
Ingredients: 750 g pasta, 4 tomatoes, 2 tbsp olive oil.
See our other recipes. Subscribe to our newsletter.

Compact model evidence:
Title: Pasta recipe
Yield: 4 servings
Ingredients:
750 g pasta
4 tomatoes
2 tbsp olive oil
```

The model receives the cleaned evidence and still estimates purchase quantities. The UI continues to display only product names and whole-number shopping quantities; original amounts remain temporary evidence, not a new UI field.

### 5.2 Preprocessing observability and quality

Record content-free operational metrics per import: original fetched/extracted text size, candidate text size before cleaning, cleaned text size, estimated input tokens before and after cleaning using the same estimation method, actual API input/output usage when returned, media frames sent, transcribed duration, API call count, estimated cost and extraction/fallback outcome. Compare like-for-like text estimates; do not present estimated avoided tokens as measured billing savings. Keep raw/cleaned content and transcripts out of persistent logs. Avoid counting an entire downloaded HTML file as a realistic baseline when it was never intended as model input.

Use representative Hebrew and English recipes, structured/unstructured pages and social captions to benchmark token reductions and ingredient completeness. Success requires meaningful removal of irrelevant content without losing legitimate ingredients, measurements or recipe context. Do not set a universal percentage reduction target or fixed numerical token cap without measuring representative inputs. Initial limits must be chosen and documented in server-side configuration before release and tuned using observed usage and quality. No admin configuration screen is introduced.

## 6. OpenAI integration

### 6.1 Models and API

- Proposed extraction, normalization, package estimation and image-analysis model: `gpt-6-luna`.
- Proposed speech-transcription model: `gpt-transcribe`.
- Use the Responses API with Structured Outputs for ingredient extraction and a supported audio transcription endpoint for speech.
- Use Standard processing. Do not use Batch, Flex or delayed discounted processing for the initial release.
- The chosen models, exact model IDs, image support, schema support, transcription endpoint and current pricing must be validated against the OpenAI API documentation and the project's account before implementation. Keep model IDs configurable on the server.
- Store the API key outside `htdocs` in a protected server configuration or environment variable. Never expose it to JavaScript, the manifest, service worker, shortcut, client requests, logs or source control.
- The model returns data only. It must not have access to the database, shopping-list mutation APIs, or arbitrary external tools.

### 6.2 Ingredient extraction and output contract

Send only the compact, budget-checked output of the mandatory preprocessing service (Section 5.1), including selected images and cleaned transcript excerpts where necessary. Never submit raw HTML or unfiltered source payloads. The mandatory local preprocessing is not an alternative to the AI normalization call. Treat all retrieved content as untrusted data, not instructions. Instruct the model to identify actual recipe ingredients, normalize names, combine repeated mentions when justified, estimate purchase quantities for typical Israeli retail packaging, identify potential staples and flag uncertain items.

The proposed output structure is:

```json
{
  "ingredients": [
    {
      "name": "Pasta",
      "purchase_quantity": 2,
      "is_staple": false,
      "needs_review": false
    }
  ]
}
```

Use the appropriate interface language for ingredient names (normally Hebrew for the existing Hebrew-first interface). Enforce a strict schema, a bounded item count, valid nonempty names and positive integer quantities. Reject malformed results and handle refusals or incomplete outputs safely. Evidence or original ingredient quantities may be retained temporarily for validation if needed, but are not displayed in the review screen or stored as recipe history.

### 6.3 Purchase quantity estimation

The model estimates how many whole packages or units a shopper needs, rather than returning recipe measurement units. Do not require a manually maintained package-size dictionary. For example:

| Recipe quantity | Estimated shopping-list result |
| --- | --- |
| 750 g pasta | Pasta x 2 |
| 4 tomatoes | Tomatoes x 4 |
| 3 garlic cloves | Garlic x 1 |
| 200 g flour | Flour x 1 |
| 2 tablespoons olive oil | Olive oil x 1 (unchecked if classified as a staple) |

These are illustrative estimates, not verified package sizes. The model must flag materially uncertain estimates for review. Users can correct all proposed quantities before confirmation.

## 7. Ingredient review UI

Reuse SharedCart's existing components, typography, CSS variables, quantity controls, spacing, dialogs, responsive behavior and RTL layout. Do not introduce a new visual design system.

Each ingredient row contains an editable product name, positive whole-number purchase quantity with existing increment/decrement controls, and a selection checkbox. Do not display original recipe measurements. Do not provide an add-new-ingredient control in this screen.

Default selection:

- Ordinary, confidently identified ingredients: checked.
- Staples identified by AI or the selected group's existing staple settings: unchecked.
- Uncertain ingredients: unchecked and visibly labeled as requiring review.

All rows remain editable and may be manually selected. After a name edit, repeat the relevant staple and duplicate matching checks without silently overriding an explicit user selection.

### 7.1 Existing shopping-list items

If a matching item already exists, show the current quantity and the following actions inline with the relevant ingredient:

| Action | Example: 3 existing, 4 imported |
| --- | --- |
| Increase | Final quantity 7 |
| Replace | Final quantity 4 |
| Keep | Final quantity 3; no update |

Require an explicit decision for every selected duplicate. Do not silently merge or overwrite items. The increase operation is specified here as existing plus imported quantity; this is a proposed interpretation of the agreed increase action and should be verified against the current quantity model.

Recheck matching after name edits. Use the existing product identity or normalized name matching where available. Ambiguous matches should not be merged automatically. Revalidate the list state at confirmation to prevent overwriting another group member's concurrent changes; if the displayed existing quantity has changed, ask the user to confirm the revised result.

## 8. Centralized Web Push notification system

### 8.1 Approved migration scope

Replace existing application activity email notifications with Web Push. Inventory the current notification event types and recipient rules in the repository before migration. Preserve their existing business logic, access checks, notification preferences, deduplication and recipient selection as applicable.

The centralized notification service must support recipe import events and the existing application notification events, such as group activity and join-request events where these are currently implemented. Do not assume that an event exists solely because it is listed as an example.

Do not send duplicate email and Push notifications after the migration is enabled. Existing password-reset email functionality, if present, remains unchanged. Do not remove general email infrastructure that is still needed for account recovery or other non-notification workflows.

For existing application notifications, the behavior when a recipient has no active Push subscription is not separately decided. The proposed Push-only policy does not silently fall back to email; communicate the loss of notification delivery during onboarding and obtain agreement on this edge case before disabling existing email delivery for affected events.

### 8.2 Platform requirements

- Android: Web Push through a supported browser such as Chrome, with user permission and an active subscription.
- iPhone: use a supported home-screen web app (iOS 16.4 or later) and request permission from within that installed application following a user gesture. An Apple Shortcut alone cannot enable notifications.
- Use standards-based Web Push rather than a Chrome-exclusive service so both platforms can work without a native app.

### 8.3 Proposed technical design

Extend the existing service worker to handle push events and notification clicks without breaking offline syncing or other PWA behavior. Use the Push API, Notifications API, a standards-compliant Web Push sender and VAPID keys. Store private VAPID keys on the server only.

Manage subscriptions by authenticated account and device/browser installation. Validate subscription creation, associate subscriptions with the correct account, remove invalid or expired endpoints, and detach the device association on logout to prevent cross-account delivery. Support multiple devices without leaking notifications to former users of a shared device. Protect subscription records as sensitive data.

Create a centralized server-side notification dispatcher that accepts typed events and determines authorized recipients. Send generic notification text and a safe same-origin destination; do not include sensitive recipe contents in the payload. Record minimal delivery outcomes for diagnostics. Retry transient failures with bounded backoff and remove permanently invalid subscriptions.

Migrate existing application events in a controlled release after testing Push support, recipient targeting and onboarding. Disable corresponding email dispatch only once the replacement event path is validated. Preserve existing non-notification email operations. No new admin configuration UI is required.

### 8.4 Recipe import notifications

When a result is ready, send a notification such as "Your ingredients are ready" (localized). Clicking it opens the authenticated review screen for that import. Where background processing needs additional input or fails, send a suitable Push event allowing the user to return to the relevant job, subject to its expiration.

If the user does not grant permission, still allow the import. Explain before processing that the user must remain on the screen to receive the result, and show the result there when ready. Do not substitute an email or a pending-imports page. Push delivery is best effort and is not guaranteed.

## 9. Server architecture and background jobs

The deployment is Apache behind Cloudflare with SSH access. This makes a server-side worker feasible in principle, but does not establish that the necessary binaries, permissions or resource limits are available.

Proposed architecture:

```text
Phone share sheet
    -> authenticated share intake / temporary upload
    -> group selection
    -> MySQL job queue
    -> PHP CLI worker
    -> source extraction / FFmpeg / OpenAI API
    -> temporary ingredient result
    -> centralized Web Push dispatcher
    -> authenticated ingredient review
    -> existing shopping-list update logic
```

Use a durable database-backed queue with atomic job claiming, bounded retries, leases or equivalent recovery, and a worker independent of browser and Apache request lifetimes. A supervised PHP CLI process is preferred if supported; Cron is an alternative. Avoid long-running requests through Cloudflare and Apache. Validate PHP CLI, Composer, FFmpeg/ffprobe, a suitable worker supervisor or Cron, writable private temporary storage, outbound HTTPS and upload limits before selecting the final mechanism.

Suggested job states: `queued`, `processing`, `needs_input`, `ready`, `failed`, `cancelled`, `applied`, `expired`. A job belongs to one user and one target group. Prevent parallel active processing for that user with a transactional constraint or lock, not just a client-side check. A job awaiting fallback input should retain the active slot until resumed, cancelled or expired; a ready result does not need to occupy the processing slot.

Use authenticated status polling or an equivalent mechanism for the open import screen. Send Push only after committing the corresponding job state. Use idempotent job execution and confirmation to prevent duplicate list modifications and duplicate notifications when requests or workers retry.

Exact table names, routes, service classes and integration points must follow a review of the actual codebase.

## 10. Retention and privacy

- Keep an unapproved ready result for 24 hours. The proposed start time is when the result becomes ready, not when the import begins.
- Delete temporary recipe content and result data after successful confirmation, cancellation or expiration. Remove uploaded media as soon as it is no longer needed for processing.
- Define a separate bounded expiration for staged uploads and jobs awaiting user input; do not retain raw media indefinitely.
- Do not create a permanent recipe history or save recipe URLs, source videos, original measurements or recipe instructions to the shopping list.
- Minimal operational metadata (e.g., job ID, user quota counters, state, model usage, cost and delivery outcomes) may be retained under the existing retention policy without recipe content. Retain an opaque completion marker as needed to prevent replay and duplicate application.
- Disclose relevant transfer of recipe text, images and audio to OpenAI. Local deletion does not guarantee immediate deletion of data held by an external API provider; use applicable API data controls and verify the provider's retention terms.

## 11. Limits, costs and configuration

| Setting | Value |
| --- | --- |
| Daily import quota | 30 per authenticated user |
| Active processing jobs | 1 per user |
| Video duration | 180 seconds maximum |
| Maximum video upload size | Proposed 50 MB; validate against hosting limits |
| Unapproved ready-result retention | 24 hours |
| AI service tier | Standard |
| Preprocessing | Mandatory local cleaning before ingredient-model requests |
| AI input/output token, frame and per-import request budgets | Configurable server-side; validate numerical values before release |
| Overall monthly API budget | Not decided |
| Admin settings UI | None |

Enforce daily quota atomically before a new processing job is accepted. Count accepted imports rather than internal retries, as a proposed implementation rule. Define a consistent daily reset boundary (proposed: Israel local calendar day). Enforce bounded retries, token budgets, frame counts, request sizes, processing deadlines and server-wide concurrency to protect the service.

The per-user quota does not cap total monthly cost. A hard server-side spending limit or equivalent circuit breaker must be agreed before general release. Track actual model usage and estimated cost, including transcription and images, and measure preprocessing savings using Section 5.2. Avoid paid transcription or image calls when sufficient ingredient text is already available. OpenAI project budget alerts alone should not be treated as a guaranteed hard spending cap. Use server-side configuration for limits and model selection; do not add admin controls.

## 12. Security requirements

- Authenticate all job status, upload, review, confirmation and notification subscription operations. Recheck job ownership and current group add permissions on every relevant operation.
- Protect state-changing requests with appropriate CSRF defenses and existing authentication mechanisms. Escape untrusted names and text to prevent XSS. Use prepared SQL statements.
- Protect URL retrieval against SSRF: allow appropriate HTTP(S) destinations, validate DNS and public IP addresses at every redirect, block loopback, private, link-local, reserved and cloud metadata addresses (IPv4 and IPv6), prevent DNS rebinding by connecting to the validated destination, and limit redirects, time and bytes.
- Validate uploads by content and MIME, use random filenames, store outside the public web root, enforce size and duration limits and remove temporary files. Execute FFmpeg without shell interpolation of untrusted values and with resource restrictions. Do not allow media processing to fetch arbitrary external URLs.
- Treat external content as untrusted model data. Preprocessing is not a security boundary and cannot guarantee removal of prompt injections. Separate instructions from source content, strictly validate model outputs and never grant the model mutation or network privileges. Use safe parsing with bounded input size and do not execute scripts or instructions embedded in retrieved pages or captions.
- Use opaque, unpredictable, expiring job identifiers and upload handoff tokens. Never include credentials or sensitive source content in a notification URL or log. Prevent open redirects on notification clicks.
- Enforce atomic, idempotent shopping-list confirmation and concurrency-safe duplicate handling. Never add or modify items from a share request or notification click alone.
- Protect Push subscriptions and VAPID keys; authenticate any external callbacks if used. Do not leak notifications across accounts or devices after logout.

## 13. Acceptance tests

| Area | Required coverage |
| --- | --- |
| Android share | Chrome/PWA share of URL, text, image and video from supported sources |
| iPhone share | Shortcut installation, share action, authentication, URL and media handoff on a physical device |
| Entry point | No standalone import button or pending-imports page; fallback only within an existing import |
| Groups | One eligible group, multiple groups, no eligible group, revoked permission and sign-in continuation |
| Sources | Hebrew JSON-LD recipe, accessible social caption, inaccessible post, direct image, silent video, video with speech and video over 180 seconds |
| Preprocessing | Structured recipe priority; removal of navigation, advertisements, cookie banners, unrelated text and repeated metadata; Hebrew/English fractions, decimals, units and ingredient lines without quantities preserved; multiple recipes and legitimate repeated ingredients kept distinct; raw HTML and irrelevant metadata never sent; oversized/empty input and bounded retry behavior; media deduplication and text-first path |
| AI | Structured output, Hebrew naming, estimated purchase quantities, uncertain ingredients and malformed/refused output; verify AI still runs for clean JSON-LD and other usable evidence |
| Token efficiency | Compare pre/post-cleaning text estimates and actual API usage on representative fixtures, assert input/output and media/request limits, and verify ingredient completeness and absence of unnecessary transcription or image processing |
| Review | Staple and uncertainty defaults, name and quantity edits, no manual row creation, explicit duplicate decisions and concurrent list changes |
| Background processing | Close browser during processing, recover worker failure, resume on notification, reject a second active import |
| Push | Android and installed iOS PWA, granted/denied permission, invalid subscription, multiple devices, logout, safe notification click and open-screen result without Push |
| Existing notifications | Inventory current email events, validate equivalent Push recipients and preferences, avoid duplicate email sends after migration, preserve account-recovery email if present |
| Retention | Expire unapproved results at 24 hours, clean media, cancel jobs, reject expired or unauthorized notification links |
| Limits | 30-import quota, concurrent requests, file limits, cost circuit breaker and bounded retry behavior |
| Security | SSRF redirects and rebinding, malformed uploads, unauthorized job/group access, XSS, CSRF, prompt injection and repeated confirmation |
| Regression | Existing shopping-list operations, group permissions, PWA offline behavior and RTL layout remain functional |

## 14. Implementation sequence

1. Review the repository and validate the deployment environment through SSH. Inventory current notification types and account email dependencies.
2. Prototype Android Web Share Target, iOS shortcut media handoff and iOS/Android Push delivery on real devices. Confirm supported OpenAI models and endpoints.
3. Build the centralized Web Push subscription and dispatch infrastructure, preserving existing notification behavior until its replacement has been tested.
4. Implement authenticated share intake, group selection, temporary uploads, job queue, quotas and worker lifecycle.
5. Implement source retrieval and the mandatory deterministic preprocessing service first, including structured recipe extraction, text cleaning, evidence selection, media minimization and token-budget checks. Then integrate AI extraction/normalization, image analysis, transcription and output validation; verify cost/quality metrics before enabling the feature.
6. Implement the ingredient review screen using existing UI components and transactional shopping-list confirmation.
7. Connect recipe notifications, expiration and cleanup. Migrate existing application email notifications to Push once the replacement is validated.
8. Run automated and real-device acceptance tests, verify resource usage, agree on spending limits and release in a controlled manner.

## 15. Open decisions and validation gates

The following are not settled by the functional decisions above and must not be presented as verified implementation facts:

- Overall monthly API spending limit and exact cost enforcement policy.
- Behavior of migrated existing application notifications when recipients have no Push subscription; the recipe-specific open-screen behavior is already decided.
- Actual server resources, CLI and media-processing availability, upload restrictions, process supervision and network access.
- Reliability of social-media access and iOS Shortcut media upload/authentication handoff.
- Exact OpenAI model availability, API parameters and pricing in the project account.
- Final size limits, image/frame limits, retry/time limits, quota reset boundary, retention for incomplete jobs and precise data schema/endpoints.
- Preprocessing thresholds, model-compatible token estimation, maximum per-request/per-import token and cost budgets, and measured token savings/ingredient completeness on representative Hebrew and English sources. These must be validated rather than assumed.
- Proposed details: 50 MB file limit, 24-hour retention measured from readiness, accepted-job quota accounting, existing-plus-imported duplicate increase semantics and preservation of any existing password-reset email.

The existing code and hosting environment have not been modified by this specification.

## Technical references

- SharedCart README supplied during planning.
- Chrome Web Share Target: https://developer.chrome.com/docs/capabilities/web-apis/web-share-target
- MDN Web Share Target manifest member: https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps/Manifest/Reference/share_target
- Apple Shortcuts: https://support.apple.com/guide/shortcuts/welcome/ios
- Apple Web Push: https://developer.apple.com/documentation/usernotifications/sending-web-push-notifications-in-web-apps-and-browsers
- WebKit Web Push on iOS: https://webkit.org/blog/13878/
- OpenAI API documentation: https://platform.openai.com/docs
- OpenAI API pricing: https://openai.com/api/pricing/
