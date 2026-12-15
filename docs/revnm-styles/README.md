# Process City on the REVNM style classes (prepared, not live)

These are the replacement Code node bodies for n8n `REVNM v2 - Process City`
(`7vNNjnoWtm0OHm28`). **Nothing here has been put into n8n.** The live
workflow still writes inline hex, and it keeps working with or without the
style layer.

| File | Replaces node | Change |
|---|---|---|
| `process-city-render-page-html.js` | Render Page HTML | Inline `style="..."` and the color constants are gone; it writes `.revnm-*` classes inside one `.revnm-city` wrapper. Text, numbers and structure are unchanged. Taken from the live node as of 2026-12-15 (version `e9cd7255`), which is newer than `realestatevaluesnearme/docs/home-value-copy/render.js` in the Claude repo. |
| `process-city-stale-data-notice.js` | Stale Data Notice | The amber banner becomes `.revnm-notice`. |

`Center Form Fields` can stay. Its per-form `<style>` does the same job as the
`.revnm-cta .wpforms-field-*` rule in the style layer, so it is harmless; remove it
once every page has been re-rendered.

## Checked

- Run against the same sample data, old and new renderers produce the same
  text, in the same order.
- Rendered in Chrome with the style layer's stylesheet and the same font, the new page
  is pixel-identical to the old one. The only visible change on the live site
  is the font: Open Sans instead of Verdana, from the site overrides.
- A page is about half the bytes (7.5 KB to 3.8 KB for a two-segment city).

## Order of operations

1. Merge and release `dos-market-images` 1.7.0 (it carries the style layer).
   The site already runs Market Images; if it is still on 1.5.2, which has no
   updater, upload the 1.7.0 ZIP by hand once.
2. Look at the homepage and a city page: body text in Open Sans, the city
   search button in #2563eb.
3. Paste the two node bodies into Process City, publish, and confirm
   `versionId == activeVersionId`.
4. Run the Re-render Sweep so existing pages pick up the classes from stored
   data. No RapidAPI calls.

Do step 3 only after step 1: a page rendered with classes before the style layer
is installed has no colors or layout.
