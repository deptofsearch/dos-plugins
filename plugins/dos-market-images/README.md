# DoS - Market Images

Illustrated market images for Real Estate Values Near Me: a city carousel in
the homepage "Popular Real Estate Markets" section, image buttons with a filter
on the By State page, a hero on each state page, and 2-post topic grids under
mapped homepage sections. Manage it under **Tools → Market Images**. It also
carries the site's style layer (see [Style layer](#style-layer)).

Shortcodes: `[revnm_market_carousel]`, `[revnm_state_buttons]`. Neither takes
attributes.

The homepage, By State and state-page changes are made by a `the_content`
filter at run time, so page content that other tools regenerate is never
edited.

## Loading the images

The images are generated and uploaded by the scripts in `tools/market-images/`
at the repository root, which finish by POSTing the list to
`/wp-json/revnm/v1/market-images`. See the README there for the order.

## REST endpoints

All under `revnm/v1`, all behind a capability check:

| Route | Method | Needs | Does |
|---|---|---|---|
| `/market-images` | GET, POST | `manage_options` | Read, or replace, the city and state lists. A hide set on the dashboard survives a reload. |
| `/palettes` | GET, POST | `manage_options` | Colour palettes used as reference when generating images. |
| `/set-thumbnail` | POST | `edit_others_posts` | Set a post's featured image without saving the post, so its modified date is untouched. |
| `/reset-modified` | POST | `edit_others_posts` | Put a post's modified date back to its publish date. |

`/reset-modified` writes `wp_posts` directly rather than through
`wp_update_post()`: saving would bump the modified date again, which is what it
exists to undo. It also skips the save hooks, so nothing else reacts to the
change.

## Style layer

The REVNM style guide (decided 2026-12-15) as one stylesheet,
`assets/revnm-styles.css`, loaded on every front-end page. It lives here because
this is the site's own plugin: the classes are specific to REVNM's n8n pages, and
DoS Toolkit carries no site names. DoS - Agents keeps Best Real Estate Agents Near
Me's brand layer the same way.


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

### Tokens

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

### Classes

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

### Turning it off without a release

- `add_filter( 'dos_revnm_styles_site', '__return_false' );` keeps the
  components and drops the site overrides (Verdana and the theme's own blues
  come back).
- `add_filter( 'dos_revnm_styles', '__return_false' );` removes the stylesheet
  entirely. Pages already re-rendered with classes lose their colors and
  layout, so this is for emergencies.

## Updates

Updates come from this repository's releases (tag
`dos-market-images-v<version>`, asset `dos-market-images.zip`) through the
shared updater. See the root README for the `DOS_GITHUB_TOKEN` constant.
