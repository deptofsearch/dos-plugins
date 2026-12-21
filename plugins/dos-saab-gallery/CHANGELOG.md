# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-saab-gallery-v<version>`.

## 0.3.1

No personal names in the plugin's files. A plugin's changelog, readme and
other files are publicly readable on the site under /wp-content/plugins/, so
notes and comments now say "the reviewer" where they named a person. Nothing
else changes.

## 0.3.0

The reviewer asked (2026-12-08) for the plugin to find separate galleries that may be
for the same place. After the first autofill scan this happens mostly where the
2017 album used a short name ("Island View") and autofill made a new gallery
from the restaurant page's full name ("Island View Market & Deli").

- **Suggested, never automatic.** Pairs appear on Needs a decision with "Merge,
  keep A", "Merge, keep B" and "Not the same place". A "not the same" answer is
  remembered so the pair does not come back.
- **What counts as a pair:** both link the same restaurant page, or the names
  match the way the photo matcher matches them (ignoring "The", punctuation,
  spaces and a " - City" suffix; one name's words all in the other's, with a
  single word only when it is 5+ letters and starts the other name).
- **Kept apart:** galleries linked to two different restaurant pages (Burger
  Ranch on Vineyard Dr and on Oregon Ave) and galleries in different cities.
- **Nothing is lost in a merge.** Photos are appended to the kept gallery, it
  takes the other's restaurant link and city if it had none, the other goes to
  the trash (restorable), its address redirects (301) to the kept gallery, and
  an old `[foogallery]` embed of it shows the kept gallery.

## 0.2.1

The first scan on shotandabeer.com (2026-12-08, about 17,000 images) stopped
twice with a browser error and had to be restarted by hand. Each batch of 300
handed on to the next with an HTTP redirect, and browsers give up after 20
redirects in a row, so the chain broke at 6,000 images. Batches now hand on
with a small page that refreshes itself, which has no such limit and shows how
far the scan has got.

## 0.2.0

The reviewer asked (2026-12-08) for galleries to fill themselves: new photos with the
restaurant in the title should land in its gallery, every photo already in the
Media Library that belongs in a gallery should be put there, and anything with
more than one possible home should wait for the reviewer on a dashboard.

- **Words only.** A photo is matched on what the reviewer and the site already say
  about it: the restaurant tag of a review that shows it (strongest), its title
  (text after " at " first, so "Fried Pickles at 3 Eyed Fish" is 3 Eyed Fish),
  then its file name. Never on what is in the picture: the rule is that food
  and place details come from the reviewer's words, not from image recognition.
- **One clear answer or ask.** One gallery fits: the photo is added to the end
  of it. Several fit, or the review and the title disagree: it waits on Photo
  galleries → Needs a decision, grouped by title so one choice covers a batch.
  Generic words that fit more than four restaurants ("burger") are left alone
  rather than flooding the screen. Camera names (IMG_6149) and phone UUIDs say
  nothing and are skipped.
- **New galleries stay drafts until they have 4 photos**, so a restaurant page
  that gets its first photo does not publish a one-photo gallery page.
- **Left alone:** photos already in any gallery, photos marked "Not for a
  gallery", and the pictures the toolkit fetches for restaurant pages ("Name —
  photo"), which are not the reviewer's.
- **New uploads** are checked two minutes after upload (so a title set right
  after upload counts), again when the title changes, and when a review that
  shows them is published. Behind a setting, off by default.
- **Whole-library scan** in batches of 300, dry run first; the real scan needs
  a finished dry run from the last 24 hours, like the importer.
- The 7 imported galleries that fit more than one restaurant page (Bookwalter,
  Ice Harbor, …) are on the same screen with a button per page.

## 0.1.2

After switching over on 2026-12-08, two pages that embed a FooGallery with
`[foogallery id]` showed nothing: the Maple Counter Cafe review (gallery 4513)
and the Bloody Marys page (gallery 11511). Neither gallery was in the album, so
0.1.1 imported both as drafts, and the embed only showed published galleries.
The page embedding them was public and showed the photos under FooGallery, so
the `[foogallery]` fallback now shows a draft gallery too. `[saab_gallery]`
still shows published galleries only, and a draft gets no "See all" link,
since it has no public page.

## 0.1.1

The first dry run on shotandabeer.com (2026-12-08) read all 214 FooGallery
galleries and 6,519 photos correctly, but linked only 30 to a restaurant page.
The restaurant pages carry fuller names than the 2017 album: "J. Bookwalter
Winery & Richland Tasting Room" for "Bookwalter", "Bin No. 20 Wine Bar &
Restaurant" for "Bin 20", "Eatz Pizzeria" for "Eatz Pizzeria & Deli".

- **Word matching.** After an exact match, a page matches when every word of
  the gallery's name is in the page's name, or every word of the page's name
  (two words or more) is in the gallery's. Only a single match links. When two
  pages fit ("Bookwalter": the winery, and Fiction @ J. Bookwalter) nothing is
  linked and the dry run names both, because a wrong restaurant link is worse
  than none.
- **Galleries outside the album import as drafts.** 214 galleries exist but the
  Photo Galleries page shows 204. The other 10 were never public on the album,
  so they should not become public pages by being imported.

## 0.1.0

Phase 1 of replacing FooGallery and FooBox on shotandabeer.com
(docs/inventory.md lists them under "Replacing third-party plugins").

On 2026-12-08 the site had one FooGallery album with 204 restaurant galleries
and about 6,400 photos, last arranged in 2017-18. Every gallery page was titled
"Photo Galleries", thumbnails were 150px crops from FooGallery's own cache
folder (blurry on phones), every caption was the restaurant name, and the album
page was one 204-card list with no search.

- **`saab_gallery` post type**, one per restaurant, holding ordered attachment
  IDs. Photos stay where they are in the Media Library: nothing is copied, so
  nothing can drift out of step with the originals.
- **Same addresses.** FooGallery's album served /photo-galleries/gallery/<slug>/.
  The importer keeps each slug, and while switched on this plugin adds a rule for
  that path at the top of the rule list, so links and search rankings carry
  over. While off, the rule is not there and FooGallery keeps answering; gallery
  posts are then visible to editors only, and kept out of the sitemap.
- **Importer with a dry-run guard.** A live import needs a dry run of the same
  plan (same fingerprint) in the last 24 hours, the rule DoS Toolkit's batch
  runner enforces. Re-running updates photo lists only; titles and descriptions
  edited since are left alone. It never adds taxonomy terms.
- **Alt text from the reviewer's words only.** Their standing rule is that food details
  come from what they say, never from looking at the photo. A photo keeps its own
  alt text when it says more than a file name; otherwise the alt text is the
  restaurant, city and photo number, and nothing more.
- **Lightbox without jQuery**, replacing FooBox. It waits while FooBox is still
  active so two viewers never open on one click.
- **`[foogallery id]` fallback** for the September 2017 reviews that embed a
  gallery, registered only once FooGallery no longer registers it.
