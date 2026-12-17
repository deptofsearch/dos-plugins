=== DoS SAAB Gallery ===
Contributors: departmentofsearch
Requires at least: 6.6
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 0.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

shotandabeer.com photo galleries: a gallery per restaurant, a searchable gallery index, a light lightbox, and an importer that brings the FooGallery album over at the same addresses.

== Description ==

Replaces FooGallery and FooBox on shotandabeer.com.

* **Galleries** (Photo galleries in the admin menu): one per restaurant, an ordered list of Media Library photos. No image is copied or re-cropped.
* **Gallery pages** at /photo-galleries/gallery/<slug>/, the same addresses FooGallery's album used, with a real title ("Bookwalter photos, Richland"), links to the review and the restaurant page, a masonry grid with WordPress's own image sizes, and ImageGallery schema.
* **Gallery index** on the Photo Galleries page: cards with a cover, city and photo count, a search box and city and cuisine filters. Galleries outside the Tri-Cities group under "Out of town".
* **Lightbox**: swipe, arrow keys, double-tap zoom, and a shareable address for each photo (#photo-12). Optional for linked photos in posts, where it replaces FooBox.
* **[saab_gallery slug="bookwalter" limit="12"]** embeds a gallery in a post. Once FooGallery is gone, the old **[foogallery id="…"]** shortcodes keep working.

Alt text is the photo's own alt text when it has one, otherwise only the restaurant, city and photo number. Nothing guesses what food is in a photo.

== Switching over ==

1. Settings → SAAB Gallery → **Dry run**. Check the table: every gallery, its address, photo count and the restaurant page it matched.
2. **Import for real** (allowed within 24 hours of a dry run of the same plan).
3. Open a few galleries with their "View" link and the **Preview the gallery index** button. Only editors can see them while the switch is off.
4. Tick **Serve the photo galleries from this plugin** and save.
5. Deactivate FooGallery and FooBox; tick **Lightbox in posts**.
6. After 30 days with no problems, delete FooGallery and FooBox.

Untick the switch at any point before step 6 and FooGallery answers again.

== Changelog ==

= 0.3.1 =
* No plugin file names a person. Nothing else changes.

= 0.3.0 =
* Needs a decision lists galleries that may be the same place, with merge buttons. Merged galleries keep their old address working.

= 0.2.1 =
* The Media Library scan no longer stops after 6,000 images.

= 0.2.0 =
* Autofill: Media Library photos go in the gallery their title, file name or review points to; new uploads too (setting).
* Photo galleries > Needs a decision: photos and galleries that fit more than one restaurant, with a button per choice.
* Media Library scan with a dry run first.

= 0.1.2 =
* Old [foogallery] shortcodes show their photos again when the gallery was imported as a draft (the Maple Counter Cafe review and the Bloody Marys page).

= 0.1.1 =
* Restaurant pages are matched on their fuller names ("Bin 20" finds "Bin No. 20 Wine Bar & Restaurant"). Names that fit two pages are left for you to pick.
* Galleries that are not in the FooGallery album import as drafts.

= 0.1.0 =
* First release: gallery post type, FooGallery importer, gallery pages, index, lightbox, shortcodes.
