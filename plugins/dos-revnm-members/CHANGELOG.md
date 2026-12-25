# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-revnm-members-v<version>`.

## 0.20.0

City pages in the homepage's design. Off until they are switched on, for a list of trial cities or for all of them.

- **Why:** the owner asked for the new design on city pages too. They already hold what people search for, so this
  only rearranges them: the same address, headings, sentences, figures and links.
- **Nothing is re-rendered or edited.** The page is read and laid out again when it is shown, after the plugins that
  change it on the way out, so switching it off brings the old look back at once.
- **A page that would lose a number or a link is shown the old way.** About 3,000 pages go through this and nobody can
  look at all of them, so each one is compared with its old self as it is shown.
- **Trial cities first.** Google traffic is recovering, so a few cities can run for a couple of weeks before the rest.
- The address box moves from under the headline figures to the top. Market speed joins those figures, and "Median days
  to close" is left out of them when it isn't known.
- Tables put the price first and the number of homes last. Summaries in the news box are folded under their headlines.

## 0.19.0

State pages in the homepage's design. Off until they are switched on.

- **Why:** a state page was a list of links with no main heading, and only Washington, Oregon and California showed
  prices, from a monthly roundup that could be six weeks old. The owner asked for the homepage's design there too.
- **Every state gets the same report,** worked out from the numbers its city pages already show: the typical city, how
  many homes sold, the busiest markets, and a table of every city with its price and market speed.
- **Asking prices are never mixed with sale prices.** Where most of a state's cities only have homes for sale, the page
  says "asking price" throughout. A city of the other kind is marked in the table and left out of the state's figures.
- **The state is described only when five or more cities have numbers** from about the same weeks. The highest and lowest
  city need 20 homes behind them, because a handful of sales can make any town look cheapest.
- **A count that our source cut short is shown as "3,000+".** It leads the table, because only the biggest cities hit that limit.
- **The page itself is not edited.** The cities, and which are smaller towns, are read out of it, so DoS Market Images
  still decides which links Google sees first. On the three roundup states the live numbers take the roundup's place.
- The box of tabs is the homepage's own, with "Find a city" first and only that state's cities offered. Members keep the
  page, and the other two tabs lead to their dashboard. Sign-ups are counted as state_own and state_buy.
- GET revnm/v1/city-names takes an optional two-letter `state`.
- Tools → REVNM Members has the switch, and previews that only editors can open.

## 0.18.2

- **Fixed:** on the homepage, address suggestions opened behind the section below on a wide screen.
- **Fixed:** the homepage gave two counts for one city and month (1,476 and 1,459). Both now leave out transfers at a
  token price, as the dashboard does.

## 0.18.1

- **Fixed:** the homepage's city search asks `revnm/v1/city-names`. 0.18.0 used `revnm/v1/cities`, which DoS City
  Search already answers with its whole list for pages saved before its 2.0.0. The newer route answered first, so
  city search on those saved pages would have stopped working.

## 0.18.0

A homepage built around why someone came. Off until it is switched on.

- **Why:** the old homepage was mostly article categories, all ten of its article cards were about one city, and
  its address box led to a city report instead of a home's value range. The owner chose this layout from four.
- **Three tabs: I own a home, I want to buy, I follow a market.** Each leads to its own part of the dashboard. The
  first two ask for an email before anything is looked up, for the same reason as on city pages. City reports stay
  open to everybody.
- **A home described under "I want to buy" is saved after sign-in,** with the city. Someone who already saved one
  gets the form to check first, so an old answer is never replaced without them seeing it.
- **Members see their own home and city there** instead of the tabs.
- **The page itself is not edited.** The new layout takes the place of its content when it is shown, and reads the
  cities, the questions and the explanations from it. Switching it off brings the old homepage back.
- **A city's numbers show only when they are whole:** sold homes, not asking prices, and no count that was cut off.
  Other cities are plain links. The sample home is labeled "Example".
- Tools → REVNM Members has the switch and a preview that only editors can open. Sign-ups from the two tabs are
  counted separately, and searched addresses still go to DoS City Search's log.
- New public route: GET revnm/v1/cities?q= gives the names and addresses of city pages.

## 0.17.0

The weekly member report (DoS Accounts 0.5.0) says what members track.

- **Why:** the owner asked for a report on registered users. Sign-ups alone don't say whether the dashboard is used.
- Adds how many members follow a city or track a home, the most-followed cities, and the names of the sign-up
  buttons. Its link opens Tools → REVNM Members.
- **No answers and no likely-seller labels,** not even as counts: the owner decided answers stay on the site, and the
  labels are worked out from them.

## 0.16.0

City pages label market speed by the dashboard's rule.

- **Why:** the public page compared the last 30 days with two months earlier, so the usual winter slowdown made
  about three labeled cities in four "Cooling" in December 2026. The dashboard compares a city with the rest of
  its state, so the two could disagree about the same city. The owner asked for the dashboard's rule on both.
- **Done when a page is shown,** by the same function the dashboard uses. No page is re-rendered, and there is
  no second copy of the rule to keep in step.
- **All four places change together:** the market speed card, the line under "What stands out", the FAQ answer
  and the FAQ schema. The card now says why, with the city's change next to the state's.
- **No label when it can't be judged** (too few sales, or too few cities in the state with recent numbers). The
  card says so, and the other places leave it out.
- Colors match the dashboard: orange for heating up, blue for cooling. They come from DoS REVNM Styles 0.4.1.
- Off without a release: `add_filter( 'revnm_city_speed', '__return_false' );`

## 0.15.1

The members list and its download show the email of a member account that belongs to staff.

- **Why:** DoS Accounts 0.4.0 gives staff a member account with no email of its own, so the column was empty.

## 0.15.0

Ways in: a header button, a box on city pages that starts with the visitor's address, and a count of which
one people use. Needs DoS Accounts 0.3.0; with an older one the new parts stay off.

- **Why:** the dashboard was live, but no page on the site led to it.
- **City pages ask for the address first,** then the email. The owner chose this over asking people to follow
  the city: someone reading what homes sell for there mostly wants to know about one of them. Following is a
  small link underneath for people without a home there.
- **The home is looked up only after sign-in.** Lookups cost money and are limited to 100 a day for the site,
  so a visitor who types an address and leaves costs nothing.
- **Members see their own version:** their home's range, what changed in a city they follow, or a one-tap
  button to follow it.
- **An address picked in the homepage search comes along** to the city page, so nobody types it twice. It
  stays in the visitor's own browser for 30 minutes at most and is never in a web address or in analytics.
- **Nothing is locked.** Every number a visitor could read before is still there without an account.
- Tools > REVNM Members shows where sign-ups came from. Google Analytics, where the site has it, gets the
  steps in between with the button's name and nothing about the person.
- The box is off until it is switched on, as before.

## 0.14.0

A poster drawing on each home for sale in My next home, and color on Your info.

- **Why:** the owner wanted thumbnails on the listings in the site's own WPA poster style, since listing photos
  are left out on purpose.
- Twelve drawings in `assets/posters`, two for each kind: a house from before 1946, 1946 to 1979, 1980 to 2009
  and 2010 on, a townhome and a condo. They take turns down the list, so the same one isn't on every card.
- Every one is labelled "Illustration", so it can't pass for a picture of the home on the card.
- A home whose type the feed doesn't name gets the type the member asked for, if they asked for just one, or no
  poster. A drawing of the wrong kind of home is worse than none.
- The drawings ship in the plugin, so a cleanup of the media library can't blank the cards.
- Needs the `REVNM v2 - Home Match` workflow to send each home's `type`. Until it does, only searches for a
  single type show posters.
- **Your info has color.** The owner found the page too white. Each group has its own pale color from the
  site's palette: blue for plans, green for buying, orange for selling. The answers stay white on it, so they
  read as things to tap, and a chosen one is still blue.
- The answer buttons no longer pick up the theme's capitals and wide letter spacing, on every tab.

## 0.13.0

A new tab, My next home, and a fuller Your info.

- **Why:** the owner wanted members to describe the home they'd like to find, with everything the listing data
  can really search on. The hook is what that home costs and how fast it sells from one city to the next.
- **My next home:** price, size, type, beds, baths, year built, lot and four must-haves, compared in up to six
  cities. A price chart puts every city on one scale with the member's price range behind it, then each city
  has a card. The owner picked this look from three.
- **Homes for sale that fit**, one city at a time, each with a button to its Zillow page. The owner asked for
  it after seeing the same on another site. No listing photos: they belong to photographers and
  listing services, and the owner chose to leave them out. The brokerage is named, as listing services ask.
- Only details that proved right are offered. Each was checked against property records. The basement filter
  returned homes recorded as "No Basement", and HOA fees, views and parking are ignored or hardly ever filled
  in. The feed can also leave out communities for people 55 and over: that is about age, so it is never offered.
- Price is not part of the search. A new price range costs nothing, and members who want the same kind of home
  share one answer. An answer is asked for again after two days, because homes for sale go fast, and the old
  numbers stay up meanwhile. At most 30 new city searches a member and 150 for the site a day.
- Where sale prices are private, or too few homes like it sold, asking prices stand in and say so.
- **Your info** was one or two select boxes. It is now every question that fits, in three groups, answered with
  a tap and cleared with another. New questions: what brings them here, what matters most when selling, why
  they are buying, whether it is their first home, how they'd pay, whether they must sell first and whether
  they have an agent. The price range question is gone, because the home they want has it.
- Describing a home counts as a buyer on the admin list, which has a column for it. It is in the member's data
  download and goes when they clear it or delete the account.
- Needs the n8n workflow `REVNM v2 - Home Match`. Until it is published, the form saves and each city says its
  numbers can't be had right now.

## 0.12.0

My cities has a card for each city and a button that stands out.

- **Why:** the owner found the page bland and the "Follow a city" button easy to miss, and picked this look
  from three.
- Each city is its own card with the blue top edge its Overview card has. "Follow a city" is solid blue with a
  plus sign. City names and "Sold, 30 days" fit on one line.
- Seattle's line said 515 on the last bar and 516 in "Sold, 30 days". The price ranges leave out transfers at
  a token price and the city's own count did not. Every count of the last 30 days now comes from the ranges,
  where a city has them.

## 0.11.0

A city shows its market speed and which way it is heading, not days to close.

- **Why:** the owner asked for market speed with an arrow or color for heating up or cooling, and how fast.
  Days to close was missing for many cities and jumped around in the rest.
- The speed is homes sold a day over the last 30 days. Five steps say where it is heading: Cooling fast,
  Cooling, Steady, Heating up, Heating up fast, each with an arrow, a color and a five-step meter.
- **Each city is compared with the rest of its state over the same weeks.** Sales slow down every winter and
  the newest ones take weeks to be recorded, so against its own last month three cities in four would read
  "Cooling" in December. The gap to the state is what is the city's own. 5% is a move, 15% is a fast one.
- A move also has to be more than chance for that many sales, and needs 30 of them. Small cities would
  otherwise swing between hot and cold every week. The card says so when that is the reason for "Steady".
- Without at least five other cities in the state with numbers from about the same time, the speed shows
  alone, with no direction.
- Price ranges use the same rule, and the monthly email says the speed and direction in words.
- Cities where only homes for sale are known keep days listed.

## 0.10.0

The pipeline can ask which cities members follow, so those refresh every week.

- **Why:** a city's numbers were up to three months old, because every page waits its turn. The owner wants
  followed cities refreshed weekly.
- `GET revnm/v1/followed-cities` answers with page IDs only, to the same user that may send city data. It
  never says who follows a city or how many do, so members' choices stay on the site.

## 0.9.0

My cities is a list that opens in place, with each city's numbers on its line.

- **Why:** the owner asked for the same cleanup the Overview had. Every city was a full report, one under
  another, with the follow form always on top.
- Each line has what the city's Overview card has: median and its change, three months of sales, homes sold,
  days to close and price per square foot. Opening it shows the rest. An only city, one just followed and one
  picked on the Overview open themselves.
- "Follow a city" is a button that opens the form, like "Add a home".
- "Compare side by side" is gone, because the lines line up the same numbers.
- An open city no longer repeats the figures on its line. ZIP codes, bedrooms and home types share one bar
  list with a switch, in place of three sections of cards.
- Where a city has price ranges, its bars use the same count as the "All prices" range, so they can't differ.

## 0.8.0

The Overview shows the numbers themselves instead of links to them.

- **Why:** the owner asked for it. "Kennewick has new numbers since your last visit" was a line to click,
  not something to read.
- Every tracked home is there: the first one large, with its range and market gauge, the others as small
  cards. Every followed city has a card with its median, what moved since the last numbers and three months
  of sales. "New numbers" is a tag on the city's card now.
- A whole card opens its home or city, already open or scrolled to on its own tab.
- News shows its summary. Page titles lose the site branding after a bar.
- "Next for you" and "More to read" are gone. An account with no home or city gets a box with a button
  in that place.
- The advice to get a CMA stays under the homes.

## 0.7.0

My homes with two or more homes is now a list.

- **Why:** each home's card is about two screens tall, so with several homes the owner couldn't see them
  together. The owner picked this from three layouts.
- Each home is one line: name, city, market speed and value range. Opening a line shows the same details as
  before, right under it. Lines start closed, except a home that was just added.
- More than one can be open at a time, so two homes can be compared. The tab remembers which are open
  after a change or a removal.
- A single home still shows as a full card.

## 0.6.1

- **A little more color on a followed city, to tell the figures apart (the owner's ask).** Sales, pace,
  days and price per square foot each have a color, and so do the ZIP, bedroom and home type sections.
  All of them come from DoS REVNM Styles' tokens. The trend word keeps its own colors and arrow.

## 0.6.0

Market speed by price range on a followed city.

- **Why:** the owner asked for it, with a set of ranges for one market, and for other markets to get
  ranges that fit their own prices. The pipeline picks a city's ranges once and sends the same ones each
  month, so a member can compare over time. This plugin shows whatever ranges it is sent.
- **Every figure in the section covers the same 90 days**, all prices included, so a range can be
  compared with the city. Where the feed doesn't reach back 90 days it is the last 30, and says so.
- **A range with fewer than five sales shows only its count.** The trend still needs eight.
- **A pace between one a day and one a week reads as sales a week.** 62 and 92 sales in 90 days both
  rounded to "1 a day", which hid the difference between two ranges.
- **The open range at the top shows only when something sold there.**
- `POST revnm/v1/city-data` reads an optional `prices` snapshot field. Without it the card is as before,
  and a re-send for the same date that lacks it keeps the ranges already stored.

## 0.5.0

A followed city looks like a home's value card.

- **Why:** the owner asked for the city numbers to be styled like the address reports. The typical price
  sits in the same band, with the typical home as chips, market speed beside the figures, and prices by
  ZIP code, bedrooms and type as cards. The Overview card uses the same band.
- **No fast, balanced or slow gauge for a city.** It needs months of supply, which needs both sales and
  homes for sale. The stored city numbers hold only one of the two, so the card shows the sales trend
  instead of guessing.
- **Figures the feed cut off are left out.** The feed stops at a set number of homes. For the biggest
  cities the count, pace and days would be wrong, so they are hidden and the card says what the price is
  based on. Months only partly covered are not added to the history.
- **Token prices are dropped.** Transfers recorded at a few dollars can pull a ZIP code's or a month's
  median far from what homes there sell for. A median that disagrees with its own size and price per
  square foot by more than double is not stored.
- `POST revnm/v1/city-data` reads four more snapshot fields: `zips`, `beds`, `listings` and
  `coverageStart`. All are optional.

## 0.4.1

Says what a value range can't see, and what to do about it.

- **Wide ranges are explained.** When the range spans 25% or more of its middle, the card lists what
  records don't show: the exterior, the interior, the yard, and the setting (a busy road or a
  cul-de-sac, a highway or freeway next door). The owner asked for it. The setting stays about the road
  and the property, never the neighborhood or the people in it.
- **Every value comes with the same advice:** get a comparative market analysis from an experienced real
  estate professional before buying or selling. On the card (also when there is no range), on Overview
  and in the monthly email. It names no agent.

## 0.4.0

A home's value comes from sales like it, and shows the sales behind it.

- **Why:** the range was the home's size times the city's median price per square foot, plus and minus
  10%. Checked against a year of sales in one city, it was off by a median 14%, and only 35% of homes
  sold inside it. The text said "sales of similar homes" when it had used the whole city.
- **Method:** the same one as the For Sale By Owner sites, through the same n8n service: sales near the
  home and like it, each adjusted for size, bathrooms, age, lot and time. On 48 sold homes in one ZIP
  it was off by a median 5%, and 73% were within 10%.
- **The range is wider than the service's own,** which is the middle half of the adjusted prices and
  caught half of the test sales. Ours runs from the 15th to the 85th percentile, 10% to 20% each side
  of the middle, and caught 79%.
- **No citywide fallback.** Fewer than three usable sales, or a state that keeps sale prices private,
  means no range, and the card says why.
- **The card** shows the range in a band with its confidence and reasons, the facts used, months of
  supply and pace, and the sales. "If you listed today" has the time to sell, the direction and the
  competing homes.
- **No street addresses,** for sold or competing homes. They are dropped before anything is stored.
- **Stored with the home** and renewed after 30 days, by a visit or by the daily job, so the monthly
  email is current. Members with the same property share one. At most 60 a day site-wide.
- **Needs** the Home Lookup workflow version that answers `want: value`.

## 0.3.0

Adding a home takes an address or a link to its listing, and nothing else.

- **The details boxes are gone:** home type, size, bedrooms, bathrooms, year, ZIP and city all come
  from the property records. The owner asked for fewer options, so there is no "by hand" way in any
  more. A home the records don't have, or list without a living area, can't be added.
- **Paste a link.** Zillow, Redfin, Homes.com, Realtor.com and most local sites write the address (or
  Zillow's property ID) in the link, so the page is never opened. Other sites' pages are opened once
  and only an address is read. The facts still come from the property lookup, so every home has the
  same ones. Big listing sites are never opened, and links are not stored.
- **Opening links is guarded,** because a member chooses them: public servers only, connected to the IP
  that was checked, redirects checked one by one, and nothing from the page is shown.
- **The member confirms.** What the lookup found is shown under "Is this the right home?" before
  anything is saved.
- **A full address can be typed** without picking a suggestion, so a Google outage doesn't stop anyone.
- **No equity tracker.** Its boxes (year bought, price paid, loan, rent) were removed, so the figures
  are no longer shown. Numbers members had already saved stay with the home, in "Download my data",
  until they remove it.
- **Changing a home** changes only its name and what it is to them.
- **Needs the lookup.** Without the n8n workflow, the tab says a home can't be added right now.

## 0.2.0

Members add a home by typing its address.

- **Address first.** The form asks for the address with Google's suggestions (DoS City Search's key
  and script). One property lookup then fills in the size, beds, baths and year, so most members only
  say what the home is to them. "Enter the details by hand" stays for homes the records don't have.
- **The lookup has to match.** The feed answers a wrong address with its nearest guess, so the house
  number, ZIP and unit are compared before anything is shown. A building with units asks which one.
- **No shared secret.** The site sends n8n a random one-time ID, and n8n reads the address back with
  its WordPress login. A made-up ID finds nothing and costs no lookup.
- **What is kept:** the address as the property records write it, its property ID and Google's place
  ID. Not Google's address text, which its terms don't allow keeping. The feed's own value estimate
  is never read.
- **Limits:** 5 lookups a day and 20 in 30 days per member, 100 a day for the site, and none for 6
  hours when the shared data plan runs low. A repeat within 30 days uses the stored answer.
- **Off until connected.** Without the Google key or the n8n workflow, the old form shows.
- **"Download my data" is complete.** It left out the days "If you listed today" was opened and the
  label the admin screen gives a member.

## 0.1.0

First version: the member dashboard for Real Estate Values Near Me, on DoS
Accounts.

- **Cities and homes.** Up to 10 cities, and up to 10 homes with 3 in any one
  city. Members type a home's details. Address lookup and weekly alerts come
  next; the table already has room for them.
- **Value ranges, never one number.** Size times the median price per square
  foot, plus and minus 10%, from the ZIP when 5 or more similar homes sold there,
  otherwise the city, and it says which.
- **Asking prices stay asking prices.** In states that don't publish sale prices
  nothing is called a sale, and there is no speed trend: homes listed two months
  ago that already sold are missing from a list of homes for sale, so every city
  would look like it was speeding up.
- **A drop in the newest 30 days isn't called cooling** until two weeks after
  the data date, because sales take weeks to be recorded.
- **City data has its own route** (`revnm/v1/city-data`) and isn't in the pages'
  public REST fields.
- **Off until switched on.** The box on city pages and the monthly email both
  start off, so installing changes nothing a visitor sees.
- **Questions are about the home and plans only.** Nothing about family, age or
  any other protected class, and answers aren't shared.
