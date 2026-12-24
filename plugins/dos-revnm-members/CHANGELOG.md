# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-revnm-members-v<version>`.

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
