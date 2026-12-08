# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-saab-gallery-v<version>`.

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
- **Alt text from Ryan's words only.** His standing rule is that food details
  come from what he says, never from looking at the photo. A photo keeps its own
  alt text when it says more than a file name; otherwise the alt text is the
  restaurant, city and photo number, and nothing more.
- **Lightbox without jQuery**, replacing FooBox. It waits while FooBox is still
  active so two viewers never open on one click.
- **`[foogallery id]` fallback** for the September 2017 reviews that embed a
  gallery, registered only once FooGallery no longer registers it.
