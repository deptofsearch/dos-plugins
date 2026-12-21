# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-city-search-v<version>`. There is no 1.2.0:
the updater work planned for it shipped inside 2.0.0.

## 2.3.0

- **Address suggestions can stay inside the site's area.** New setting "Suggest addresses only in
  this area" takes a map box (south, west, north, east). Google is asked with a location
  restriction, so it suggests nothing outside the box. Why: on a one-county site, suggestions from
  other states (Alhambra, IL) were noise, and a seller can't list there anyway. A box is the only
  shape Google takes for a hard limit, so a county's edges are approximate. For LA County it picks
  up some border towns in Orange and Ventura counties, which the site's ZIP check still catches.
- **"Only these states" now also hides suggestions from other states.** This is a client-side check
  on the suggestion text (", CA, USA"). It applies whether or not a box is set.
- The page config (`window.dosCitySearchCfg`) now carries `states` and `bounds` along with the
  browser key. It still never carries the server key.

## 2.2.1

- Address suggestions on other plugins' forms (FSBO Core's home value form) now need only a saved
  Google browser key. Before, they also needed "Search by" set to Address, so a site that keeps the
  homepage box as a city search got no suggestions on its value form. The box itself still follows
  "Search by".

## 2.2.0

Routing for a city split into neighbourhood pages, and a way to hand a picked street address to
another plugin's form. For Sale By Owner in Los Angeles asked for it: Google's locality for an
address in Silver Lake or Sherman Oaks is "Los Angeles", so 2.1.0 sent every City of LA address to
one page, and the site wants sellers' addresses to land in its home value tool, not only on a page.
All of it is off until chosen; a site that saves nothing behaves exactly as on 2.1.0.

- **Match addresses to: City first / Neighborhood first.** Neighborhood first tries Google's
  neighborhood, then sublocality, then the ZIP map, then the city names as before. An incorporated
  city (Santa Monica, Pasadena) has no neighbourhood page, so it still lands on its own page.
  The browser now sends the names with their types (`parts`), because the old list did not say
  which one was the neighbourhood; it still sends the list, so a 2.1.0 server keeps working.
- **ZIP map.** "90026 = silver-lake", one per line, for when Google names no neighbourhood or one
  with no page. A value matches a page slug, a slug plus a suffix (`silver-lake-california`), or a
  page's city name. Typed-in text has its ZIP read from the end. The settings page lists entries
  that match no page. Many ZIPs span two neighbourhoods; the map picks the main one, which is
  fine for routing.
- **Only these states.** Sites whose pages are City terms match by name only, so Glendale, AZ
  opened the Glendale, CA page. With a state list, an address known to be elsewhere has no page.
- **On a street address: go to its page / go to a form.** With a form page set (`/home-value/`),
  a street address picked from Google goes there and the address is carried in sessionStorage,
  never in the URL, so it stays out of server logs, analytics and referrers. A picked city,
  neighbourhood or ZIP still goes to its page. The log still records the page the address matched,
  so "searched, no page" stays a build list.
- **For other plugins.** `dos_city_search_enqueue_address()` loads the address script on a page
  without the box (false, and nothing loaded, when address mode is off).
  `window.dosCitySearch.attach( input, onPlace )` puts Google suggestions on any input with the
  same key, lazy load, session token and quiet fallback, and `window.dosCitySearch.takeHandoff()`
  returns the address the homepage box carried over (once, under 30 minutes old). A picked address
  fires `dos-city-search:place` (detail: street, unit, city, state, ZIP, place ID, parts); a
  listener on the box's form that calls `preventDefault()` takes it over. The data also carries
  `postal_city`, the mailing city from Google's formatted address ("North Hollywood"), because
  Google's locality there is "Los Angeles" and property lookups expect the postal name. The Google code stays in
  this one plugin. Only the browser key is put in the page, as before; never the server key.
- Enter on an open suggestion list now picks the highlighted suggestion in the keydown handler,
  so an attached input inside another form does not submit that form instead.

## 2.1.0

Address mode: the box can take a visitor's street address instead of a city, send them to
that city's page, and log every address searched. Real Estate Values Near Me asked for it so a
homeowner types where they live, not which market report they want, and so the site learns which
addresses and cities people look up.

- **Off until chosen.** Tools → City Search → Search by: City (as before) or Address. Address
  needs a Google browser key; without one the box stays a city search, so choosing the mode early
  breaks nothing. Open Houses In sites are untouched.
- **Suggestions.** Google Places Autocomplete (New), US only, street addresses, buildings, cities
  and ZIP codes, through the Maps JavaScript API loaded on first focus (no cost for visitors who
  never touch the box). Session tokens group a visitor's keystrokes with the one Place Details
  call (address components, formatted address, location: Essentials fields only) so they bill as
  one session. Suggestions show "Powered by Google", which Google requires when there is no map.
- **Routing.** The browser posts the parts to `POST /wp-json/dos-city-search/v1/lookup`. The server
  matches locality, then postal town, neighbourhood and township, against the page index by slug
  (`saint` folded to `st`, so Google's "Saint Paul" finds `st-paul-mn`) and by label. No page: the
  visitor is told so, with the "See every city" link. Typed text submitted without a suggestion is
  read as "…, City, ST 12345".
- **Fallback.** A bad key, a blocked script, or Google not answering within six seconds turns the
  box back into the city search, with the city placeholder. The lookup failing on a city-st site
  guesses the slug, as the city search already did.
- **Log.** Table `{prefix}dos_city_searches`, created on the first admin load or first write (no
  activation hook runs on updater installs). Each row: time, what was typed, address, street,
  unit, city, county, state, ZIP, coordinates, Google place ID, matched or not, page sent to, page
  searched from, referrer, and a 16-character salted hash of the IP (never the IP). At most 30
  logged lookups per visitor per ten minutes; past that the visitor is still sent on.
  Tools → City Search shows counts, the cities searched that have no page (what to build next),
  the most searched cities, the latest 50, and CSV downloads (cells starting = + - @ are quoted
  so a spreadsheet does not run them).
- **Google's terms decide what is kept.** Place IDs may be kept indefinitely; coordinates for 30
  days, so a daily job clears them. Address text from Places has no caching allowance, but the
  Geocoding API's does: with the optional server key, each row is re-read from the Geocoding API
  by place ID in the background and keeps that address. Without it, street, unit, ZIP and the full
  address of Places rows are cleared after 30 days; city, state and place ID stay. An optional
  retention period deletes whole rows after N days. Settings → Privacy gets suggested wording.

## 2.0.2

City Search now installs its own releases, with no click on any site.

The shared updater's opt-in to WordPress background auto-updates went into
the code on 2026-12-09, after 2.0.1 was tagged, so no site had it. This
release carries it. Nothing else changes. It has to be installed once the old
way; every release after that installs itself. A site that must hold back
sets `define( 'DOS_AUTO_UPDATE', false );` in wp-config.php.

## 2.0.1

A fresh install on an Open Houses In site now gets the open-house wording.
2.0.0 gave every fresh install the Real Estate Values Near Me copy ("Search
Home Values by City", "City, State (e.g. Kennewick, WA)"), and only sites
moving over from `dos-ohi-city-search` got the Open Houses In copy. The first
Open Houses In market installed fresh, openhousesinbayarea.com (2026-10-26),
showed the home-values box on its homepage.

- **Fresh install.** On a site running DoS Open Houses In Core (its
  `OHI\VERSION` constant is defined by `plugins_loaded`, before the City
  taxonomy registers at `init`) or with `ohi_city` already registered, the
  defaults take the Open Houses In heading, intro, placeholder and button, and
  its behaviour: City taxonomy source, every city on focus, no cap. The colours
  stay this plugin's neutral blue rather than the old plugin's orange: each
  market picks its own.
- **Repair.** A site 2.0.0 already set up that way (current settings, no
  `migrated_from`, no rv- classes, and the REVNM heading, intro and placeholder
  exactly as shipped) gets the open-house wording swapped in on its next load,
  and nothing else changes. Copy anyone has edited is never touched, and REVNM
  sites never match, because the check needs DoS Open Houses In Core or the
  City taxonomy.

## 2.0.0

One City Search for both market sites. Real Estate Values Near Me and Open
Houses In each had their own copy of this plugin (this one, and
`dos-ohi-city-search` 1.0.0), forked a year apart. They differed in where the
city list came from, how the box was placed, and what it was called, and every
fix had to be made twice and was usually made once. 2.0.0 is the two merged,
so a fix lands on both sites with one release and one update.

The differences are now settings, not forks:

- **Where the list comes from.** `City list comes from`: pages whose URL ends in
  a state code (the REVNM way, `kennewick-wa`), pages tagged with a City
  taxonomy (the Open Houses In way), or detect automatically, which uses the
  taxonomy when the site has it. Both build the same index: label, address and
  slug for each city, so everything downstream no longer cares.
- **Where it goes.** Automatic (after the opening section, else before the
  first H2, else after the first paragraph) or right after the section with a
  given class (REVNM's hero). Either way it is inserted once per request, and
  not at all if the page already holds a search box from any of the three
  plugins' class names.
- **How it looks.** The box now carries this plugin's own classes
  (`dos-city-search`, `dos-cs-*`) and its own CSS, with the background and
  button colour as settings. A site that styles its own box adds its classes in
  Extra classes, and the plugin steps back from the button's colours and the
  heading spacing so the two stylesheets do not fight. The plugin's CSS never
  names a site's classes.
- **How it is fed.** The address of the feed is always in the markup. Sites with
  200 cities or fewer also get the list inline, which saves the request; larger
  ones fetch it. The cap on suggestions and whether an empty box lists every
  city are settings too.

Shortcodes: `[dos_city_search]` is the name. `[revnm_city_search]` and
`[ohi_city_search]` still work, so content written for either plugin keeps
rendering.

The form now submits to the site's search when JavaScript is off, because the
Open Houses In form already did and a search box that does nothing is worse
than one that does something imperfect.

Two fixes came along because they were the Open Houses In plugin getting right
what this one got wrong. The index is now also rebuilt when a published page is
saved, so a renamed city shows up at once instead of up to 12 hours later (the
old rule only watched for a change of status). And on the taxonomy source it is
rebuilt when a page's city tag changes or a city is renamed or deleted.

The index changed shape (objects, not `"City, ST|slug"` strings), so it is
cached under a new key, `dos_city_search_index_v2`. The old
`revnm_city_index_v1` is never read; it expires on its own. The old feed,
`/wp-json/revnm/v1/cities`, still answers with the old strings, built from the
same index, because a page cached before the update may still be running the
old script. The new feed is `/wp-json/dos-city-search/v1/cities`. Both are
public and cacheable for an hour.

### Updater and name

The plugin updates itself from this repository's releases, like DoS Toolkit. It
carries the shared updater (`includes/class-dos-github-updater.php`, one copy
kept in `shared/` and checked byte-for-byte by a test) and the headers
WordPress needs to route updates to it: `Plugin URI` and `Update URI`. It looks
for tags `dos-city-search-v<version>` and the asset `dos-city-search.zip`, so
another plugin's release is never offered to it. It starts on load rather than
only in the admin, because WP-Cron runs the update check too. 1.1.1 does not
contain the updater, so this version has to be installed by hand once; after
that the site updates from the Plugins screen.

The plugin and its Tools page now read "DoS - City Search", matching the other
DoS plugins in the Plugins list. The menu entry stays "City Search".

### Migration

It runs on every load and writes only when the stored settings have no `schema`
key, so a current site pays one option read. There is deliberately no
activation hook: "Replace current with uploaded" and updater installs do not
fire one, and the sites that most need this are updated exactly those ways.

- **REVNM (settings exist, no `schema`).** If 1.x never saved a setting there are
  none to find, so the index meta 1.x left behind (fallback counts, no `source`)
  is the evidence instead, and the site is treated as REVNM with its defaults.
  Keeps the copy and the background
  colour, and sets the list source to URLs, placement to the hero class, and
  the section, form and button classes to `rv-sec rv-city-search`, `rv-search`
  and `rv-btn`, with no browse link. The box has the same classes, in the same
  place, with the same colour as before; the site's Additional CSS is untouched
  and still does the styling it did.
- **Open Houses In (no settings here, but `dos_ohi_cs_settings` exists, or the
  old plugin is active or left an index behind).**
  Copies the heading, intro, placeholder, button label, both colours and the
  homepage switch; uses the City taxonomy `ohi_city`, automatic placement and
  the `by-city` page for "See every city". It also keeps what the old plugin
  did without a setting: no cap on suggestions, and every city listed when the
  box is clicked. The settings record `migrated_from`, shown on the Tools page.
  The old plugin's options are never deleted, so reactivating it is a complete
  rollback.
- **Fresh install.** Neither plugin left anything: the defaults, with the source on automatic.

### Cutting Open Houses In over

1. Upload this version as a ZIP and activate it (the old plugin may still be
   active; the two do not clash).
2. The first request migrates the settings, and the first admin page load
   deactivates "DoS Open Houses In City Search" and says so in a notice. Until
   then the front end keeps showing the old plugin's box, so the homepage never
   has two.
3. Look at the homepage. Then delete the old plugin.

CSS written against the old `ohi-*` class names will no longer match; put those
classes into Extra classes if a site has any.

## 1.1.1 and earlier

Shipped before this repository, as a ZIP uploaded by hand. There is no history
here for those versions.
