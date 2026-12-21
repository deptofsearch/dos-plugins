# Changelog

Versions are the plugin's, tagged `dos-leads-v<version>`.

## 0.1.0

- **First release.** `dos_lead()` turns a lead into a `dos.lead/1` envelope and queues it in its own
  table, so a lead survives a failed send, a slow ledger or a deploy. Each lead is signed and sent
  to the intake once the page has been answered, and retried on a schedule for about a day.
- Settings → DoS Leads shows the queue, with resend and delete for stuck leads. A sent lead's data
  is dropped at once; every row is deleted after 30 days.
- Needs `DOS_LEADS_SITE`, `DOS_LEADS_KEY` and `DOS_LEADS_URL` in `wp-config.php`, and a server cron
  calling `wp-cron.php` every 5 minutes. Without the constants, leads are queued but not sent.
- The admin address gets at most one email a day, with counts only, when leads have failed or are
  waiting because the plugin isn't configured or the 5-minute job isn't running.
- Deactivating without deleting stops the daily cleanup, so queued lead data stays in the database.
  If the plugin is retired, delete it: uninstall drops the table.
