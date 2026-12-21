# Changelog

Versions are the plugin's, tagged `dos-fsbo-core-v<version>`.

## 0.33.0

- **Google address suggestions on the home value forms.** When DoS - City Search 2.2.0 or later is
  active with address mode on, the street field of `[fsbo_home_value]` and of the homepage's
  compact form suggests addresses, and picking one fills street, unit, city and ZIP. Clean
  addresses mean fewer "not found" lookups, each of which costs a RapidAPI call. The city filled in
  is the mailing city ("North Hollywood"), not Google's locality ("Los Angeles"), because that is
  what the lookup matches. A pick never starts an estimate by itself; the visitor presses the button.
- **Handoff from the City Search box.** With City Search's "On a street address" set to the home
  value page, the address the visitor picked on the homepage is filled in here and the estimate
  starts, as a prefilled visit from this site already did (Turnstile on: the visitor presses the
  button). The address comes over in sessionStorage, never in the URL.
- City Search owns the Google key, the script, billing sessions and the fallback. This plugin has
  no Google code; without City Search, or with its address mode off, nothing changes.

## 0.32.0

- Moved into the dos-plugins repository so it is released and updated like
  every other DoS plugin. Until now it only existed as ZIPs built by hand and
  uploaded in wp-admin on each site.
- Ships the shared GitHub updater: sites find new releases on their own and,
  through the updater's auto-update opt-in, install them without a click.
  `define( 'DOS_AUTO_UPDATE', false );` in wp-config.php holds a site back.
- No behaviour change otherwise. The code is 0.31.0 as live on
  forsalebyownerinlosangeles.com. History before this version was kept in the
  project's local build notes, not here.

The first install of 0.32.0 on a site is a manual upload of the release's
`dos-fsbo-core.zip` over 0.31.0 (settings and data are kept). Every release
after that arrives by itself.
