# Administration diagnostics deployment

The diagnostics upgrade is application telemetry, not server-log access. PHP records only events it can observe and reports unavailable infrastructure checks explicitly.

Upload the modified files while preserving `secret/config.php`, uploads, and all existing private templates. Back up the database first. The web-server database user needs `CREATE`, `ALTER`, `INSERT`, `UPDATE`, `SELECT`, and `DELETE` for the diagnostic tables; if it lacks schema privileges, apply the DDL from `htdocs/api/diagnostics_helper.php` through the approved database administration process before enabling the files.

The recipe worker must run from Cron at least every five minutes to create its heartbeat. No join-request expiration Cron job was found in this repository; its status is therefore intentionally `not_configured` until an existing, audited job is connected.

Use `version.json` as the release manifest. Before each release, calculate SHA-256 hashes for the files listed there and replace its `files` object. The administration page reports a missing manifest as `not_configured`, never healthy.

Rollback: restore the previous uploaded application files and reload PHP-FPM/Apache. The new tables are additive and may remain; do not drop them during an incident rollback.
