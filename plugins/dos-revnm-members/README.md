# DoS REVNM Members

Real Estate Values Near Me: the member dashboard. Needs DoS Accounts.

## Set up, in this order

1. Install DoS Accounts, then this plugin, and set up DoS Accounts (see its
   README). Nothing on the public site changes yet.
2. Send city data from n8n (below) and check the dashboard.
3. Publish the account page, then turn on the switches under
   **Tools → REVNM Members**: the home value box on city pages, the homepage, the
   state pages, the city pages (for trial cities or all) and the monthly email.

## City data

`POST /wp-json/revnm/v1/city-data`, with an application password that can edit
others' pages, up to 50 cities a call:

```json
{ "items": [ { "pageId": 104, "snapshot": {}, "history": [], "sales90": [] } ] }
```

- `snapshot`: the pipeline's aggregates object (`reportDate`, `mode`, `capped`,
  `summary`, `sales90Buckets`).
- `history`: rows of `month`, `medianSalePrice`, `medianPricePerSqFt`,
  `countSold`. Merged by month, 24 kept.
- `sales90`: one list per sale: ZIP, type (`s`, `c` or `o`), sq ft, beds, date
  sold, days from listing to closing, price, last list price. No addresses.

Each part is optional. The answer says how many were saved and what was wrong
with the rest.

## The homepage

`includes/class-home-page.php` replaces the front page's content when it is shown: three tabs (own a
home, want to buy, follow a market), or a signed-in member's own numbers. The page itself is not
changed, so turning the switch off brings the old one back. The questions, explanations and city
pictures are read from the page, so edit them there. Someone who can edit pages can see it at
`/?revnm_home=1` before it is on.

## State pages

`includes/class-state-page.php` does the same for the state pages (`/washington/` and so on), with a report built from
the stored city data: the state's typical city, its busiest markets and a table of every city. The list of cities, and
which are smaller towns, is read from the page, after DoS Market Images has split it. Each state's rows are kept for an
hour, and dropped when one of its cities gets new numbers. Editors can see a page at `/washington/?revnm_state=1`
before the switch is on. Tests: `tests/test-revnm-state-page.php`.

## City pages

`includes/class-city-page.php` lays the saved city page (template v2) out in the same design when it is shown, for a list
of trial cities or for all of them. Everything on it still comes from the template, so change the words there. A new
section in the template shows up by itself, above Nearby cities. If the new layout would drop a number or a link, that
page keeps its old look (`City_Page::kept()`). Editors can see any city at `/seattle-wa/?revnm_city_page=1` before it is
on. Tests: `tests/test-revnm-city-page.php`.

## Market speed on city pages

`includes/class-city-speed.php` replaces the label n8n wrote into the page with the dashboard's (`Market::heat`) when the
page is shown. `add_filter( 'revnm_city_speed', '__return_false' );` shows the saved label again.

## Adding a home by address

Members type an address or paste a link to a listing (`includes/class-link.php`).
Needs DoS City Search, with a Google browser key for suggestions, and the n8n
workflow `REVNM v2 - Home Lookup`. Publish the workflow, then run its "Connect Site By
Hand" trigger once: it posts its webhook address to `revnm/v1/home-lookup`.
**Tools → REVNM Members** says whether it is on. Post an empty `url` to turn it
off; members then can't add a home until it is back.

## My next home

What the home a member wants costs in up to six cities, and the homes for sale that fit
(`includes/class-next-home.php`). It asks the n8n workflow `REVNM v2 - Home Match`, whose webhook
`revnm-home-match` sits beside the home lookup's, so it needs no setting of its own: publish both
workflows on the same n8n. One new city takes two to four calls to the listing feed. Answers are shared
between members, asked for again after two days and thrown away after 14.

The numbers are in `includes/class-market.php` and tested in
`tests/test-revnm-members-market.php`.

Releases are tagged `dos-revnm-members-v<version>` and publish `dos-revnm-members-<version>.zip`. The plugin
updates itself from them; see the repository README's Rollout section.
