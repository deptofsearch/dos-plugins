# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-accounts-v<version>`.

## 0.5.0

A weekly report on registered members, emailed to the site's owner.

- **Why:** the owner asked for one. The numbers were only in wp-admin, where nobody looks unless they remember to.
- **Off until an address is set** under Settings → DoS Accounts. Then it goes out on Monday from 7 AM site time and
  covers the full week before, Monday to Sunday. "Send me last week's member report" sends one at any time.
- **Counts only.** Names, emails and answers stay on the site, behind a link to wp-admin that needs a login. An
  email gets forwarded and sits in mailboxes for years, and members were told their details stay here.
- **The owner's own accounts aren't counted:** administrators' addresses, the report's own address and any listed
  under "Not real members", with their "+anything" versions. The email says how many were left out.
- **It goes out when nobody joined too,** so a missing report always means something broke.
- A closed account is counted by its time only. Nothing about who it was is kept.
- Site plugins add their own counts with the `dos_accounts_report` filter.

## 0.4.0

An administrator's email can have a dashboard.

- **Why:** the owner runs the site from one email and wants a dashboard under it. Refusing it, even with a
  clearer message, meant keeping a second address only for that.
- **It is a separate member account,** never the staff account. An emailed code opens the member account only,
  so a mailbox still never opens wp-admin, and what runs in the dashboard never has staff rights.
- **The member account has no email of its own,** because WordPress allows one account per address. It points to
  the staff account and `Members::email()` reads the address there. Other plugins use `dos_accounts_email()`.
- **"Open my dashboard":** someone signed in to WordPress as staff goes in with one button instead of a code.
  It is a button, not automatic, so signing out of the dashboard stays possible.
- If the staff account is deleted, its email moves to the member account, which keeps its dashboard.
- This replaces the 0.3.3 message that told staff to use another email.

## 0.3.3

An administrator who types their own WordPress email is told to use another one before a code is sent.

- **Why:** the refusal came only after the code was entered, which looked like a broken sign-in. The refusal
  itself stays: a mailbox alone must never open a staff account.
- **Only that login hears it.** Showing it to anyone who types the address would tell strangers which emails are
  staff accounts, so everyone else still learns nothing until they have entered the code.
- A plain subscriber is no longer told they have a staff account. They can become a member.

## 0.3.2

The header menu shows as soon as it is switched on, on Themify themes too.

- **Why:** those themes keep the finished menu for a month, so Sign in and the sign-up button stayed missing
  after the setting was saved. The menu's arguments now carry a mark that changes with our part of it, and
  the theme files its copy under those arguments. A new word, tab or address is picked up the same way.

## 0.3.1

The signed-out account page is centered: email, code and any first step a tab shows visitors.

- **Why:** the narrow form sat at the left edge of a wide page while the footer under it was centered, so the
  page looked unfinished. The owner asked for it.

## 0.3.0

A header menu that can ask visitors to sign up, and a record of which button brought each account.

- **Why:** nothing in a site's header led to the dashboard, and one "My account" link gives a visitor no reason
  to open an account and a member no way to reach a section directly.
- **Visitors** see Sign in and, where one is set, a sign-up button. **Members** see one button that opens a menu
  of every dashboard section, with Sign out at the end.
- **Both versions are in every page,** and a small script in the head shows the right one before anything is
  drawn. Pages are cached and the same for everybody, so the server can't choose. The readable cookie it looks
  at is only a hint: nothing private depends on it, and it is cleared when the real sign-in has ended.
- **On small screens** the menu folds away, so the button can also stand beside the menu icon. It gives way to
  the logo on the narrowest phones.
- A site's own plugin sets the words with the `dos_accounts_menu` filter. What is typed in the settings wins.
- **Which button** an account was opened from is saved once, when it is opened. It is in the member's data
  download, and the suggested privacy text mentions it.
- A dashboard tab can show visitors its own first step instead of the plain sign-in form.
- The header menu stays off until a menu is chosen in the settings.

## 0.2.0

Signing in as a member no longer signs an administrator out of WordPress.

- **Why:** members used WordPress's own login cookie, and a browser holds one. An
  administrator who tried the member dashboard lost the admin login. wp-admin then
  sent them to the member page, or said "not allowed to access this page", and
  they had to sign in all over again.
- **Members have their own cookie.** Only our script's calls run as the member.
  wp-admin and the rest of the site never see that sign-in, so members are kept
  out of wp-admin more firmly than before, not less.
- **A bad member cookie means nobody.** It never falls back to a WordPress login
  in the same browser, because WordPress would then skip its nonce check.
- **Signing out of one leaves the other.**
- Someone still holding a member login from before this version gets the WordPress
  login screen in wp-admin, and goes on to the page they asked for.

## 0.1.1

A browser could fill the two Turnstile fields with a saved login when the
settings were saved. The first one is printed on the sign-in page, which then
showed "Invalid sitekey" and blocked sign-in.

- The secret is no longer a password field, which is what browsers and password
  managers look for, and every settings field asks them to stay out.
- Only something shaped like a Cloudflare key is accepted, used or printed. The
  settings page says when it dropped one.
- Bad values that are already stored are deleted when the new version first
  runs, since they may be someone's login. Sign-in then works without Turnstile.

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
