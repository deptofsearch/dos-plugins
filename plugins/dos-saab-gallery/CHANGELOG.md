# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-saab-gallery-v<version>`.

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
