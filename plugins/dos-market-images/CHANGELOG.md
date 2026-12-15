# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-market-images-v<version>`.

## 1.7.0

The site's style layer: the REVNM style guide decisions of 2026-12-15 in one
stylesheet (`assets/revnm-styles.css`, `includes/styles.php`).

**Why here.** It was first written as a plugin of its own, DoS - REVNM Styles,
and folded in before release so REVNM runs one site plugin rather than two,
the way DoS - Agents holds Best Real Estate Agents Near Me's brand layer. Not
DoS Toolkit: the classes describe REVNM's n8n pages, and the Toolkit carries no
site names.

- **Tokens and city-page classes.** Process City wrote every color inline, so
  a palette change meant editing the renderer and re-rendering 27,000 pages,
  and the roundups and news box each kept their own copy of the hex values.
  Ryan chose CSS variables and classes, with renderers emitting class names
  and existing pages moved over by one Re-render Sweep. The token values are
  exactly the renderer's old constants: rendered with the same font, a page
  built from classes is pixel-identical to the inline one. Text color is
  deliberately left to the theme, as the inline styles left it. The classes
  are unscoped, because a re-rendered page depends on them.
- **Open Sans body text.** Decision: Open Sans for body and headings, Oswald
  for navigation and card titles; Verdana goes. Only `body` changes, because
  Themify already sets Open Sans on headings and Oswald on the header, and
  already loads both fonts, so nothing is bundled.
- **One blue, #2563eb.** The theme accent already was #2563eb; the old #1a5fb4
  lived on in the homepage's Additional CSS (`.revnm-home`), this plugin's own
  `--rv-accent` fallbacks and DoS City Search's button color setting, which
  Open Houses In shares. Overriding the variables under `body.revnm-styles`
  changes REVNM alone and leaves City Search's default for its other sites.
- The shared `--dos-` token names proposed for every site (`--dos-accent`,
  `--dos-ink`, `--dos-font` and the rest) are set from the `--revnm-` values, so
  shared plugins can read one set once that plan is approved.
- Filters `dos_revnm_styles` (no stylesheet) and `dos_revnm_styles_site`
  (components only) turn it off without a release.
- `tests/test-market-images-styles.php` checks that every class the prepared
  Process City renderer writes has a rule, that #1a5fb4 is gone, and that every
  hex value in the stylesheet is a `:root` token.

## 1.6.0

Market Images now updates itself from this repository's releases, like DoS
Toolkit. Behaviour on the front end is unchanged apart from one bug fix.

**The update path.** The plugin carries the shared updater
(`includes/class-dos-github-updater.php`, one copy kept in `shared/` and
checked byte-for-byte by a test) and the headers WordPress needs to route
updates to it: `Plugin URI` and `Update URI`. It looks for tags
`dos-market-images-v<version>` and the asset `dos-market-images.zip`, so a
Toolkit or City Search release is never offered to this plugin. It starts on
load rather than only in the admin, because WP-Cron runs the update check too.

The updater has to be installed by hand once, as 1.5.2 does not contain it.
After that the site updates from the Plugins screen.

**Names.** The plugin, its Tools page and the page heading now read "DoS -
Market Images", matching the other DoS plugins in the Plugins list. The menu
entry stays "Market Images": it sits under Tools, where "DoS" says nothing.

**The shortcode bug.** `[revnm_state_buttons]` was registered as the function
itself, so WordPress passed the shortcode's attributes (an empty string for a
bare tag) into the function's `$counts` parameter. That parameter is the
by-state page's city counts. It worked only because nothing indexed into an
empty string; any attribute whose name matched a state slug would have
printed a city count the author never wrote. Both shortcodes are now wrapped
in closures that call the functions with no arguments. The by-state page still
passes its real counts when it calls the function directly.

**Tests.** `tests/test-market-images.php` covers the markup surgery that
rewrites page content (`dos_mi_div_end` on nested and unbalanced markup, the
state hero moving the filter into the card and leaving other pages alone),
the topics and buttons map parsing, and the shortcode wrapper. The wrapper
test was confirmed to fail with the old registration.

## 1.5.2 and earlier

Shipped before this repository, as a ZIP uploaded by hand. There is no history
here for those versions.
