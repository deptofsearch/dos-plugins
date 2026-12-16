# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-noindex-v<version>`.

## 1.1.0

DoS Noindex now updates itself from this repository's releases, like the other
DoS plugins, and installs them with no click (WordPress background
auto-updates, on by default; `define( 'DOS_AUTO_UPDATE', false );` in
wp-config.php holds a site back). Nothing else changes.

Until now the plugin existed only as a hand-built ZIP, with no
updater, so a site could only get a new version by uploading it. It now sits
in `plugins/dos-noindex`, carries the shared updater
(`includes/class-dos-github-updater.php`, kept byte-for-byte with `shared/`
by a test) and the `Plugin URI` and `Update URI` headers WordPress needs to
route updates to it. It looks for tags `dos-noindex-v<version>`.

1.0.1 does not contain the updater, so 1.1.0 has to be installed by hand once
(Plugins, Add New, Upload, replace current version). After that it updates
itself.

## 1.0.1

Moved here unchanged from the hand-built `dos-noindex-1.0.1.zip`: reversible noindex for individual posts on Real Estate Values Near Me.
