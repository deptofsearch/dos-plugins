# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-tax-votes-v<version>`.

## 0.6.3

No personal names in the plugin's files. A plugin's changelog, readme and
other files are publicly readable on the site under /wp-content/plugins/, so
decisions are now credited to Department of Search LLC. Nothing else changes.

## 0.6.2

2021-22 data only (`data/2021-22.json`), no code changes.

The pull fix from 0.6.1 (bills that add a new Title 82 chapter are listed as a
bare "82" and had been skipped) found four more 2021-22 bills. Department of Search LLC approved
the drafted calls on 2026-11-29: E2SHB 1477, the 988 behavioral health crisis
line tax on phone and VoIP lines (+$239M over six years), is an increase; the
sales and use tax deferrals for clean technology manufacturing (2SHB 1988,
-$18M), solar canopies (ESSB 5714, -$47M) and multifamily housing on underused
land (E2SSB 5755, -$6M) are cuts. 2021-22 now counts 20 bills: 3 increases and
17 cuts. Gov. Jay Inslee signed all four.

## 0.6.1

2025-26 data only (`data/2025-26.json`), no code changes.

- SHB 2077, the new tax on automakers that sell or bank surplus zero-emission
  vehicle credits (+$475M over six years), is now counted: 18 increases, all
  signed by Gov. Bob Ferguson. It was missing because the pull matched only
  cites to existing sections ("82.xx"), and a bill that adds a new chapter is
  listed as a bare "82". Department of Search LLC approved it as an increase on 2026-11-29.
- ESSB 5801, the 2025 transportation package, showed +$785M, the Department of
  Revenue's part of the fiscal note. It now shows +$2.40B, adding the fuel tax
  the Department of Licensing collects (Title 82). Its Title 46 fees and other
  transportation receipts stay outside the record; a How we counted note says
  so. The bill was already counted as an increase, so no score moves from it.

## 0.6.0

2017-18 added (`data/2017-18.json`): 12 counted bills, 6 increases (the 2017
revenue package EHB 2163 and the McCleary property tax law EHB 2242 among them)
and 6 cuts (the 2018 property tax relief ESSB 6614 among them), from Department of Search LLC's
review. Gov. Jay Inslee signed all twelve. Map: `data/wa-districts-2017-18.json`,
a copy of the 2019-20 file, because the 2012 districts were in force for both.
Method notes explain the bills counted without a state estimate.

## 0.5.0

2019-20 added (`data/2019-20.json`): 32 counted bills, 15 increases (the 2019
revenue package and the 2020 B&O restructure among them) and 17 cuts, from
Department of Search LLC's review. Gov. Jay Inslee signed every increase and vetoed seven cuts in
2020. Map: `data/wa-districts-2019-20.json`, the 2012 districts (Census 2020
file), the same outlines as 2021-22. Method notes explain the bills counted
without an estimate, the Wayfair nexus law, the heavy equipment rental tax swap,
the 2020 vetoes and the two large property tax exemptions left out. No code
changes.

## 0.4.0

2021-22 added (`data/2021-22.json`): 16 counted bills, 2 increases (the
capital gains tax, ESSB 5096, and SHB 1155) and 14 cuts, from Department of Search LLC's review.
Gov. Jay Inslee, who vetoed one cut (HB 1495), so his record shows 13 of 14
cuts signed. Its map (`data/wa-districts-2021-22.json`) comes from the Census
Bureau's 2020 file, which carries the 2012 districts those lawmakers were
elected under. The method notes for 2021-22 say that the WA Cares premium
(Title 50B) and the 2022 vehicle fees (Title 46) are outside this record, which
counts only Titles 82 and 84. No code changes: the Session switch lists every
shipped biennium.

## 0.3.0

The first backfilled biennium, 2023-24, and a way to move between bienniums
(Department of Search LLC's call: one post that gains each biennium, rather than a post per
biennium).

- **2023-24 data** (`data/2023-24.json`): 23 counted bills, 6 increases and
  17 cuts, from Department of Search LLC's review. Gov. Jay Inslee.
- **Session switch** at the top of the block: plain links
  (`?biennium=2023-24#eoa-tax-votes`), so each biennium is a crawlable page
  view and works without JavaScript. The URL wins over the shortcode's
  `biennium` attribute; an unknown value is ignored. `switcher="no"` hides it.
  An unknown `biennium` attribute now falls back to the newest instead of
  rendering nothing.
- **Maps by biennium.** `data/wa-districts-<biennium>.json`: 2025-26 uses the
  Census Bureau's 2024 file (with the 2024 court-ordered redraw around
  Yakima), 2023-24 the 2023 file (the 2022 map those lawmakers were elected
  under). Falls back to the newest outlines.
- **Method notes by biennium.** The general rules stay in the plugin; the
  bill-specific exceptions (bills counted without an estimate, SHB 1756
  counted just under the $1 million threshold, ESHB 2711 left out) come from
  each data file's `notes`, so one biennium's exceptions don't show on another.
- With cuts in 2023-24, the cuts meter and chart return for that biennium on
  their own.

## 0.2.2

The two reference sections at the bottom, "The bills counted" and "How we
counted", now fold (Department of Search LLC's request). They start closed on the full page so the
lawmakers list ends the page, and open when a page shows only one of them with
`show="bills"` or `show="method"`. Each heading stays visible with a short
hint (the bill count, "Which bills count, and why"). Native `<details>`, so it
works without the script and the content stays in the HTML for search engines.

## 0.2.1

Less empty space (Department of Search LLC, after seeing 0.2.0 on the site). With only one party
chart this biennium it sat in a narrow column with the right half of the page
blank. The party chart and the district map now share a row on screens 900 px
and wider, chart on the left and map on the right; they stack on narrower
screens as before. The chart fills its column, its top margin is tighter, and
a short summary under it gives each party's middle member (median yes votes on
the increases) and how many lawmakers that covers.

The lawmaker list also takes less room: two columns on wide screens, and when a
biennium has no tax cuts each row drops the empty third column.

## 0.2.0

Three things Department of Search LLC asked for after seeing 0.1.0 on the site.

**A party chart near the top.** Two small diverging bar charts, one for bills
that raise taxes and one for bills that cut them: Democrats above the line,
Republicans below, counted by the share of the bills put to them that each
lawmaker voted yes on (none, under 25%, 25-49%, 50-74%, 75-99%, all). Shares,
not raw counts, because members who served part of the biennium voted on
fewer bills. Both chambers and all taxes; the switcher below does not change
it. A text version sits alongside for screen readers.

**A district map.** The 49 districts from the Census Bureau's 2024
cartographic boundary file (`cb_2024_53_sldu_500k`, which includes the 2024
court-ordered redraw), simplified to about 65 KB and shipped as
`data/wa-districts.json`; built by `electedorappointed/tax-votes/build_map.py`
in the Claude repo. Districts are shaded by delegation: all Democrat, all
Republican, or split. Hover, focus or tap shows the senator and both
representatives with their counts (following the all / business / individual
switch); selecting a district filters the list to them. A Puget Sound zoom
helps with the small Seattle-area districts. Party colors are muted blue,
red and purple, used only in the chart and map, apart from the orange and
teal that mark increases and cuts.

**Small and mixed bills are left out.** The party chart showed Republicans
voting against most tax cuts, but three of the five cuts were bills whose
state revenue effect was tiny (under $1 million over six years) or a
transportation package that raised some taxes and cut others; members voted
on them for other reasons. Department of Search LLC's call (2026-11-15): count only bills that
change state revenue by $1 million or more over six years, and leave out
packages whose increases and cuts are comparable (ESHB 2711). That left no
tax cuts for 2025-26, so the cuts meter, the cuts chart and the governor's
cuts clause now disappear when a biennium has none, and come back on their
own when one does. The method lists the threshold and the two increases
counted without a published state estimate (HB 2367, ESHB 2049).

**Links on each lawmaker.** Their page on leg.wa.gov and their district's
map in the Legislature's District Finder. The member-page slugs were checked
for all 148 members.

### Color (first planned as 0.1.1, never released on its own)

Color, so the two kinds of bills are easy to tell apart (Department of Search LLC asked for it
after seeing 0.1.0 on the site). Orange marks bills that raise taxes and teal
marks bills that cut them: the meters, a swatch beside each count's label,
tags on every vote and in the bill table, and the governor's box.

- Not red and blue. Those read as Republican and Democrat, and the page has
  to stay neutral about party.
- Both are mid-tones picked to hold up on a light or a dark theme. They color
  fills, borders and light tints only; text keeps the theme's own color, so
  contrast is never worse than the theme's.
- The cuts meter stays hatched, so the two still differ for readers who
  can't tell orange from teal.
- A theme can still set `--eoa-tv-up` and `--eoa-tv-down` on `.eoa-tv`.

## 0.1.0

First version, for electedorappointed.com: the `[eoa_tax_votes]` shortcode
with 2025–26 data.

- The headline for each person is two separate counts, yes votes on bills that
  raise taxes and yes votes on bills that cut taxes, not one blended
  percentage. Near-unanimous small tax cuts pulled every blended score toward
  50%, which hid real differences (Department of Search LLC's call, 2026-11-15).
- Property tax exemptions are not counted. Under Washington's levy limits they
  mostly shift tax onto other owners, so a no vote on one is not a vote to
  raise taxes.
- Everything is rendered on the server so the full record is in the page for
  readers without JavaScript and for search engines. The script only filters,
  sorts and switches between all, business and individual taxes.
- Styling inherits the site theme (fonts and currentColor) rather than
  carrying a palette, so the block looks like part of the site. The cuts meter
  is hatched so the two meters differ without relying on color.
- Data ships as a JSON file per biennium instead of a REST endpoint for now.
  A later version can take pushes from n8n when the yearly update is
  automated.
