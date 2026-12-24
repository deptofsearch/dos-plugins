# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-accounts-v<version>`.

## 0.1.0

First version. For Sale By Owner In and Open Houses In each have their own
sign-in; this is the shared one, built first for Real Estate Values Near Me.

- **Sign-in by emailed 6-digit code, no passwords.** A code lasts 10 minutes and
  5 tries, is stored only as a hash, and works only in the browser that asked
  for it, so nobody can be talked into signing in to someone else's account.
- **Only plain member accounts.** An address that belongs to an editor or
  administrator is refused, so a mailbox alone never opens wp-admin.
- **Safe on cached pages.** Pages carry no nonce and no member data. The script
  asks for both after the page loads.
- **Dashboard shell.** Other plugins add tabs, saved items and email lists; this
  one knows nothing about any site.
- **Member email.** A queue sends small batches, never sends an issue twice, and
  stops after three failures in a row, because that is the mail server and not
  the addresses. Opening an unsubscribe link only shows a button, since mail
  scanners open every link. Nothing is queued until a mailing address is set,
  because US law wants one in every list email.
- **Nothing leaves WordPress.** No lead events and no outside CRM. Members can
  download or delete everything themselves.
