# DoS Accounts

Free visitor accounts for any site: sign-in by emailed code, a dashboard page
other plugins add tabs to, member email lists, data download and deletion.

## Set up

1. Install and activate. Under **Settings → DoS Accounts**, make the account
   page (a draft) and publish it when ready.
2. Fill in the From address and the mailing address. List email waits for the
   mailing address.
3. For signed mail, put the mailbox in `wp-config.php`, never in the settings:
   `DOS_ACCOUNTS_SMTP_HOST`, `DOS_ACCOUNTS_SMTP_USER`, `DOS_ACCOUNTS_SMTP_PASS`
   (and `_PORT`, `_SECURE` if not 465 with SSL). The domain needs SPF, DKIM and
   DMARC records.
4. Send yourself the test email.
5. For a weekly report on sign-ups, fill in **Weekly member report to**, and list
   your test addresses under it so they aren't counted.
6. Choose the **Header menu** that gets Sign in, the sign-up button and the
   member's menu. Clear the page cache afterwards.

Turnstile is optional; its secret can be `DOS_ACCOUNTS_TURNSTILE_SECRET`.
Behind a proxy, return the visitor's address from the `dos_accounts_client_ip`
filter, or all visitors share one hourly limit.

## Building on it

Register on `dos_accounts_register`:

```php
add_action( 'dos_accounts_register', function () {
	dos_accounts_register_tab( 'homes', array( 'label' => 'My homes', 'scripts' => array( 'my-script' ) ) );
	dos_accounts_register_list( 'monthly', array( 'label' => 'Monthly update' ) );
} );
```

A tab's script calls `DosAccounts.tab( id, { render: function ( el, ctx ) {} } )`.
Build with `ctx.h` and `DosAccounts.fill`, which write text and never HTML.
A tab with `door( el, signIn, from )` shows visitors that instead of the plain
sign-in form. The `dos_accounts_menu` filter sets the header's words and the
small-screen button (see `Front::menu_words()`).
The rest of the PHP functions are in `includes/functions.php`. Hooks:
`dos_accounts_created`, `dos_accounts_signed_in`, `dos_accounts_delete_user`
(delete your data here), `dos_accounts_export`, `dos_accounts_build_<list>`,
`dos_accounts_report` (add counts to the weekly report).

Releases are tagged `dos-accounts-v<version>` and publish `dos-accounts-<version>.zip`. The plugin
updates itself from them; see the repository README's Rollout section.
