// When 'Retain Stale Data' kept an older snapshot alive, say so on the page.
// Injected here rather than inside Render Page HTML so the renderer stays one
// concern - same pattern as 'Center Form Fields'.
// Colors come from the style layer in DoS - Market Images (.revnm-notice).
const meta = $('Compute Summary').all().map(i => i.json).find(j => j.kind === 'meta') || {};
if (meta.staleRetained !== true) return items;

function fmt(iso) {
  try {
    const d = DateTime.fromISO(String(iso));
    return d.isValid ? d.toFormat('LLLL d, yyyy') : String(iso);
  } catch (e) { return String(iso); }
}

const asOf = fmt(meta.dataAsOf);
const banner = '<div class="revnm-notice">'
  + '<strong>Showing the most recent available data.</strong> '
  + 'No home sales have been recorded here since <strong>' + asOf + '</strong>. '
  + 'The figures below reflect that period.'
  + '</div>';

return items.map(i => ({
  json: Object.assign({}, i.json, { html: banner + (i.json.html || '') }),
  pairedItem: { item: 0 }
}));
