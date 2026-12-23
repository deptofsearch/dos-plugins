# Changelog

Versions are the plugin's, tagged `dos-fsbo-core-v<version>`.

## 0.51.0

- **Homes by market speed.** A new page lists every home on the site by how fast homes like it are selling. Visitors
  filter to fast, balanced or slow markets, set a price range, and sort by fastest, slowest or newest. Each card shows
  its market and months of supply, the same figures as the home's own page. Previous and Next on a home's page follow
  this list too. The page is created as a draft: publish "Homes by Market Speed" to turn it on.
- A home with no analysis of its own (an owner listing) uses its whole ZIP's figure when another home there has one.
- `[fsbo_market_speed_button]` puts a button to the page anywhere, with live counts. It shows nothing until the page
  is published.

## 0.50.0

- **Go from one home to the next.** Every home page now has Previous and Next buttons at the top, with "Home 3 of 58"
  and a link back to the list, and a card for the next home at the bottom. The order follows the list the visitor
  came from: the home page, a city page, or either one with the price slider set. Visitors who arrive another way
  go through every home on the site.
- Homes added at the same moment now keep one fixed order in the grid.

## 0.49.1

- "Recent sales nearby" now sits on a pale blue panel with white cards, so it reads apart from the market numbers
  above it. Same on home pages, the home value tool and the seller dashboard.

## 0.49.0

- **Sellers choose which cities' news they see.** The city section of Real estate news is now "Your cities": a seller
  can add up to 10 of the site's cities and remove any of them. The choice is saved to their account, so it follows
  them to every device. Until they choose, it shows the cities of their own listings, as before. Cities with stories
  are listed first. City stories on the Overview card now follow the same choice.

## 0.48.1

- On Zillow homes, the note that the owner won't get the message now sits directly under the message box, above the
  save button.

## 0.48.0

- **"Interested in this home?" on Zillow homes.** A button near the top leads to a section that shows buyers how to
  reach the owner on Zillow: the phone number beside "Listed by: Property Owner", since Zillow's message form may go
  to a buyer's agent. The owner's number is never copied to this site.
- **Buyers can leave a message on a Zillow home.** The page, the email and the messages page all say the owner has
  not received it, and nobody contacts the owner about it. When the owner lists the home here and it is approved,
  the waiting messages move to their inbox and each buyer gets an email. Unclaimed ones are deleted after 180 days.
- **Listings, Waiting messages** shows what is waiting, and the review page says when approving a listing will
  deliver messages. Settings, FSBO, "Messages for Zillow homes" turns the form off.

## 0.47.0

- **Quiz stats.** Listings, Quiz stats shows how many visits opened, started and finished each quiz, the share
  that finished, where most people stop, how many reached each question and which results came up, for the last
  7, 30 or 90 days or all time. Only daily totals are kept: no answers, addresses or cookies. Visits by people
  who can edit the site, and bots, are not counted. Database version 11.
- **A better looking Seller Quizzes page.** Icons, a color for each stage of the sale, a banner on each open
  quiz and a clearer result. The page's opening line moved into `[fsbo_quizzes]`; a page nobody has edited is
  updated to match.

- **Quizzes on My Listings.** Someone not signed in sees the quiz cards under the login line. A seller gets a
  Quizzes tab and a card on the Overview. `#quizzes` on that page's address opens either one.
- **An invitation to create a free seller account** under every quiz result, for visitors who are not signed in.
  Signed-in sellers get a link back to My Listings. Quiz stats counts how many press the button.

## 0.46.0

- **One page for all the quizzes.** `[fsbo_quizzes]` shows a card for each quiz, and the one a visitor picks
  opens on the same page. Each has its own link, such as `/seller-quizzes/#quiz-price`.
- **The separate quiz pages from 0.45.0 go to the trash** on update, unless someone edited them. If any was
  public, the new Seller Quizzes page is public too, and the old addresses lead to it.
- **Settings, FSBO, Seller quizzes chooses which quizzes to offer.** The offer, disclosures and closing
  quizzes start unticked, for an attorney to review first.

## 0.45.0

- **Seven more seller quizzes**, each a public page that needs no account: Should I Sell Now or Wait?, Is My
  Asking Price Realistic?, Is My Home Ready to List?, Is This Buyer Serious?, How Strong Is This Offer?,
  Which Disclosures Might I Need? and Am I on Track to Close? `[fsbo_quiz name="price"]` shows one; the names
  are timing, price, ready, buyer, offer, disclosures and closing. The pages are created as drafts.
- **The last two describe California law and contract dates**, so they are offered only where the service
  area is California.
- **A result can lead to the next quiz** once that quiz's page is published.
- **Quiz leads** keeps one row per person and quiz and shows which quiz it was. For the disclosures and
  closing quizzes only the result is kept, not the answers. Unsubscribing covers every quiz. Database
  version 10.

## 0.44.0

- **New seller quiz, "Can I Do This Myself?"** `[fsbo_seller_quiz]` asks 11 questions, one at a time, and
  shows one of four results with a prep list matched to the answers. No email is needed to see it.
- **The list can be emailed.** The email form under the result is optional, with a separate, unticked box
  for occasional selling tips. The plugin doesn't send any tips itself; it records who agreed, and each
  such email carries an unsubscribe link.
- **Listings, Quiz leads** shows who asked for their result, what they need help with and whether they
  agreed to tips. Only the scored answers are kept: which legal situation someone ticked never leaves
  their browser. The privacy export and erase tools cover this list. Database version 9.
- **The page is created as a draft** on update, so nothing is public until an editor publishes it. The
  guides the results link to are under Settings, FSBO, Seller quiz.

## 0.43.1

- **The market-check email goes three times:** at day 30, day 45 and day 60 (the nudge days setting,
  then 15 and 30 days later), each once and within 6 days of its day, never more than one a day. The
  same rules as the day-30 email decide who gets it, so "Not now" (30 days) on the day-30 card also
  skips day 45. A listing already emailed by 0.43.0 doesn't get day 30 again. Requests from the later
  emails are recorded as `email_45_day` and `email_60_day`.
- **The email has a new layout.** A header with the site and address, tiles for the listing and the
  market, a box for recent sales, a panel with the "Talk to an agent" button, and a preview line for
  the inbox. Its plain-text version reads as before.

## 0.43.0

- **The 30-day card shows the market.** For a listing whose card shows: homes like it for sale in the
  ZIP, median asking price and days listed beside the seller's own, price cuts this week, and how
  many sold in the last 30 days. Only numbers that exist are shown. The card's button is now orange.
- **The same is emailed once, on day 30.** It goes to sellers whose market emails are on, between day
  30 and day 36, with a "Talk to an agent" button that opens the form, and the mailing address
  setting in its footer. Listings without a 5-digit ZIP, or already past that window, are not emailed.
- **The agent's email includes the summary** for requests made from the card or the email (new
  trigger `email_30_day`). The DoS Leads entry is unchanged. For sites using the agent webhook: those
  requests carry a `market` object when there is data.
- **Recent sales are stored per ZIP** (new table, facts only, deleted 120 days after the sale) through
  the new route `POST fsbo/v1/competition/sold`. Until something posts to it, the card and email show
  the homes for sale only. Database version 8.
- **Market emails can be turned off without signing in.** The day-30 email and the weekly competition
  email have a "Turn off market emails" link and the headers for a mail app's own unsubscribe button.
  Opening the link only asks; the button, or one-click unsubscribe, sets the listing's switch off.
- **Deleting the plugin with data removal on** now also drops the two weekly competition tables.

## 0.42.1

- **The no-listing agent request includes the home's address.** A request made from step 1 of a new
  listing now sends the street and unit typed there, with the city, state and ZIP. The email shows
  them as one "Address:" line and uses the address as its subject; without a street it reads as
  before. The request form shows "Address" once a street is typed.
- **For sites using the agent webhook:** these requests now carry `address` too (empty when no street
  was typed). The DoS Leads entry is unchanged: city, state and ZIP only, never a street.

## 0.42.0

- **A seller can ask for a listing agent before any listing exists.** "Talk to an agent" is now at
  the top of the first step of a new listing, on the Overview banner, and on My listings while it is
  empty (sellers with only sold homes see it on the Overview). Pressing it does not save the step.
  The request carries the seller's name, email, phone and, if typed, city, state and ZIP; never a
  street address.
- **One request per 30 days, carried to the listing.** A listing added within 30 days of that request
  shows "Agent request sent" instead of the button. Once a seller has a listing that isn't sold,
  requests are made from the listing as before.
- **Guards.** Such requests are limited to 3 a day from one connection, both kinds of request are
  protected against a double submit, and admins and moderators don't get the no-listing button.
  The Review page lists recent requests with no listing, with whether the email went.
- **The request email says "Status: No active listing".** For sites using the agent webhook: these
  requests send the same `fsbo.agent_request` event without the listing fields (`address`, `price`,
  `listing_url`, `status`, `days_live`, `views`, `views_7d`, `threads`, `showings`, `groups`,
  `offers`), with `listing_status` set to `none` and with `city`, `state` and `zip` added (empty
  when not given). The DoS Leads entry likewise has no `listing_id`.

## 0.41.2

- **My listings shows "Talk to an agent" once per listing.** The banner copy is gone on that page,
  since each listing row already has its own button right below. Every other page keeps the
  banner button.

## 0.41.1

- **"Talk to an agent" is orange everywhere**: in the banners, on listing rows and at the top of the
  listing editor. It uses the site orange (the My Listings menu tab), so it no longer blends into
  the navy banner. A site can change it with `--fsbo-agent-color`.

## 0.41.0

- **"Talk to an agent" is now a button, and it follows the seller around the dashboard.** It sits to
  the right of each listing in My listings, in the blue banner on every dashboard page, and at the
  top of the listing editor on each step (saving what's typed first). It replaces the old "Get help
  from a listing agent" text link. With more than one listing, the form asks which one.
- **After a request, a short note says when it was sent**, in place of the button, for the next
  30 days. Sellers with no listings, or only sold ones, don't see either. The Overview's 30-day and
  market cards are unchanged.

## 0.40.0

- **A seller can ask for a listing agent at any point, not only once live.** The "Get help from a
  listing agent" link now shows for every listing that isn't marked sold, under each listing in My
  listings (no longer only alongside the activity panel) and in Seller resources. The 30-day card
  on the Overview is unchanged, and so are the consent box and the limits.
- **The request email says more and prints less.** A listing that isn't live shows its status (for
  example "Draft (not live yet)") instead of a days-live count, which could read in the thousands;
  an empty address or price is left out; the listing link is only there once the listing has a
  public page; and a new line says what led to the request.
- **New: market prompts.** When the weekly competition check finds that a home like the seller's
  has just come on the market, or come off it, the Overview shows a short card offering an agent,
  and the weekly competition email adds a line and a button. At most one a week per listing; none
  within 30 days of a request, while an offer is open, or after "Don't show again". "Not now" hides
  that week's card, and while it shows it replaces that listing's 30-day card. Market prompts need a
  property type plus beds or size on the listing, and stop once it is under contract.
- **A week where a similar home only left the market now sends a short weekly email** to sellers who
  have that email on, when a prompt is due. Still no more than one such email a week.
- The email's button keeps working when the seller has to sign in first.
- A weekly check that posts the most homes it accepts for one ZIP (500) no longer marks any home as
  gone, since the list may have been cut off.
- **Agent webhook:** the payload gains `listing_status` and `trigger`, and `listing_url` is now empty
  for a listing that isn't live.
- The lead ledger copy (when DoS Leads is active) also records the listing's status and what led to
  the request. Still no street address or listing URL.

## 0.39.0

- **Listing agent requests also go to the lead ledger when DoS Leads is active.** Each request is
  queued once, under its own request ID, with the seller's contact details, the consent they gave
  and facts about the listing; never the activity notes, buyer messages or the street address (the
  listing goes by its ID, since listing URLs are built from the address). Without DoS Leads nothing
  changes. The email and the optional webhook are exactly as before, so both can run side by side
  while the ledger is checked against the emails.

## 0.38.1

- No personal names in the plugin's files. A plugin's changelog, readme and
  other files are publicly readable on the site under /wp-content/plugins/, so
  decisions are now credited to Department of Search LLC. This release also
  carries the same change to older comments from PR #110. Nothing else changes.

## 0.38.0

- **Every home value lookup is now counted, including repeats.** When the site answers an address
  lookup on its own (from its 30-day cache, a Zillow home it already holds, or an owner listing), it
  now sends a short "seen" note to the home value workflow without waiting for a reply. Before,
  only lookups that called the API reached n8n, so a repeat visit to the same address was missed.
  Why: Department of Search LLC ranks addresses by how often they're looked up, as a sign the owner may sell. These
  notes go only to the existing n8n workflow (Department of Search LLC's decision, 2026-12-21). They cost no API
  calls, and the visitor is never slowed down.
- **Every call to the home value workflow now names the site** (`site`, the host name). This lets one n8n
  address table serve several FSBO sites.

## 0.37.0

- **The weekly "Your competition" email is now formatted.** It's an HTML email in the site's colors,
  with a navy header, three counts (homes like yours, new this week, price cuts), the new homes and
  price cuts as rows with "By owner" and "Down x%" tags, and an orange button to the dashboard. A
  plain-text copy rides along for mail apps that don't show HTML. It is still facts only: no
  street, photo or link to another site.

## 0.36.0

- **Address suggestions in the listing editor.** On My listings, the Location step's Street address
  box now shows Google suggestions as the seller types (through DoS - City Search 2.2.1+, when a
  Google browser key is saved). Picking one fills the unit, city (the matching city on the list, or
  "Another city" with the name), state and ZIP; every field can still be changed. A live listing's
  address stays locked, so no suggestions there. Without City Search or a key the box stays plain.

## 0.35.0

- **"Your competition" on the seller's dashboard.** For a listing that is live or not listed yet,
  a card shows the other homes for sale in its ZIP from a weekly check: how many are like the
  seller's (same kind of home, beds within one, size within 30%; the whole ZIP when fewer than 3),
  how many are new this week and how many cut their price, median asking and days listed, a
  12-week bar chart of homes for sale, and up to 10 homes (beds, baths, sq ft, asking, $/sq ft,
  days listed, New / Cut x% / By owner tags). The seller's own home is left out when it has a
  Zillow twin. Facts only: no street, photo or link is stored or shown, and only the seller sees it.
- **Weekly email:** new homes like the seller's and price cuts since the last email, sent only when
  there is something new. On by default once the listing is live, off before it is listed; a
  checkbox on the card switches it. Switching it on starts from that moment, so there's no backlog.
- **For the weekly workflow** (n8n "FSBO - ZIP Competition Watch", signed in as an administrator):
  `GET fsbo/v1/competition/zips` lists the ZIPs to check (ZIPs only, never addresses).
  `POST fsbo/v1/competition/rows` takes one ZIP's homes in one request (`zip`, `complete`,
  `rows[]` of zpid, ptype, beds, baths, sqft, price, byOwner, listedAt; up to 500); anything else
  in a row is dropped. With `complete`, homes not reported are marked gone and the week's count is
  saved. The first check of a ZIP is the baseline, so its homes aren't called new.
  `POST fsbo/v1/competition/done` sends the weekly emails five minutes later.
- New tables `fsbo_zip_listings` and `fsbo_zip_weeks` (database version 7). Homes gone for 30 days
  and weeks older than 26 are deleted by the daily cleanup.

## 0.34.0

- **"If you listed today."** The home value result, the not-found result and the seller's analysis
  card get a report under "How fast homes like this are selling":
  - *Likely time to sell:* the median days from listing to closing for similar homes and the middle
    half ("most took 21 to 103 days"), hidden under 5 sales. Closing includes escrow, and it says so.
  - *Which way the market is heading:* sales in three 30-day periods, oldest on the left, with
    "Demand rising / cooling / Steady / Mixed signals", or "Not enough sales to call a trend" under 8.
    The newest bar is drawn hollow because recent sales are recorded late.
  - *Your competition:* similar homes for sale (agent-listed and by owner) at the first level with
    3 or more, how many are new this week, the asking range, median, $/sq ft, where the estimate
    sits among them (below most / in the middle / above most: a description, never pricing
    advice), days listed and how many for 60 days or more, with the date of the data. The seller's
    own card also lists up to 10 of them: beds, baths, sq ft, asking, $/sq ft, days listed. Never a
    street, a photo or a link, and visitors see only the totals.
  - Wording: "an estimate from recent sales and listings of similar homes, not an appraisal or a
    pricing recommendation." No Zestimate anywhere.
- The numbers come from the "Add Report" node of the n8n "FSBO - Home Value" workflow, from comp
  rows it already stores: no new API calls. An analysis saved before this version has none of the
  fields and shows exactly as before.
- Sale-to-list is left out: the sold rows carry no list price, and getting one would cost an API
  call per sold home.
- **Net proceeds instead of an equity card.** On the dashboard the calculator starts at the
  listing's asking price, and the mortgage payoff is remembered in the seller's browser only, per
  listing. It is never sent to the site, so no admin screen or export can show it.

## 0.33.0

- **Google address suggestions on the home value forms.** When DoS - City Search 2.2.0 or later is
  active with address mode on, the street field of `[fsbo_home_value]` and of the homepage's
  compact form suggests addresses, and picking one fills street, unit, city and ZIP. Clean
  addresses mean fewer "not found" lookups, each of which costs a RapidAPI call. The city filled in
  is the mailing city ("North Hollywood"), not Google's locality ("Los Angeles"), because that is
  what the lookup matches. A pick never starts an estimate by itself; the visitor presses the button.
- **Handoff from the City Search box.** With City Search's "On a street address" set to the home
  value page, the address the visitor picked on the homepage is filled in here and the estimate
  starts, as a prefilled visit from this site already did (Turnstile on: the visitor presses the
  button). The address comes over in sessionStorage, never in the URL.
- City Search owns the Google key, the script, billing sessions and the fallback. This plugin has
  no Google code; without City Search, or with its address mode off, nothing changes.

## 0.32.0

- Moved into the dos-plugins repository so it is released and updated like
  every other DoS plugin. Until now it only existed as ZIPs built by hand and
  uploaded in wp-admin on each site.
- Ships the shared GitHub updater: sites find new releases on their own and,
  through the updater's auto-update opt-in, install them without a click.
  `define( 'DOS_AUTO_UPDATE', false );` in wp-config.php holds a site back.
- No behaviour change otherwise. The code is 0.31.0 as live on
  forsalebyownerinlosangeles.com. History before this version was kept in the
  project's local build notes, not here.

The first install of 0.32.0 on a site is a manual upload of the release's
`dos-fsbo-core.zip` over 0.31.0 (settings and data are kept). Every release
after that arrives by itself.
