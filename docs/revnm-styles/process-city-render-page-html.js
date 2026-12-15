const t = $('Process City Trigger').first().json;
const all = $('Compute Summary').all().map(i => i.json);
const meta = all.find(r => r.kind === 'meta') || {};
const mode = String(meta.dataMode || t.dataMode || 'sold').toLowerCase() === 'active' ? 'active' : 'sold';
const summary = {};
all.filter(r => r.kind === 'summary').forEach(r => { summary[r.segment] = r; });
const ai = ($json && $json.output) ? $json.output : {};

// Colors and layout come from the style layer in DoS - Market Images (.revnm-* classes, --revnm-* tokens).
// No hex values here: change the look there, then run the Re-render Sweep.

const STATES = { AL: 'Alabama', AK: 'Alaska', AZ: 'Arizona', AR: 'Arkansas', CA: 'California', CO: 'Colorado', CT: 'Connecticut', DE: 'Delaware', DC: 'the District of Columbia', FL: 'Florida', GA: 'Georgia', HI: 'Hawaii', ID: 'Idaho', IL: 'Illinois', IN: 'Indiana', IA: 'Iowa', KS: 'Kansas', KY: 'Kentucky', LA: 'Louisiana', ME: 'Maine', MD: 'Maryland', MA: 'Massachusetts', MI: 'Michigan', MN: 'Minnesota', MS: 'Mississippi', MO: 'Missouri', MT: 'Montana', NE: 'Nebraska', NV: 'Nevada', NH: 'New Hampshire', NJ: 'New Jersey', NM: 'New Mexico', NY: 'New York', NC: 'North Carolina', ND: 'North Dakota', OH: 'Ohio', OK: 'Oklahoma', OR: 'Oregon', PA: 'Pennsylvania', RI: 'Rhode Island', SC: 'South Carolina', SD: 'South Dakota', TN: 'Tennessee', TX: 'Texas', UT: 'Utah', VT: 'Vermont', VA: 'Virginia', WA: 'Washington', WV: 'West Virginia', WI: 'Wisconsin', WY: 'Wyoming' };

function esc(v) { return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
function whole(v) { const n = Number(v); return (v == null || isNaN(n)) ? 'not provided' : String(Math.round(n)); }
function money(v) { const n = Number(v); if (v == null || isNaN(n)) return 'not provided'; return '$' + String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
// paceLabel is "N per day" or "1 every N days". Rows stored before 2026-10-06 hold a
// bare "N" for rates >= 1/day; read that as per-day. The SOLD column header already
// says "/ Day", so the suffix is dropped there.
function pace(r) {
  let p = r && r.paceLabel != null ? String(r.paceLabel).trim() : '';
  if (!p) return 'not provided';
  if (/^\d+(\.\d+)?$/.test(p)) p += ' per day';
  if (mode === 'sold') p = p.replace(/ per day$/, '');
  return p;
}
// Column labels. ACTIVE pages show listings and asking prices, never sales.
const L = mode === 'active'
  ? { count: 'Active Listings', pace: 'New Listing Pace', median: 'Median List Price', avg: 'Avg. List Price', dom: 'Avg. Days Listed' }
  : { count: 'Sold', pace: 'Sold / Day', median: 'Median', avg: 'Avg. Price', dom: 'Median Days to Close' };
// SOLD shows the median list-to-close figure; ACTIVE keeps the average days listed.
function domVal(r) { return r ? (mode === 'sold' ? r.medianDaysOnMarket : r.avgDaysOnMarket) : null; }

// Icons draw in currentColor, so they take the section heading's color.
const ICONS = {
  home: '<svg class="revnm-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 9h1m4 0h1m-6 4h1m4 0h1m-6 4h1m4 0h1"/></svg>',
  building: '<svg class="revnm-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M3 9l9-6 9 6M4 10v10h16V10"/></svg>'
};

// ---- one-row, 5-column segment summary table (labels from L, mode-aware) ----
// The header tint follows the section (.revnm-seg / .revnm-seg--condo), so no color is passed in.
function segmentTable(r) {
  let h = '<div class="revnm-table-wrap"><table class="revnm-table">';
  h += '<tr><th>' + L.count + '</th><th>' + L.pace + '</th><th>' + L.median + '</th><th>' + L.avg + '</th><th>' + L.dom + '</th></tr>';
  h += '<tr>' +
       '<td>' + whole(r.countSold) + '</td>' +
       '<td>' + pace(r) + '</td>' +
       '<td>' + money(r.medianSalePrice) + '</td>' +
       '<td>' + money(r.avgSalePrice) + '</td>' +
       '<td>' + whole(domVal(r)) + '</td>' +
       '</tr>';
  h += '</table></div>';
  return h;
}

function buyerSellerRow(buyerNote, sellerNote) {
  const b = esc(buyerNote).trim();
  const s = esc(sellerNote).trim();
  if (!b && !s) return '';
  let h = '<div class="revnm-notes">';
  if (b) h += '<div class="revnm-card revnm-card--buyer"><div class="revnm-card__label">Buyer</div><div class="revnm-card__body">' + b + '</div></div>';
  if (s) h += '<div class="revnm-card revnm-card--seller"><div class="revnm-card__label">Seller</div><div class="revnm-card__body">' + s + '</div></div>';
  h += '</div>';
  return h;
}

// ---- a segment section: icon heading (tinted) + table + buyer/seller row, or a "no data" note ----
// variant: '' for the accent blue (single family), 'condo' for teal.
function segmentSection(heading, icon, variant, r, buyerNote, sellerNote) {
  let h = '<div class="revnm-seg' + (variant ? ' revnm-seg--' + variant : '') + '">';
  h += '<div class="revnm-seg__head">' + icon + ' ' + heading + '</div>';
  if (!r || !Number(r.countSold)) {
    h += '<div class="revnm-seg__empty">There is no market data available for that home type at this time.</div>';
    h += '</div>';
    return h;
  }
  h += segmentTable(r);
  h += buyerSellerRow(buyerNote, sellerNote);
  h += '</div>';
  return h;
}

const city = t.city;
const st = String(t.state || '').toUpperCase();
const stateName = STATES[st] || st;
const dateStr = $now.toFormat('MMMM d, yyyy');
const title = 'What\'s My Home Worth in ' + city + ', ' + st + '?';

let intro = esc(ai.intro).trim();
if (mode === 'active') {
  intro = (stateName + ' does not publicly disclose home sale prices, so this summary reflects homes currently listed for sale rather than closed sales. ' + intro).trim();
}

// ---- home-value bookend paragraphs (intro above the data, outro above the form) ----
// Built from the numbers in code, not by the AI: the figures stay exact, the
// per-square-foot tip always appears, and ACTIVE pages can't pick up sales words.
// The wording rotates on city-name length so neighbouring pages don't read alike.
function num(v) { const n = Number(v); return (v == null || isNaN(n)) ? '' : String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
function has(v) { return v != null && v !== '' && !isNaN(Number(v)) && Number(v) > 0; }
function plural(n, one, many) { return Math.round(Number(n)) === 1 ? one : many; }
const VARIANT = String(city || '').length % 3;

function buildValueIntro() {
  const a = summary.All;
  if (!a || !Number(a.countSold)) return '';
  const n = Math.round(Number(a.countSold));
  const s = [];
  if (mode === 'sold') {
    const sold = num(n) + ' ' + plural(n, 'home', 'homes') + ' sold in ' + city;
    if (VARIANT === 0) {
      s.push('What is your home worth in ' + city + '?');
      s.push('The best place to start is what similar homes actually sold for.');
      if (has(a.medianSalePrice)) s.push('In the last 30 days, ' + sold + ' at a median price of ' + money(a.medianSalePrice) + (has(a.medianPricePerSqFt) ? ', or about ' + money(a.medianPricePerSqFt) + ' per square foot.' : '.'));
    } else if (VARIANT === 1) {
      s.push('Wondering what your ' + city + ' home is worth?');
      s.push('Recent sales are the most reliable guide.');
      if (has(a.medianSalePrice)) s.push(sold.charAt(0).toUpperCase() + sold.slice(1) + ' over the last 30 days, with a median price of ' + money(a.medianSalePrice) + (has(a.medianPricePerSqFt) ? ' and a median of ' + money(a.medianPricePerSqFt) + ' per square foot.' : '.'));
    } else {
      if (has(a.medianSalePrice)) s.push('Homes in ' + city + ' sold for a median of ' + money(a.medianSalePrice) + ' over the last 30 days, across ' + num(n) + ' ' + plural(n, 'sale', 'sales') + '.');
      else s.push(sold.charAt(0).toUpperCase() + sold.slice(1) + ' over the last 30 days.');
      s.push('That is a useful first benchmark for what your own home is worth' + (has(a.medianPricePerSqFt) ? ', and it works out to about ' + money(a.medianPricePerSqFt) + ' per square foot.' : '.'));
    }
    if (has(a.medianLivingArea)) s.push('The typical home that sold had about ' + num(a.medianLivingArea) + ' square feet' + (has(a.medianDaysOnMarket) ? ', and the median time from listing to closing was ' + num(a.medianDaysOnMarket) + ' ' + plural(a.medianDaysOnMarket, 'day', 'days') + '.' : '.'));
    else if (has(a.medianDaysOnMarket)) s.push('The median time from listing to closing was ' + num(a.medianDaysOnMarket) + ' ' + plural(a.medianDaysOnMarket, 'day', 'days') + '.');
    if (has(a.medianPricePerSqFt)) s.push('For a rough first estimate, multiply your home\'s square footage by ' + money(a.medianPricePerSqFt) + ', then compare it with homes of the same type below.');
    else s.push('Compare your home with homes of the same type below.');
  } else {
    // 1,000 is the most listings a pull returns, so treat it as a floor.
    const count = n >= 1000 ? 'at least ' + num(n) : num(n);
    const listed = count + ' ' + plural(n, 'home', 'homes') + ' listed';
    if (VARIANT === 0) s.push('What is your home worth in ' + city + '?');
    else if (VARIANT === 1) s.push('Wondering what your ' + city + ' home is worth?');
    else s.push('The value of your ' + city + ' home starts with what homes like it are listed for.');
    if (VARIANT !== 2) s.push('The best public guide is what similar homes are listed for right now.');
    if (has(a.medianSalePrice)) s.push(city + ' has ' + listed + ' today with a median asking price of ' + money(a.medianSalePrice) + (has(a.medianPricePerSqFt) ? ', or about ' + money(a.medianPricePerSqFt) + ' per square foot.' : '.'));
    if (has(a.medianLivingArea) && has(a.medianYearBuilt)) s.push('The typical listed home has about ' + num(a.medianLivingArea) + ' square feet and was built around ' + Math.round(Number(a.medianYearBuilt)) + '.');
    else if (has(a.medianLivingArea)) s.push('The typical listed home has about ' + num(a.medianLivingArea) + ' square feet.');
    s.push('Compare your home with the listings below to see where it might fit.');
  }
  return s.join(' ');
}

function buildValueOutro() {
  const a = summary.All;
  if (!a || !Number(a.countSold)) return '';
  const n = Math.round(Number(a.countSold));
  const sf = summary.singleFamily && Number(summary.singleFamily.countSold) && has(summary.singleFamily.medianSalePrice) ? summary.singleFamily : null;
  const ct = summary.condoTownhome && Number(summary.condoTownhome.countSold) && has(summary.condoTownhome.medianSalePrice) ? summary.condoTownhome : null;
  const s = [];
  if (mode === 'sold') {
    s.push(['A per-square-foot estimate is only a starting point.', 'Medians describe the whole market, not your house.', 'Treat these numbers as a first benchmark rather than a final figure.'][VARIANT]);
    s.push('What your ' + city + ' home is worth depends on its size, age, condition and exact location compared with the ' + num(n) + ' ' + plural(n, 'home', 'homes') + ' that sold in the last 30 days.');
    if (sf && ct) s.push('Single family homes sold for a median of ' + money(sf.medianSalePrice) + ', and condos and townhomes for ' + money(ct.medianSalePrice) + ', so start from the figure that matches your home type.');
    else if (sf) s.push('Single family homes sold for a median of ' + money(sf.medianSalePrice) + '.');
    else if (ct) s.push('Condos and townhomes sold for a median of ' + money(ct.medianSalePrice) + '.');
  } else {
    s.push('Asking prices are where owners start, not a final value' + (has(a.medianDaysOnMarket) ? ', and ' + city + ' listings have been on the market for a median of ' + num(a.medianDaysOnMarket) + ' ' + plural(a.medianDaysOnMarket, 'day', 'days') + ' so far.' : '.'));
    if (sf && ct) s.push('Single family homes are listed at a median of ' + money(sf.medianSalePrice) + ', and condos and townhomes at ' + money(ct.medianSalePrice) + '.');
    else if (sf) s.push('Single family homes are listed at a median of ' + money(sf.medianSalePrice) + '.');
    else if (ct) s.push('Condos and townhomes are listed at a median of ' + money(ct.medianSalePrice) + '.');
    s.push('What your own home is worth depends on its size, age, condition and location compared with these listings.');
  }
  s.push('For in-depth analysis of ' + city + ' home values and monthly updates, use the form below.');
  return s.join(' ');
}

const all30 = summary.All && Number(summary.All.countSold) ? summary.All : null;

// ---- page heading + home-value intro, above the data ----
// Everything sits inside .revnm-city; the wrapper closes after the lead form.
let html = '<div class="revnm-city">';
html += '<h2 class="revnm-city__title">' + esc(title) + '</h2>';
const valueIntro = esc(buildValueIntro()).trim();
if (valueIntro) html += '<p class="revnm-lede">' + valueIntro + '</p>';

// ---- editorial hero: intro left, stacked stat rows right ----
html += '<div class="revnm-snapshot">';
html += '<div>';
html += '<div class="revnm-kicker">Market Snapshot &middot; ' + dateStr + '</div>';
if (intro) html += '<p class="revnm-snapshot__intro">' + intro + '</p>';
html += '</div>';
html += '<div class="revnm-stats">';
if (all30) {
  const rows = [[L.count, whole(all30.countSold)], [L.pace, pace(all30)], [L.median, money(all30.medianSalePrice)], [L.dom, whole(domVal(all30))]];
  rows.forEach(d => {
    html += '<div class="revnm-stat"><span class="revnm-stat__label">' + d[0] + '</span><span class="revnm-stat__value">' + d[1] + '</span></div>';
  });
} else {
  html += '<div class="revnm-stat revnm-stat--empty">No market data available at this time.</div>';
}
html += '</div>';
html += '</div>';

// ---- segment sections ----
html += segmentSection('Single Family Homes', ICONS.home, '', summary.singleFamily, ai.singleFamilyBuyerNote, ai.singleFamilySellerNote);
html += segmentSection('Condos & Townhomes', ICONS.building, 'condo', summary.condoTownhome, ai.condoTownhomeBuyerNote, ai.condoTownhomeSellerNote);

// ---- conclusion ----
const conclusion = esc(ai.conclusion).trim();
if (conclusion) {
  html += '<div class="revnm-conclusion">' + conclusion + '</div>';
}

// ---- home-value outro, between the data and the form ----
const valueOutro = esc(buildValueOutro()).trim();
if (valueOutro) html += '<p class="revnm-lede revnm-lede--outro">' + valueOutro + '</p>';

// ---- CTA / lead form ----
html += '<div class="revnm-cta">';
html += '<div class="revnm-cta__title">What\'s Your ' + city + ' Home Worth?</div>';
html += '<div class="revnm-cta__sub">Get in-depth analysis of home values and monthly updates for ' + city + ', ' + st + '</div>';
html += '<div>[wpforms id="' + (Number(t.formId) || 0) + '" title="false"]</div>';
html += '</div>';
html += '</div>'; // .revnm-city

// Safety net: surface any banned sales language that slipped into ACTIVE prose.
// Word-boundary match (not substring) so "Seller"/"Sellers" in the new SellerNote
// fields don't false-positive against the banned term "sell".
function hasBannedTerm(text, term) {
  const escaped = term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  return new RegExp('\\b' + escaped + '\\b', 'i').test(text);
}
let bannedFound = [];
if (mode === 'active') {
  const banned = ['sold', 'closed sale', 'sell', 'selling', 'turnover', 'buyer demand', "seller's market", "buyer's market"];
  const proseOnly = [ai.intro, ai.singleFamily, ai.singleFamilyBuyerNote, ai.singleFamilySellerNote, ai.condoTownhome, ai.condoTownhomeBuyerNote, ai.condoTownhomeSellerNote, ai.conclusion].join(' ');
  bannedFound = banned.filter(w => hasBannedTerm(proseOnly, w));
}

const segmentsWithData = [summary.singleFamily, summary.condoTownhome].filter(r => r && Number(r.countSold)).length;

return [{ json: { html, dataMode: mode, city, state: st, bannedFound, bullets: segmentsWithData }, pairedItem: { item: 0 } }];