=== DoS Shot and a Beer Home ===
Contributors: departmentofsearch
Requires at least: 6.6
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 0.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The shotandabeer.com homepage: restaurant, cuisine and dish search, category cards, latest reviews and city links.

== Description ==

While switched on (Settings → SAAB Home), the front page shows:

* a search box with Everything / Restaurants / Cuisines / Dishes / Cities buttons, suggesting matches as you type from the review taxonomies (saab_restaurant, saab_cuisine, saab_dish, saab_city);
* a card for each category, with a photo;
* the latest reviews;
* links to the cities with the most reviews.

The front page itself is never edited. Switch the setting off and it is back as it was. Administrators can preview with /?saab_home_preview=1 while it is off.

While its own switch is on, the site's 404 page shows one of three Shot and a Beer versions at random (Empty Plate, Wrong Table, or both): search, the newest reviews and links into Best in Tri-Cities. The 404 status is unchanged. Administrators can preview with ?saab_404=plate|table|both on any missing address.

Colours and fonts follow the DoS SAAB Child theme's --saab-* CSS variables when it is active.

REST: GET /wp-json/saab/v1/search?q=birria&scope= (scope r, c, d, x or empty).

== Changelog ==

= 0.2.1 =
* No plugin file names a person. Nothing else changes.

= 0.2.0 =
* New 404 page with three versions on rotation (Settings → SAAB Home → 404 page). Off by default.

= 0.1.6 =
* Tighter homepage search hero: less padding above and below, and smaller gaps between the eyebrow, headline, intro, scope pills and search box.

= 0.1.5 =
* Every update rebuilds the search index: the cache is keyed by plugin version, so 0.1.4's restaurant fix no longer waits up to 12 hours behind 0.1.3's cached links.
* Settings → SAAB Home has a "Rebuild search index now" button.

= 0.1.4 =
* Restaurant results link to the restaurant's place page (the By Restaurant directory) instead of the restaurant tag archive, which is a 404 on this site. A place is also found by its reviews' restaurant tag names.

= 0.1.3 =
* Search finds every review's dish, read from its title ("The Meaty Pizza at Greek Islands…"), not only reviews with a dish tag.
* Everything shows 5 per kind with an "All N dishes" row; a single kind lists every match (up to 60).
* New endpoint: GET /wp-json/saab/v1/index.

= 0.1.2 =
* "Pick a category" folds: the first 8 cards show, the rest open with a "Show all categories" button. The number is a setting (0 = no fold).

= 0.1.1 =
* The homepage takeover now swaps the front-page template, so it works whether Settings → Reading shows a static page or your latest posts, and whatever Themify Builder holds for the page.

= 0.1.0 =
* Initial release.
