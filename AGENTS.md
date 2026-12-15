# SharedCart Agent Instructions

Inherits `/mnt/VMSHARE/_CODEX_SHARED/docs/AGENTS_BASE.md` and `/mnt/VMSHARE/projects/MyOwnProjects/AGENTS.md`.

## Live Site Troubleshooting — Always Request the Right Admin Report First

When the user reports a bug, 500 error, email/SMTP failure, login/Turnstile issue, moderation issue, or recipe-import/AI failure on the live site (`sharedcart.h1la.com`), **immediately tell the user which exact report from the Admin Console to send** before guessing:

- **General errors, HTTP 500, login/password reset, SMTP/email, database, or security issues**:
  Ask for **Admin Console -> Health -> Run diagnostics -> Copy / Download Support Report** (JSON).
  For quick email-only checks after updating SMTP credentials, also mention **Admin Console -> Health -> Test SMTP**.
- **Recipe import / OpenAI / AI worker issues**:
  Ask for **Admin Console -> AI API** report / **AI health check** output.
- **Content moderation / blocked words / user reports**:
  Ask for **Admin Console -> Content moderation** details plus **Admin Console -> Health -> Support Report**.

Never ask the user to paste secrets, `secret/config.php` contents, passwords, or raw personal emails.

## Admin Console Retention & Moderation Rules

- Deleted items and deleted comments older than 2 days (`DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)`) are hidden from the Admin Console Content view.
- Content moderation (`blocked_terms`, `moderation_events`) supports all 11 app languages: `he`, `en`, `zh`, `hi`, `es`, `fr`, `ar`, `bn`, `pt`, `ru`, `ur`.

## File Handoff Preference

- Always list file names and paths directly in the chat as plain text or inline code, never as clickable links.
- For deployment and update handoffs, enumerate the exact files to upload and their destination paths; do not substitute a link to a directory or deployment document.
