# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-revnm-members-v<version>`.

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
