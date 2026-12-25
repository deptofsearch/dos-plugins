# DoS - REVNM Styles

The Real Estate Values Near Me style guide, as one stylesheet. Decided
2026-12-15; the guide itself is the "REVNM style guide" Claude Doc.

REVNM's brand layer. Every site keeps its styles in its own
`dos-<site>-styles` plugin (Department of Search LLC's call, 2026-12-15), so shared plugins such as
City Search and Market Images carry no site's colors and read the shared
`--dos-*` tokens instead. See `docs/plugin-architecture.md`.

## What it does

**Tokens and components** (always on). `--revnm-*` CSS variables on `:root`
and the `.revnm-*` classes that n8n writes into page content instead of inline
hex: the city pages from Process City today, and the roundups, the news box
and the registered-user dashboard next. The values are the ones Process City
used inline, so a re-rendered page looks the same.

**Site overrides** (`body.revnm-styles`). The style guide decisions applied
over Themify Magazine:

- Body text in Open Sans instead of Verdana. Headings were already Open Sans
  and the header Oswald. Themify loads both families from its Google Fonts
  setting, so the plugin bundles no fonts.
- One blue, #2563eb. The theme's `--theme_accent` already was; the old
  #1a5fb4 survived in the homepage's Additional CSS (`.revnm-home`), the
  Market Images fallbacks (`--rv-accent`) and DoS City Search's button color
  setting. All three are pointed at the token here, so no other plugin or
  setting has to change.

**The city page price chart** (`includes/city-chart.php`). Redraws the saved
"Median sale price by month" chart from the table under it when a page is shown.

## Tokens

| Token | Value | Use |
|---|---|---|
| `--revnm-accent` / `--revnm-accent-tint` | #2563eb / #eff6ff | Links, kickers, key numbers, single-family |
| `--revnm-on-accent` / `--revnm-on-accent-muted` | #ffffff / #dbeafe | Text on the blue lead-form card |
| `--revnm-ink` / `--revnm-muted` | #1f2937 / #6b7280 | Main text / labels and captions |
| `--revnm-border` | #e5e7eb | Card and table borders |
| `--revnm-paper` / `--revnm-surface` | #ffffff / #f3f4f6 | Stat rows / conclusion box |
| `--revnm-stripe` / `--revnm-divider` | #fafafa / #f1f5f9 | Striped table rows and row borders |
| `--revnm-buyer` / `--revnm-buyer-tint` | #059669 / #ecfdf5 | Buyer notes |
| `--revnm-seller` / `--revnm-seller-tint` | #c2410c / #fff7ed | Seller notes |
| `--revnm-condo` / `--revnm-condo-tint` | #0891b2 / #ecfeff | Condo and townhome section |
| `--revnm-warn` / `-tint` / `-border` | #92400e / #fffbeb / #fcd34d | "Showing the most recent available data" notice |

The shared tokens are set from these: `--dos-accent`, `--dos-accent-tint`,
`--dos-on-accent`, `--dos-ink`, `--dos-muted`, `--dos-border`, `--dos-paper`,
`--dos-surface`, `--dos-font`, `--dos-font-display`, `--dos-radius`.

## Classes

Shared: `.revnm-kicker`, `.revnm-num`, `.revnm-card` (`--accent`, `--buyer`,
`--seller`, `--condo`, `--warn`, with `__label` and `__body`),
`.revnm-table-wrap` + `.revnm-table` (`--striped`), `.revnm-btn`,
`.revnm-notice`.

City page: `.revnm-city` wraps it all; `__title`, `.revnm-lede`
(`--outro`), `.revnm-snapshot` (`__intro`), `.revnm-stats` > `.revnm-stat`
(`__label`, `__value`, `--empty`), `.revnm-seg` (`--condo`, `__head`,
`__empty`), `.revnm-icon`, `.revnm-notes`, `.revnm-conclusion`,
`.revnm-cta` (`__title`, `__sub`).

The Process City node bodies that write these are in
`docs/revnm-styles/` at the root of this repository.

## Turning it off without a release

- `add_filter( 'dos_revnm_city_chart', '__return_false' );` shows the price chart
  as saved in the page.
- `add_filter( 'dos_revnm_styles_site', '__return_false' );` keeps the
  components and drops the site overrides (Verdana and the theme's own blues
  come back).
- `add_filter( 'dos_revnm_styles', '__return_false' );` removes the stylesheet
  entirely. Pages already re-rendered with classes lose their colors and
  layout, so this is for emergencies.
