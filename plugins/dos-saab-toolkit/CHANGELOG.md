# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-saab-toolkit-v<version>`.

## 0.10.1

**Restaurant-name archives resolve again.** The directory post type and the
review taxonomy are both called `saab_restaurant`, so they shared a query var.
Core reads that var as the post type's, so `/restaurant/<name>/` asked for the
restaurant page with that slug and every archive was a 404 (some were rescued
by core's guess at a similar slug). It predates 0.10.0, but it meant the 93
redirects in 0.10.0 never ran. The post type now has no query var; its pages
live at the site root and never used it. Checked on a real WordPress install,
because the stubbed tests can't see core's request parsing.

Archives that aren't redirected load again too, under the 0.10.0 rules: one
post is `noindex`, two or more is indexable.

## 0.10.0

**Thin pages, a new module (off until switched on).** Most restaurant pages are
built from Google data alone, and hundreds of tag and review archives hold one
or two posts. A dry run on 2026-12-16 listed them; joining it with 90 days of
Search Console data on 2026-12-24 changed the plan. The rule on page data alone
(no menu, no dish list, or under 20 Google reviews) would have hidden 222
restaurant pages, including the page that brings in the most search clicks on
the site. So the module hides only:

- 89 restaurant pages, listed in `data/thin-pages.json`: weak data, no review,
  no clicks and under 100 impressions in 90 days. The list is needed because the
  plugin can't see search data. Being listed is not enough: the page must still
  be unreviewed and weak, so a listed page comes back by itself. New pages are
  never hidden automatically.
- Tags with fewer than three posts, and restaurant, city, cuisine, dish, meal,
  venue and chain archives with one (435 on the day). Counted live.

Hidden means `noindex, follow` (the SEO tag, core's tag and an `X-Robots-Tag`
header) and out of the sitemap. The pages stay published.

It also sends 93 restaurant-name archives (`/restaurant/<name>/`) to that
restaurant's page with a 301, from the same file. A target that isn't published
is not redirected to. The "Search engines" box on a restaurant overrides the
rules for that page.

**"Where I've Been That's Similar" on pages without a review.** The reviewer
asked for suggestions of places they have been "in the same genre". Up to four
cards link to their reviews: shared cuisine first, then distance in 10-mile
bands, then dishes in common. With nothing in common the section is left out.
This one is part of Restaurant pages and shows as soon as the update installs.

## 0.9.8

No personal names in the plugin's files. A plugin's changelog, readme and
other files are publicly readable on the site under /wp-content/plugins/, so
notes and comments now say "the reviewer" where they named a person. Nothing
else changes.

## 0.9.7

**Themify Builder layouts are out of the sitemap.** With the index readable
again (0.9.6), it listed `wp-sitemap-posts-tbuilder_layout-1.xml`: two saved
builder layouts, `/tbuilder-layout/tc-best/` and `/tbuilder-layout/tc-best-2/`.
Themify registers them as a public post type, so core lists them, but they are
templates, not pages. The reviewer: "drop the Themify Builder layouts from the
sitemap". `wp_sitemaps_post_types` now removes `tbuilder_layout` (and
`tbuilder_layout_part`, should it ever be public).

This only takes them out of the sitemap. The two URLs still load and are not
marked noindex.

## 0.9.6

**The sitemap index works again.** The reviewer: "I need a sitemap for this". The site
already had one: robots.txt points to `/wp-sitemap.xml`, and WordPress's own
sitemaps behind it were fine (656 posts, 821 restaurant pages, 47 pages, the
review taxonomies). But `/wp-sitemap.xml` itself returned the homepage, as HTML
with a 200, so no crawler could find the rest. `/sitemap.xml`, `/sitemap.html`
and `/<anything>-sitemap.xml` did the same while `/foo.xml` was a 404: the
rewrite rules of a sitemap plugin that no longer runs were still stored, one of
them matches `wp-sitemap.xml`, and its query variable is gone, so the request
became an empty query, which is the front page.

New `SAAB_Sitemap`, started by the SEO module after its stand-down check:

- `/wp-sitemap.xml` is answered from the path at `parse_request`, whatever rule
  matched. A flush alone would be undone if that plugin is still active and
  re-adds its rules, and the path check costs nothing.
- `/sitemap.xml` redirects (301) to `/wp-sitemap.xml`. Core only does that when
  the request ends as a 404, which the stray rule prevented.
- One rewrite flush (`saab_sitemap_flush_version`) clears the stored leftovers.
- The users sitemap is dropped. The SEO module marks the author archive noindex
  (single-author site), and a sitemap should not list a noindex page.

Not done on purpose: no custom sitemap generator. Core's covers every public
post type and taxonomy here, with `lastmod`, and a second one is how the stray
rules got here.

After updating, purge the page cache: the host's proxy cache was serving the
homepage copy of `/wp-sitemap.xml`.

## 0.9.5

**The phone frame follows the image too.** 0.9.2's fixed 2:1 phone frame trimmed
the right edge of Ethos Bakery's 2.16:1 logo (the "TM"). The reviewer: "fix the phone
frame too". Under 600px a lone photo now uses `--saab-photo-ratio` like desktop,
capped at 200px tall: `width: min(100%, 200px * ratio)`, centered. Ethos fills
the width uncropped (351x163); Tony's 4:3 storefront is 267x200, centered. The
credit is centered on phones as well.

## 0.9.4

**A lone photo is centered on desktop.** 0.9.3's shaped frame is narrower than the
content column for anything under 2.66:1 (Tony's Sub Shop's 4:3 storefront is
533px of 1064), and it sat at the left with empty space beside it. The reviewer: "center
it". The item gets `justify-self: center` and the credit right after a
`--count-1` strip is centered too. Phones are unchanged (the photo is full width
there and the credit stays left).

## 0.9.3

**A lone photo on desktop.** The reviewer, on Ethos Bakery: "The B in Bakery isn't
displaying and it's clickable but when clicked, it's showing something worthless".
At desktop width a page's only photo filled the whole content column in a fixed
16:9 frame (1064x598), so a 2.16:1 logo lost its sides; clicking it opened the
lightbox on the same image with "1 / 1", dead arrows and "Read the post" linking
back to the page itself.

- `SAAB_Restaurants::single_photo_ratio()` gives the frame the image's own shape,
  held between 4:3 and 2.4:1, as `--saab-photo-ratio` on the item. The CSS caps
  it at 400px tall (`width: min(100%, 400px * ratio)`), 16:9 if the size is
  unknown. Ethos now shows whole at 864x400. Phones keep 0.9.2's full-width 2:1.
- A page's only photo, when it came from the restaurant's website
  (`_saab_source_image_url`), renders in a `span.saab-restaurant__photo-strip-static`
  instead of the lightbox link. A lone photo from one of the reviewer's posts stays a link:
  its lightbox caption leads to that post.

## 0.9.2

**A lone photo fits a phone.** Under 600px the photo strip is a swipeable row of
80%-wide 4:3 cards, which suits several photos. Most directory pages have exactly
one (from the restaurant's website), and the reviewer found those "too big" on mobile:
a wide image was zoomed and cropped to 4:3 (Ethos Bakery's logo read "thos AKER").
`--count-1` now drops the scroll row on phones and shows the photo full width at
2:1, capped at 200px tall. Pages with 2+ photos keep the row. Checked at iPhone
width against the live page's HTML and CSS: 351x176 frame, whole image visible.

## 0.9.1

**One photo, not two.** Once directory pages got a featured image (0.9.0), the
Themify theme printed it above the page and the photo strip showed it again
right under it (the reviewer, on Tony's Sub Shop: "the two images are redundant and too
much. we just need one pic"). The strip stays, since it carries the photo credit
and the reviewer's visit photos; the theme's copy goes.

- `filter_themify_layout_meta()` now also answers Themify's per-post
  `hide_post_image` with `yes` on a restaurant page (same request-only
  short-circuit as the sidebar `layout`; nothing is written).
- `restaurants.css` hides `article.saab_restaurant > .post-image` on
  `body.saab-restaurant-page` as the backstop.

**Each location's photo names its own city.** A chain's locations that link the
same website share one sideloaded photo (0.9.0 reuses it by source URL), and its
stored alt text names whichever location saved it first, so the Kennewick
Spudnut Shop page described its photo as "Spudnut Shop in Pasco".
`SAAB_Restaurants::photo_alt()` builds the alt for the page being shown
("<name> in <city>") for any photo marked `_saab_source_image_url`, in the photo
strip and the lightbox data; the reviewer's own photos keep their stored alt. Nothing in
the database changes, so the 103 photos already set are fixed on upload.

## 0.9.0

**Photos for directory pages.** The ~800 pages built for places the reviewer hasn't
eaten at had no photos: the Google data the sync reads stopped returning place
photos, and Google Maps photos are customers' uploads that the site should not
republish anyway. DoS Outdoor Seating already solves this with
`/osn/v1/venues/image` (one in three venues got a photo from its own website),
so this ports it.

- `SAAB_Restaurant_Image` (`includes/class-saab-restaurant-image.php`) registers
  `POST /saab/v1/restaurants/image` with items `{ id, image_url, credit_url,
  credit_text?, force? }` (max 5) and `dry_run`. Each image is downloaded (20 s,
  8 MB cap), must be jpeg/png/webp, at least 600x300, aspect 1:1 to 3.2:1
  (`check_dimensions()`, pinned in the dishes test), is EXIF-rotated, shrunk to
  1600 wide and saved as WebP (JPEG where the server can't write WebP), then
  sideloaded and set as the featured image. The first good candidate for a page
  wins; a page that already has a featured image is skipped unless `force`. An
  image already sideloaded from the same URL is reused (chains share one).
- The credit goes in `saab_photo_credit_url` / `saab_photo_credit_text`
  (default "Photo: <title>'s website"), and shows, linked, under the photo strip
  while that photo leads the strip. When one of the reviewer's photos takes the lead the
  credit goes with it.
- `SAAB_Restaurants::get_city_name()` is public now (the alt text uses it).

## 0.8.2

**"I haven't eaten here yet" once, not twice.** On a directory page (Ann's
Best, 2026-10-30) the Ryan's Take box said "I haven't eaten here yet." and the
hit list right under it opened with "I haven't eaten here yet, so here's what
Google reviewers say to order." The reviewer asked to drop the duplicate. With no take
written and a hit list to show, `render_take()` now leaves its box out; the
hit list's line carries the message. A page with no hit list (no review
dishes) keeps the box, so it still says something, and a written take always
shows. Pinned in `tests/test-saab-toolkit-dishes.php`.

## 0.8.1

**Hill's lost a visit.** The live page showed Pulled Pork Benedict "4×,
last time December 2025"; the March 8, 2026 visit was linked but not counted.
`SAAB_Dishes::from_title()` reads `post_title` as WordPress stores it, and
WordPress stores the "-" the reviewer types, only showing it as "–". The trailing-date
rule allowed any text up to the year after a plain hyphen, so on "Breakfast at
Hill's Restaurant — Pulled Pork Benedict - March 8, 2026" it removed
everything from the em dash on and the dish came out as "Breakfast". The test
fixture held the titles as the REST API renders them (with "–"), which is
why it passed. The date tail can no longer contain a dash, a plain hyphen
counts as the place/dish separator too, and the fixture now holds the stored
titles (checked with `context=edit` on 2026-10-30). Without the fix the
fixture reproduces the live page exactly: 4 visits, December 2025.

**No more "Eggs", "Bacon", "Coffee".** Hill's review dishes were synced on
2026-09-27, when the sync counted any dish a review named; ingredients and
drinks came out on top. `SAAB_Dishes::is_generic()` drops a Google-reviews
dish that is one word from `GENERIC` or a kind of food ("Indian Food",
"Mexican Cuisine"), on the dish board and the hit list, so every page is fixed
without a re-sync. The reviewer's own dishes never go through it. Single-word dishes
that are the thing you order ("Steak", "Pho", "Burger") stay.

## 0.8.0

**A hit list on pages the reviewer hasn't eaten at.** The restaurant directory is
growing from places the reviewer has reviewed to every non-chain restaurant, bar,
brewery and taproom in Kennewick, Richland, Pasco, West Richland, Prosser,
Benton City and Walla Walla. Most of those pages will have no visits, so the reviewer
asked for "a short hit list of menu items to eat based on other people's
reviews on Google".

The sync already stores what reviewers order (`saab_popular_dishes`: dishes
named in two or more of ~100 Google reviews, plus Google's photo tags), and the
board showed all of it as "The Dishes". On a page with no dishes of the reviewer's it is
now **The Hit List**: at most five dishes, numbered, review dishes first by
mentions, then photo tags only to fill the list
(`SAAB_Dishes::hit_list()`, pinned in `tests/test-saab-toolkit-dishes.php`). A
tag that is the same dish as one already listed is dropped. Once the reviewer eats
there, the page goes back to the full board with their dishes shaded, so nothing
else changes for reviewed places.

Google's review feed now gives the sync only about 15-20 reviews per place, so
a dish one reviewer praised can make the list (when it is on the menu); its tag
reads "1 review mentions it", not "1 reviews mention it".

## 0.7.3

**No more site-wide crash while the old SAAB Toolkit is still active.** On
2026-10-29 shotandabeer.com went down after a round of plugin updates, and came
back when the old `saab-toolkit` folder was renamed. Both plugins declare
`SAAB_Toolkit`. The 0.6.1 check stood this one down only if the old copy had
*already* declared the class, and that is true only during the click on
Activate, because WordPress loads the plugin being activated last. On every
request after that, plugins load in alphabetical order: `dos-saab-toolkit`
first, which declared the class, then `saab-toolkit`, which died with "Cannot
declare class SAAB_Toolkit". That fatal takes down the whole site, front end
and wp-admin alike.

The main file now also stands down when the old copy is listed in
`active_plugins` (or network-active) and its file is there, so whichever order
the two load in, only one declares the class. It matches on the file name
`saab-toolkit.php`, not the folder, since folders get renamed on the way onto
a site. A listed copy whose file is gone does not count, because WordPress
skips it too: renaming the folder is the quick way back up, and it must not
leave this plugin stood down with the restaurant pages offline (0.6.0's
mistake).

The class moved from the main file to `includes/class-saab-toolkit.php`. A
class written in the main file is declared when the file is compiled, before
any check in it runs, so there it could never be held back. Settings, option
names and data are unchanged.

## 0.7.2

**The size setting now actually changes the tile size.** The reviewer saw no
reduction after 0.7.0. The grid was `repeat(auto-fill, minmax(<tile>, 1fr))`:
`--saab-hub-scale` only lowered the *minimum* tile width, and the `1fr` then
stretched the tiles back out to fill the row. The scale changed how many
tiles fit per row, and only at some screen widths. Measured on a 1160 px
content area, tiles were 278 px wide at scale 1 and 279 px at 0.9: no change.
0.81 happened to fit a fifth column (222 px), so 0.7.1 would have shown a
jump of about 20% at that one width, and still nothing at others.

The tile width is now a fixed share of the row that does not stretch:
`--saab-hub-cols` tiles across at full size (4 on desktop, 3 under 1000 px,
2 under 760 px), times `--saab-hub-scale`. At scale 1 that is the size the
0.7.0 tiles had on a full desktop row (278 px at 1160 px), so the scale is
measured against what the reviewer saw first. At the shipped `0.81`, desktop tiles
are 225 px: the two 10% steps they asked for. The room a smaller scale frees up
stays at the end of each row, not spread back into the tiles. Phones (one
tile per row, under 480 px) stay full width with the scale not applied.

## 0.7.1

**Hub tiles another 10% smaller.** The reviewer saw 0.7.0 live and asked for the tiles
to come down another 10%. `--saab-hub-scale` goes from `0.9` to `0.81`, 10%
under the 0.7.0 size, not 20% under the base: each round is relative to what is
on the page. Tile minimum width is now about 211 px (was 234 px), label
about 1.09rem.

## 0.7.0

**The Best in Tri-Cities hub moves into the plugin.** `/best-in-tri-cities/`
is the most-linked page on the site (it is in the main menu), but as a Themify
Builder page it was a grid of 20 hand-placed 1920×1080 PNG tiles: only 2 of
them linked anywhere, the page weighed 10.3 MB and had no H1 (SEO audit,
September 2026). The reviewer also wants the tiles smaller, and Builder styling can't be
tuned from code.

- New `SAAB_Bestof_Hub` (`includes/class-saab-bestof-hub.php`, template
  `templates/bestof-hub.php`). On the hub page it renders the page title as the
  H1, an intro, and **one linked tile per Best-Of page**.
- The tiles build themselves: every published page whose slug is
  `best-…-tri-cities`, or that has a `saab_bestof` config. A new Best-Of page
  appears on the hub with no edit to the hub. Labels drop "Best" and "in
  Tri-Cities" (the H1 says it); the image is the Best-Of hero, else the
  featured image, served at `medium_large` with a srcset, so the tiles are tens
  of KB, not 500 KB each. The first four load eagerly, the rest lazily.
- Opt-in and reversible, like the Best-Of pages: a "Best in Tri-Cities Hub" box
  on that page only, with an on/off switch, the intro (prefilled from the
  page's current text on first open), and a tick list to leave a page off.
  Off, or never saved, and the Builder page shows as before; its content is
  never changed. Stored as `saab_bestof_hub` page meta (JSON: `on`, `intro`,
  `hide`).
- Tile size is one CSS variable, `--saab-hub-scale` in `assets/bestof.css`,
  which scales the tile width, gaps, padding and label together. It ships at
  `0.9`: 10% smaller than the base size (260 px minimum tile width, 1.35rem
  label). The next size change is that one number.

New `tests/test-saab-bestof-hub.php`: which pages get a tile, labels, hero over
featured image, hidden pages left off, one H1 and one link per tile.

## 0.6.1

**0.6.0 took the restaurant pages offline.** Installed on shotandabeer.com with
the old saab-toolkit deactivated, every restaurant page was a 404 and
`/wp-json/wp/v2/types/saab_restaurant` said "Invalid post type": no module ran.

The guard added in 0.6.0 to stand down while the old plugin is active was
`class_exists( 'SAAB_Toolkit', false )`. PHP declares a file's top-level class
before the file's first line runs (early binding), so that check is always true
in the file that declares the class: the plugin showed its "waiting" notice and
returned on every request, with or without the old copy. It is the same trap
0.6.0's own changelog describes for `class-saab-restaurants.php`, missed here.

The guard now stands down only when `SAAB_Toolkit` exists **and was declared
by a different file** (`ReflectionClass::getFileName() !== __FILE__`), which is
true only while the old plugin is loaded.

New `tests/test-saab-toolkit-boot.php` loads the real main file in separate PHP
processes: on its own it must hook `SAAB_Toolkit::boot` and define its version
with no notice; with an old `SAAB_Toolkit` already declared it must stand down
with the notice and no "cannot declare class" fatal. Run against 0.6.0's main
file, the first case fails exactly as the site did (notice only, no boot).

## 0.6.0

The SAAB Toolkit (`saab-toolkit/saab-toolkit.php` 0.5.6) moves into this
repository as **DoS SAAB Toolkit**, and the restaurant pages' dish board stops
showing one dish twice and stops leaving dishes without their photo.

### Moving in

- Imported unchanged from the live site first (its own commit), so the diff of
  this release is only what changed.
- Named for the `dos-` rule: folder and main file `dos-saab-toolkit`, display
  name "DoS SAAB Toolkit", text domain `dos-saab-toolkit`. Classes
  (`SAAB_Toolkit`, `SAAB_Restaurants`, …), option names
  (`saab_toolkit_enable_*`) and meta keys are unchanged, so module settings
  and restaurant data carry straight over.
- Updates come from this repository's releases through the shared updater.
- Both copies declare `SAAB_Toolkit`. While the old plugin is active this one
  stands down with a notice ("deactivate the old SAAB Toolkit") rather than a
  redeclare fatal. Deactivate the old one, then activate this one.
- The DoS Toolkit's conflict list still names the old `saab-toolkit` (for its
  SEO and Images modules); it does not match this plugin's file or name.

### The dish board

On Hill's Restaurant & Lounge (2026-10-19) "Pulled Pork Benedict" and
"Pulled Pork Eggs Benedict" were two cards, both without a photo, and the
March 2026 visit ("Breakfast at Hill's Restaurant — Pulled Pork Benedict") was
on neither, although all five visits have a featured image of the dish.

`saab_ryan_dishes` is written by the n8n syncs (Restaurant Page Sync, New
Review Post Sync). They match dishes by exact name, and a Claude photo check
sets `photo_id: 0` when it is not sure an image "clearly shows" the dish. The
board now reads the dish list through `SAAB_Restaurants::get_ryan_dishes()`:

- **Same dish, one card** (`SAAB_Dishes::same()`): same words in any order,
  "&" or "and", plural or not; or one extra word when the shorter name has
  three words or more, or the extra word is filler ("eggs", "classic", …).
  "Pulled Pork Benedict" = "Pulled Pork Eggs Benedict"; "Eggs Benedict" ≠
  "Pulled Pork Eggs Benedict"; "Pho" ≠ "Chicken Pho". The card takes the
  most-eaten name.
- **Visits from titles**: a linked post whose title names the dish
  (`SAAB_Dishes::from_title()`, which also reads "Breakfast at X — Dish") is a
  visit. The card shows the larger of the synced count and the visits found,
  and "Last time" is the newest visit.
- **Photo**: the first photo the sync verified for any of the merged names;
  when there is none, the featured image of a visit whose title names *only*
  this dish. The sync's "no photo of this dish" still holds for a two-dish post
  ("Spring Rolls and Beef Pho" lends nothing to "Spring Rolls").
- A Google-review dish that is the same dish as one of the reviewer's joins that card.

The lightbox's photo list uses the same resolved cards, so every card photo
opens in it. Nothing is written back: the stored meta is as the syncs left it.

Found on the way: `class-saab-restaurants.php` guards with
`class_exists( 'SAAB_Restaurants' )`, which is always true by its first line
(PHP declares the file's class up front), so code after the guard never runs.
The new `require_once` sits above it.

New `tests/test-saab-toolkit-dishes.php` (26 checks) runs Hill's live data
through the board.
