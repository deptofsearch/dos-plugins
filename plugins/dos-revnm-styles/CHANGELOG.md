# Changelog

Every entry says why, not only what. Versions are tagged
`dos-revnm-styles-v<version>`.

## 0.4.1

Colors for the market speed label that DoS REVNM Members 0.16.0 puts on city
pages, the same as in the member dashboard: orange for heating up, blue for
cooling, gray for steady. The old label used orange for cooling, so the two
would have contradicted each other. Pages with the old label look the same.

## 0.4.0

The "Median sale price by month" chart on city pages is redrawn. Its text grew
and shrank with the picture (huge on a computer, about 6px on a phone), the last
price was printed on top of the line, the axis used odd values and a tight range
that made small moves look like cliffs, and a month with no figures was bridged
by a solid line.

- `includes/city-chart.php` draws it when a page is shown, from the numbers
  already in the page under "Show the numbers", so no page has to be re-rendered.
- Round axis steps covering at least 30% of the price, one text size on every
  screen, labels clear of the line, a white card like the other sections, and the
  latest month in words above it.
- A missing month is dashed and named. A month whose median is under a third of
  the typical month (token-price transfers) is left off, and the note says so.
- Off without a release: `add_filter( 'dos_revnm_city_chart', '__return_false' );`
  shows the saved chart again.

## 0.3.2

Footer menu links are readable. The site now has a footer menu (About,
Methodology, Editorial Policy, Corrections, Privacy Policy), and the theme
colors footer links white for a dark footer this site doesn't have, so they were
white on white. They now use the muted text token with the accent on hover,
under a thin divider.

## 0.3.1

No personal names in the plugin's files. The plugin's changelog, readme and
other files are publicly readable on the site under /wp-content/plugins/, and
realestatevaluesnearme.com must not name an individual. Decisions are now
credited to Department of Search LLC. Nothing else changes.

## 0.3.0

The "Cards" look for city pages on template v2. Department of Search LLC asked for three variations of the Kennewick page that look better without changing how it works, and picked B (2026-12-16) from the mockups (https://claude.ai/artifact/UHer2RkV8rywUb9fQJvUqs). Section 6 restyles only `.revnm-city--v2`, so pages still on the old template look the same, and the markup and section order are unchanged, so nothing has to be re-rendered.

- The v2 panel sits on the grey surface token, with each section on a white card. Stat tiles get an accent top edge and the number first, so the four key numbers read at a glance.
- Findings sit in two columns (one on phones), each with a color edge by kind: price band accent, building age condo, speed seller, bedrooms buyer. These reuse the existing tokens, so no new hex values.
- `.revnm-hero` styles the WPA poster that DoS Market Images 1.9.0 puts above the panel. Without Market Images 1.9.0 the page just has no image.



Styles for the new city page template (step 1 of the city-page plan, Department of Search LLC's go
2026-12-15). Only adds rules; nothing in 0.1.0 changes, so pages rendered by
today's Process City look the same.

- **New city page blocks.** The template replaces the AI buyer/seller notes and
  conclusion with code-built content: a breadcrumb, a short answer, a stats
  row, "What stands out" findings, a 12-month line chart, a market speed chart
  (three 30-day windows read left to right), price range bars, newer vs older
  homes, and an FAQ. Each needs a class rule before any page carries it, or the
  page renders unstyled. Section 5 of the stylesheet holds them, tokens only.
- **Bar sizes stay inline.** Bar heights and widths come from the data, so the
  renderer writes them as `style="height:N%"` / `width:N%`. The test allows
  exactly that and still fails on any other inline style.
- **Test covers every renderer.** `test-revnm-styles.php` now reads every file
  in `docs/revnm-styles/`, including the new `city-template-v2.js`, so a class
  the template writes without a rule fails the build.

## 0.1.0

First release: the REVNM style guide decisions of 2026-12-15 in one place.

- **Tokens and city-page classes.** Process City wrote every color inline, so
  a change to the palette meant editing the renderer and re-rendering 27,000
  pages, and the roundups and news box each kept their own copy of the hex
  values. Department of Search LLC chose CSS variables and classes in a plugin, with renderers
  emitting class names and existing pages moved over by one Re-render Sweep.
  The token values are exactly the renderer's old constants: rendered with the
  same font, a page built from classes is pixel-identical to the inline one.
  Text color is deliberately left to the theme, as the inline styles left it.
- **Open Sans body text.** Decision: two families, Open Sans for body and
  headings, Oswald for navigation and card titles; Verdana goes. Only `body`
  changes, because Themify already sets Open Sans on headings and Oswald on
  the header, and already loads both fonts, so nothing is bundled.
- **One blue, #2563eb.** The theme accent already was #2563eb; the old #1a5fb4
  lived on in three places that each have their own reason to exist (the
  homepage's Additional CSS, the Market Images fallbacks, City Search's button
  color setting, which other sites share). Overriding the variables here
  changes REVNM alone and leaves those plugins' defaults for their other sites.
- **Its own plugin.** It was briefly folded into DoS - Market Images to avoid
  a second REVNM plugin, then moved back out: Market Images is to become a
  shared plugin, and REVNM's colors would ship to every site that installed it.
  Department of Search LLC chose a brand layer per site, `dos-<site>-styles` (2026-12-15).
- **Shared tokens.** Sets `--dos-accent`, `--dos-ink`, `--dos-font` and the rest
  of the shared set from the `--revnm-` values, so shared plugins read one set.
- Two filters, `dos_revnm_styles` and `dos_revnm_styles_site`, turn the whole
  thing or just the site layer off without a release.
