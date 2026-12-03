-- SharedCart administration diagnostics migration marker.
-- The canonical idempotent DDL deliberately lives in
-- htdocs/api/diagnostics_helper.php so it can safely support existing hosts
-- that apply schema upgrades through the application. Upload that file, then
-- make one authenticated request; it creates only additive diagnostic tables.
-- Do NOT import schema.sql or use SOURCE from this migration on production.
SELECT 'Apply htdocs/api/diagnostics_helper.php idempotent schema upgrade' AS migration_instruction;
