# Changelog

Versions are the plugin's, tagged `dos-fsbo-core-v<version>`.

## 0.32.1

- No personal names in the plugin's files. A plugin's changelog, readme and
  other files are publicly readable on the site under /wp-content/plugins/, so
  decisions are now credited to Department of Search LLC. Nothing else
  changes.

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
