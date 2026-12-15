// REVNM city page template v2 (step 1 of the city-page plan, PR 218).
// renderCity(d) takes one city's data (summary, aggregates, history, nearby, rank, census)
// and returns { html, title, metaDescription, excerpt, findings, schema, bannedFound }.
// No AI prose: every sentence is built in code from the numbers. Colors and layout come from
// the DoS REVNM Styles plugin (.revnm-* classes); no hex values here.
// Written to paste into an n8n Code node: no imports, plain functions.

const STATES = { AL: 'Alabama', AK: 'Alaska', AZ: 'Arizona', AR: 'Arkansas', CA: 'California', CO: 'Colorado', CT: 'Connecticut', DE: 'Delaware', DC: 'District of Columbia', FL: 'Florida', GA: 'Georgia', HI: 'Hawaii', ID: 'Idaho', IL: 'Illinois', IN: 'Indiana', IA: 'Iowa', KS: 'Kansas', KY: 'Kentucky', LA: 'Louisiana', ME: 'Maine', MD: 'Maryland', MA: 'Massachusetts', MI: 'Michigan', MN: 'Minnesota', MS: 'Mississippi', MO: 'Missouri', MT: 'Montana', NE: 'Nebraska', NV: 'Nevada', NH: 'New Hampshire', NJ: 'New Jersey', NM: 'New Mexico', NY: 'New York', NC: 'North Carolina', ND: 'North Dakota', OH: 'Ohio', OK: 'Oklahoma', OR: 'Oregon', PA: 'Pennsylvania', RI: 'Rhode Island', SC: 'South Carolina', SD: 'South Dakota', TN: 'Tennessee', TX: 'Texas', UT: 'Utah', VT: 'Vermont', VA: 'Virginia', WA: 'Washington', WV: 'West Virginia', WI: 'Wisconsin', WY: 'Wyoming' };
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const SITE = 'https://realestatevaluesnearme.com';

function esc(v) { return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
function has(v) { return v != null && v !== '' && isFinite(Number(v)) && Number(v) > 0; }
function num(v) { return String(Math.round(Number(v))).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
function money(v) { return has(v) ? '$' + num(v) : 'n/a'; }
function moneyShort(v) { const n = Number(v); if (!has(n)) return 'n/a'; if (n >= 1e6) return '$' + (Math.round(n / 1e4) / 100).toFixed(2).replace(/0$/, '') + 'M'; return '$' + Math.round(n / 1000) + 'K'; }
function round1k(v) { return Math.round(Number(v) / 1000) * 1000; }
function pct(v) { return Math.round(Math.abs(v)) + '%'; }
function plural(n, a, b) { return Math.round(Number(n)) === 1 ? a : b; }
function slugify(city, st) { return String(city).toLowerCase().replace(/['’.]/g, '').replace(/&/g, 'and').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') + '-' + String(st).toLowerCase(); }
function stateSlug(st) { return (STATES[st] || st).toLowerCase().replace(/[^a-z0-9]+/g, '-'); }
function ordinal(n) { const s = ['th', 'st', 'nd', 'rd'], v = n % 100; return n + (s[(v - 20) % 10] || s[v] || s[0]); }
// Stable choice of phrasing for a city and finding type, so a page doesn't change wording on every
// render, while neighbouring cities with the same finding usually read differently.
function pick(seed, arr) { let h = 0; for (const ch of String(seed)) h = (h * 31 + ch.charCodeAt(0)) >>> 0; return arr[h % arr.length]; }
function dateParts(iso) { const d = new Date(String(iso).slice(0, 10) + 'T12:00:00Z'); return { y: d.getUTCFullYear(), m: d.getUTCMonth(), d: d.getUTCDate() }; }
function longDate(iso) { const p = dateParts(iso); return MONTHS[p.m] + ' ' + p.d + ', ' + p.y; }
function monthLabel(ym) { const [y, m] = String(ym).split('-').map(Number); return MON[m - 1] + ' ' + String(y).slice(2); }
function monthLong(ym) { const [y, m] = String(ym).split('-').map(Number); return MONTHS[m - 1] + ' ' + y; }

function renderCity(d, opts) {
  opts = opts || {};
  const city = d.city, st = String(d.state).toUpperCase(), stateName = STATES[st] || st;
  const mode = d.mode === 'active' ? 'active' : 'sold';
  const S = d.summary || {}, A = S.All || {};
  const sold = mode === 'sold';
  const W = sold
    ? { homes: 'homes sold', sales: 'sales', sale: 'sale', price: 'median sale price', priced: 'sold for', count: 'Sold', days: 'days to close', speed: 'sales' }
    : { homes: 'homes listed', sales: 'listings', sale: 'listing', price: 'median asking price', priced: 'are listed at', count: 'Listed', days: 'days listed', speed: 'new listings' };
  const report = d.reportDate;
  const p = dateParts(report);
  const dataMonth = MON[p.m] + ' ' + p.y;
  const seed = city + '|' + st;
  const n30 = Number(A.countSold) || 0;
  const hist = (d.history || []).filter(h => has(h.medianSalePrice) && h.countSold >= 3 && !(d.capped && h.source === 'pull' && h.month < d.coverageMonth));

  // ---------- derived facts ----------
  const F = {};
  if (hist.length >= 7) {
    const last = hist[hist.length - 1], first = hist[0];
    const months = (Number(last.month.slice(0, 4)) - Number(first.month.slice(0, 4))) * 12 + Number(last.month.slice(5)) - Number(first.month.slice(5));
    F.yoy = { from: first, to: last, months, change: (last.medianSalePrice - first.medianSalePrice) / first.medianSalePrice * 100 };
  }
  const B = d.sales90Buckets || [];
  // ACTIVE pages skip this: homes listed 61-90 days ago that already went under contract are gone
  // from a for-sale pull, so older windows always look smaller.
  if (sold && !d.capped && B.length === 3 && B[0].count + B[1].count + B[2].count >= 10 && B[0].count > 0) {
    const change = (B[2].count - B[0].count) / B[0].count * 100;
    F.speed = { b: B, change, word: change >= 15 ? 'rising' : change <= -15 ? 'cooling' : 'steady' };
  }
  const zips = (d.zips || []).filter(z => has(z.medianPrice));
  if (zips.length >= 2 && has(A.medianSalePrice)) {
    const s = zips.slice().sort((a, b) => b.medianPrice - a.medianPrice);
    F.zip = { hi: s[0], lo: s[s.length - 1], ratio: s[0].medianPrice / s[s.length - 1].medianPrice };
  }
  const nb = (d.nearby || []).filter(x => has(x.medianSalePrice));
  if (nb.length >= 2 && has(A.medianSalePrice)) {
    const meds = nb.map(x => x.medianSalePrice).sort((a, b) => a - b);
    const mid = meds[Math.floor(meds.length / 2)];
    F.nearby = { mid, diff: (A.medianSalePrice - mid) / mid * 100, list: nb };
  }
  if (d.age && has(d.age.newer.medianPpsf) && has(d.age.older.medianPpsf)) F.age = Object.assign({ diff: (d.age.newer.medianPpsf - d.age.older.medianPpsf) / d.age.older.medianPpsf * 100 }, d.age);
  const sf = S.singleFamily, ct = S.condoTownhome;
  if (sf && ct && sf.countSold >= 5 && ct.countSold >= 5 && has(sf.medianSalePrice) && has(ct.medianSalePrice)) F.types = { sf, ct, gap: (sf.medianSalePrice - ct.medianSalePrice) / sf.medianSalePrice * 100, condoShare: ct.countSold / (Number(A.countSold) || 1) * 100 };
  const bands = (d.bands || []);
  if (bands.length) { const top = bands.slice().sort((a, b) => b.count - a.count)[0]; F.band = top; }
  const r = d.rank || {};
  if (r.n >= 10 && r.price) F.rank = { n: r.n, price: r.price, pace: r.pace, pricePct: r.price / r.n, pacePct: r.pace ? r.pace / r.n : null };
  const c = d.census;
  if (c && has(c.occupiedUnits)) F.census = { owner: c.ownerOccupied / c.occupiedUnits * 100, value: c.medianValue, rent: c.medianRent, income: c.medianIncome, built: c.medianYearBuilt, detached: has(c.housingUnits) && c.detachedUnits != null ? c.detachedUnits / c.housingUnits * 100 : null };
  const beds = (d.beds || []);
  const b3 = beds.find(x => x.beds === '3'), b4 = beds.find(x => x.beds === '4');
  if (b3 && b4 && has(b3.medianPrice) && has(b4.medianPrice)) F.beds = { b3, b4, step: b4.medianPrice - b3.medianPrice };

  // ---------- findings engine: candidates scored for how unusual they are ----------
  const cand = [];
  if (F.yoy && Math.abs(F.yoy.change) >= 3) cand.push({ type: 'yoy', score: Math.min(Math.abs(F.yoy.change) / 10, 3), text: pick(seed + 'yoy', [
    `The ${W.price} ${F.yoy.change > 0 ? 'rose' : 'fell'} ${pct(F.yoy.change)} from ${monthLong(F.yoy.from.month)} (${money(F.yoy.from.medianSalePrice)}) to ${monthLong(F.yoy.to.month)} (${money(F.yoy.to.medianSalePrice)}).`,
    `Over ${F.yoy.months} months the ${W.price} went ${F.yoy.change > 0 ? 'up' : 'down'} ${pct(F.yoy.change)}, from ${money(F.yoy.from.medianSalePrice)} in ${monthLong(F.yoy.from.month)} to ${money(F.yoy.to.medianSalePrice)} in ${monthLong(F.yoy.to.month)}.`,
    `${monthLong(F.yoy.to.month)}'s ${W.price} of ${money(F.yoy.to.medianSalePrice)} was ${pct(F.yoy.change)} ${F.yoy.change > 0 ? 'above' : 'below'} ${monthLong(F.yoy.from.month)}'s ${money(F.yoy.from.medianSalePrice)}.`]) });
  const winter = [9, 10, 11, 0, 1].includes(p.m);
  const seasonal = (F.speed && F.speed.change < 0 && winter) ? ' Part of that is the usual slowdown heading into winter.' : '';
  if (F.speed && F.speed.word !== 'steady') cand.push({ type: 'speed', score: Math.min(Math.abs(F.speed.change) / 15, 3) * (seasonal ? 0.6 : 1), text: pick(seed + 'speed', [
    `Sales are ${F.speed.change > 0 ? 'picking up' : 'slowing'}: ${num(F.speed.b[2].count)} closed in the last 30 days, compared with ${num(F.speed.b[0].count)} in the 30 days that ended two months earlier.`,
    `${num(F.speed.b[2].count)} sales closed in the last 30 days, ${pct(F.speed.change)} ${F.speed.change > 0 ? 'more' : 'fewer'} than the ${num(F.speed.b[0].count)} that closed 61 to 90 days ago.`]) + seasonal });
  if (F.zip && F.zip.ratio >= 1.4) cand.push({ type: 'zip', score: Math.min((F.zip.ratio - 1) * 1.5, 3), text: pick(seed + 'zip', [
    `ZIP code ${F.zip.hi.zip} has the highest ${W.price} at ${money(F.zip.hi.medianPrice)}, ${(Math.round(F.zip.ratio * 10) / 10).toFixed(1)} times ${F.zip.lo.zip} at ${money(F.zip.lo.medianPrice)}.`,
    `Prices vary widely by ZIP code: from ${money(F.zip.lo.medianPrice)} in ${F.zip.lo.zip} to ${money(F.zip.hi.medianPrice)} in ${F.zip.hi.zip}.`,
    `Location within ${city} matters: the median in ${F.zip.hi.zip} (${money(F.zip.hi.medianPrice)}) is ${(Math.round(F.zip.ratio * 10) / 10).toFixed(1)} times the median in ${F.zip.lo.zip} (${money(F.zip.lo.medianPrice)}).`]) });
  if (F.nearby && Math.abs(F.nearby.diff) >= 15) cand.push({ type: 'nearby', score: Math.min(Math.abs(F.nearby.diff) / 20, 3), text: pick(seed + 'nb', [
    `${city}'s ${W.price} of ${money(A.medianSalePrice)} is ${pct(F.nearby.diff)} ${F.nearby.diff > 0 ? 'above' : 'below'} the middle of nearby cities (${money(F.nearby.mid)}).`,
    `Compared with ${F.nearby.list.slice(0, 3).map(x => x.city).join(', ')} and other nearby cities, ${city} is ${pct(F.nearby.diff)} ${F.nearby.diff > 0 ? 'more expensive' : 'less expensive'} at the median.`]) });
  if (F.rank && (F.rank.pricePct <= 0.1 || F.rank.pricePct >= 0.9)) cand.push({ type: 'rank', score: 1.8, text: pick(seed + 'rank', [
    `${city} ranks ${ordinal(F.rank.price)} of ${F.rank.n} ${stateName} cities we track by ${W.price}.`,
    `Among the ${F.rank.n} ${stateName} cities on this site, ${city}'s ${W.price} ranks ${ordinal(F.rank.price)}.`]) });
  if (F.rank && F.rank.pacePct != null && F.rank.pacePct <= 0.05) cand.push({ type: 'pace', score: 1.6, text: F.rank.pace === 1
    ? `${city} records more ${W.sales} per day than any other ${stateName} city on this site.`
    : `Only ${F.rank.pace - 1} ${stateName} ${plural(F.rank.pace - 1, 'city', 'cities')} on this site ${plural(F.rank.pace - 1, 'records', 'record')} more ${W.sales} per day than ${city}.` });
  if (F.age && Math.abs(F.age.diff) >= 10) cand.push({ type: 'age', score: Math.min(Math.abs(F.age.diff) / 20, 2.5), text: pick(seed + 'age', [
    `Homes built since 2015 ${W.priced} a median ${money(F.age.newer.medianPpsf)} per square foot, ${pct(F.age.diff)} ${F.age.diff > 0 ? 'more' : 'less'} than older homes (${money(F.age.older.medianPpsf)}).`,
    `Newer homes carry a ${F.age.diff > 0 ? 'premium' : 'discount'}: ${money(F.age.newer.medianPpsf)} per square foot for homes built since 2015, against ${money(F.age.older.medianPpsf)} for older ones.`,
    `${num(F.age.newer.count)} of the last 90 days' ${W.sales} were homes built in 2015 or later, at a median ${money(F.age.newer.medianPpsf)} per square foot. Older homes averaged ${money(F.age.older.medianPpsf)}.`,
    `Per square foot, new construction runs ${pct(F.age.diff)} ${F.age.diff > 0 ? 'above' : 'below'} older homes here: ${money(F.age.newer.medianPpsf)} against ${money(F.age.older.medianPpsf)}.`]) });
  if (F.types && F.types.gap >= 30) cand.push({ type: 'types', score: Math.min(F.types.gap / 30, 2) * 0.8, text: pick(seed + 'types', [
    `Condos and townhomes ${W.priced} a median ${money(F.types.ct.medianSalePrice)}, ${pct(F.types.gap)} below single family homes at ${money(F.types.sf.medianSalePrice)}.`,
    `A condo or townhome is the lower-cost way in: a median ${money(F.types.ct.medianSalePrice)}, against ${money(F.types.sf.medianSalePrice)} for a single family home.`,
    `Single family homes ${sold ? 'sold' : 'are listed'} for a median ${money(F.types.sf.medianSalePrice)}, about ${pct(F.types.sf.medianSalePrice / F.types.ct.medianSalePrice * 100 - 100)} more than condos and townhomes (${money(F.types.ct.medianSalePrice)}).`]) });
  if (F.types && F.types.condoShare >= 40) cand.push({ type: 'condoShare', score: 1.5, text: `Condos and townhomes make up ${pct(F.types.condoShare)} of recent ${W.sales}.` });
  if (F.band && F.band.share >= 0.4) { const bl = F.band.label.replace(/^Under/, 'under'); cand.push({ type: 'band', score: 1.0 + (F.band.share - 0.4) * 3, text: pick(seed + 'band', [
    `${pct(F.band.share * 100)} of ${W.sales} in the last 90 days were in the ${bl} range.`,
    `Most of the market sits in one price range: ${num(F.band.count)} of the last 90 days' ${W.sales}, or ${pct(F.band.share * 100)}, were ${bl.startsWith('under') ? bl : 'between ' + bl.replace(' to ', ' and ')}.`,
    `The ${bl} range accounts for ${pct(F.band.share * 100)} of ${W.sales} over the last 90 days.`]) }); }
  if (F.census && (F.census.owner <= 45 || F.census.owner >= 75)) cand.push({ type: 'owner', score: 1.1, text: `${pct(F.census.owner)} of occupied homes in ${city} are owner occupied, according to the Census Bureau, ${F.census.owner >= 75 ? 'well above' : 'well below'} the national rate of about 65%.` });
  // Scored low: almost every market shows a bedroom step, so it fills a gap rather than leads.
  if (F.beds && F.beds.step > 0) cand.push({ type: 'beds', score: Math.min(F.beds.step / F.beds.b3.medianPrice, 0.45), text: pick(seed + 'beds', [
    `4-bedroom homes ${sold ? 'sold' : 'are listed'} for a median of about ${money(round1k(F.beds.step))} more than 3-bedroom homes (${money(F.beds.b4.medianPrice)} against ${money(F.beds.b3.medianPrice)}).`,
    `The median 3-bedroom home ${sold ? 'sold' : 'is listed'} at ${money(F.beds.b3.medianPrice)}; the median 4-bedroom at ${money(F.beds.b4.medianPrice)}.`,
    `Going from 3 to 4 bedrooms raises the median ${sold ? 'price' : 'asking price'} by roughly ${pct(F.beds.step / F.beds.b3.medianPrice * 100)}, to ${money(F.beds.b4.medianPrice)}.`]) });
  if (F.speed && F.speed.word === 'steady') cand.push({ type: 'steady', score: 0.6, text: `${sold ? 'Sales have' : 'New listings have'} held steady over the last 90 days, at about ${num((F.speed.b[0].count + F.speed.b[1].count + F.speed.b[2].count) / 3)} a month.` });
  const findings = cand.sort((a, b) => b.score - a.score).slice(0, 5);

  // ---------- title, meta ----------
  const title = sold
    ? `${city} ${st} Home Values: What's My Home Worth (${dataMonth})`
    : `${city} ${st} Homes For Sale: What's My Home Worth (${dataMonth})`;
  const answer = [];
  if (n30 && has(A.medianSalePrice)) {
    if (sold) {
      answer.push(pick(seed + 'ans', [
        `Homes in ${city}, ${stateName} sold for a median of ${money(A.medianSalePrice)} in the 30 days to ${longDate(report)}${has(A.medianPricePerSqFt) ? ', or about ' + money(A.medianPricePerSqFt) + ' per square foot' : ''}, across ${num(n30)} ${plural(n30, 'sale', 'sales')}.`,
        `The median ${city} home sold for ${money(A.medianSalePrice)} over the 30 days to ${longDate(report)}, based on ${num(n30)} ${plural(n30, 'sale', 'sales')}${has(A.medianPricePerSqFt) ? ' at a median of ' + money(A.medianPricePerSqFt) + ' per square foot' : ''}.`,
        `${num(n30)} ${plural(n30, 'home', 'homes')} closed in ${city} between ${longDate(new Date(Date.parse(report + 'T12:00:00Z') - 30 * 864e5).toISOString())} and ${longDate(report)}. Half sold for more than ${money(A.medianSalePrice)} and half for less${has(A.medianPricePerSqFt) ? ', and the typical price per square foot was ' + money(A.medianPricePerSqFt) : ''}.`,
        `In ${city}, ${stateName}, the typical home now sells for about ${money(round1k(A.medianSalePrice))}: that is the median of ${num(n30)} ${plural(n30, 'sale', 'sales')} in the 30 days to ${longDate(report)}${has(A.medianPricePerSqFt) ? ', at ' + money(A.medianPricePerSqFt) + ' per square foot' : ''}.`]));
      if (has(A.medianDaysOnMarket)) answer.push(pick(seed + 'dom', [`Homes took a median of ${num(A.medianDaysOnMarket)} ${plural(A.medianDaysOnMarket, 'day', 'days')} from listing to closing.`, `The median time from listing to closing was ${num(A.medianDaysOnMarket)} ${plural(A.medianDaysOnMarket, 'day', 'days')}.`, `A typical sale closed ${num(A.medianDaysOnMarket)} ${plural(A.medianDaysOnMarket, 'day', 'days')} after the home was listed.`]));
    } else {
      answer.push(`${stateName} does not make home sale prices public, so this page uses homes listed for sale. ${city} has ${n30 >= 1000 ? 'at least ' : ''}${num(n30)} homes listed at a median asking price of ${money(A.medianSalePrice)}${has(A.medianPricePerSqFt) ? ', about ' + money(A.medianPricePerSqFt) + ' per square foot' : ''}, as of ${longDate(report)}.`);
    }
    if (F.yoy) answer.push(`That is ${pct(F.yoy.change)} ${F.yoy.change >= 0 ? 'higher' : 'lower'} than ${monthLong(F.yoy.from.month)}.`);
    if (has(A.medianPricePerSqFt)) answer.push(pick(seed + 'est', [`For a first estimate, multiply your home's square footage by ${money(A.medianPricePerSqFt)}, then compare it with similar homes below.`, `A 2,000 square foot home at the ${city} median would come to about ${money(round1k(A.medianPricePerSqFt * 2000))}; the tables below narrow that down by ZIP code, size and age.`, `To estimate your own home, start from ${money(A.medianPricePerSqFt)} per square foot and adjust using the ZIP code and bedroom tables below.`]));
  }
  const metaDescription = (n30 && has(A.medianSalePrice))
    ? (sold ? `${city}, ${st} homes sold for a median ${money(A.medianSalePrice)} (${money(A.medianPricePerSqFt)}/sq ft) in the 30 days to ${MON[p.m]} ${p.d}. Prices by ZIP, bedrooms and home type, updated ${dataMonth}.`
            : `${city}, ${st} homes are listed at a median ${money(A.medianSalePrice)} (${money(A.medianPricePerSqFt)}/sq ft). Asking prices by ZIP, bedrooms and home type, updated ${dataMonth}.`).slice(0, 158)
    : `Home values in ${city}, ${st}: recent ${W.sales}, prices and market speed, updated ${dataMonth}.`;
  const excerpt = metaDescription;

  // ---------- HTML ----------
  let h = '<div class="revnm-city revnm-city--v2">';
  // Breadcrumb (also in schema). The theme prints the page title as the H1.
  h += `<nav class="revnm-crumbs" aria-label="Breadcrumb"><a href="/">Home</a> <span aria-hidden="true">›</span> <a href="/${stateSlug(st)}/">${esc(stateName)}</a> <span aria-hidden="true">›</span> <span>${esc(city)}</span></nav>`;
  h += `<div class="revnm-kicker">Updated ${esc(longDate(report))} &middot; ${sold ? 'Sales' : 'Listings'} data</div>`;
  if (opts.stale) h += `<div class="revnm-notice">${esc(opts.stale)}</div>`;
  if (answer.length) h += `<p class="revnm-lede revnm-answer">${esc(answer.join(' '))}</p>`;

  // Snapshot stats
  h += '<div class="revnm-stats revnm-stats--row">';
  const stat = (label, val) => `<div class="revnm-stat"><span class="revnm-stat__label">${label}</span><span class="revnm-stat__value">${val}</span></div>`;
  if (n30) {
    h += stat(sold ? 'Sold, last 30 days' : 'Listed now', esc(num(n30)));
    h += stat(sold ? 'Median sale price' : 'Median asking price', esc(money(A.medianSalePrice)));
    h += stat('Price per sq ft', esc(money(A.medianPricePerSqFt)));
    h += stat(sold ? 'Median days to close' : 'Median days listed', has(A.medianDaysOnMarket) ? esc(num(A.medianDaysOnMarket)) : 'n/a');
  } else h += '<div class="revnm-stat revnm-stat--empty">No market data available at this time.</div>';
  h += '</div>';

  // What stands out
  if (findings.length >= 2) {
    h += `<h2 class="revnm-h2">What stands out in ${esc(city)}</h2><ul class="revnm-findings">`;
    findings.forEach(f => { h += `<li class="revnm-finding revnm-finding--${f.type}">${esc(f.text)}</li>`; });
    h += '</ul>';
  }

  // 12-month trend
  if (hist.length >= 4) {
    h += `<h2 class="revnm-h2">${sold ? 'Median sale price' : 'Median asking price'} by month</h2>`;
    h += trendChart(hist, sold);
  }

  // Market speed (D3: oldest on the left)
  if (F.speed) {
    h += `<h2 class="revnm-h2">How fast ${esc(city)} homes are ${sold ? 'selling' : 'coming on the market'}</h2>`;
    h += speedChart(F.speed, sold);
  }

  // Segment tables
  const segRow = (r) => `<div class="revnm-table-wrap"><table class="revnm-table"><tr><th>${W.count}</th><th>Median</th><th>Per sq ft</th><th>Median size</th><th>${sold ? 'Days to close' : 'Days listed'}</th></tr><tr><td>${num(r.countSold)}</td><td>${money(r.medianSalePrice)}</td><td>${money(r.medianPricePerSqFt)}</td><td>${has(r.medianLivingArea) ? num(r.medianLivingArea) + ' sq ft' : 'n/a'}</td><td>${has(r.medianDaysOnMarket) ? num(r.medianDaysOnMarket) : 'n/a'}</td></tr></table></div>`;
  const seg = (title, variant, icon, r) => `<div class="revnm-seg${variant ? ' revnm-seg--' + variant : ''}"><div class="revnm-seg__head">${icon} ${title}</div>` + (r && Number(r.countSold) >= 3 ? segRow(r) : `<div class="revnm-seg__empty">Too few ${W.sales} of this home type in the last 30 days to report.</div>`) + '</div>';
  h += `<h2 class="revnm-h2">By home type, last 30 days</h2>`;
  h += seg('Single family homes', '', ICON_HOME, S.singleFamily);
  h += seg('Condos &amp; townhomes', 'condo', ICON_BUILDING, S.condoTownhome);

  // ZIP table
  if (zips.length >= 2) {
    const zs = zips.slice(0, 10);
    h += `<h2 class="revnm-h2">${esc(city)} home ${sold ? 'prices' : 'asking prices'} by ZIP code</h2><p class="revnm-note">Last 90 days. ZIP codes with at least 5 ${W.sales}.</p>`;
    h += '<div class="revnm-table-wrap"><table class="revnm-table revnm-table--striped"><tr><th>ZIP</th><th>' + (sold ? 'Sales' : 'Listings') + '</th><th>Median</th><th>Per sq ft</th><th>Median size</th></tr>';
    zs.forEach(z => { h += `<tr><td>${esc(z.zip)}</td><td>${num(z.count)}</td><td>${money(z.medianPrice)}</td><td>${money(z.medianPpsf)}</td><td>${has(z.medianSqft) ? num(z.medianSqft) + ' sq ft' : 'n/a'}</td></tr>`; });
    h += '</table></div>';
  }

  // Price bands
  if (bands.length >= 2) {
    h += `<h2 class="revnm-h2">Where ${sold ? 'sales' : 'listings'} fall by price</h2><p class="revnm-note">Share of ${W.sales} in the last 90 days.</p>`;
    h += bandChart(bands, sold);
  }

  // Bedrooms + age
  if (beds.length >= 2) {
    h += `<h2 class="revnm-h2">Prices by number of bedrooms</h2><div class="revnm-table-wrap"><table class="revnm-table revnm-table--striped"><tr><th>Bedrooms</th><th>${sold ? 'Sales' : 'Listings'}</th><th>Median</th><th>Median size</th><th>Per sq ft</th></tr>`;
    beds.forEach(b => { h += `<tr><td>${esc(b.beds)}</td><td>${num(b.count)}</td><td>${money(b.medianPrice)}</td><td>${has(b.medianSqft) ? num(b.medianSqft) + ' sq ft' : 'n/a'}</td><td>${money(b.medianPpsf)}</td></tr>`; });
    h += '</table></div>';
  }
  if (F.age) {
    h += `<h2 class="revnm-h2">Newer homes and older homes</h2><div class="revnm-compare">`;
    h += `<div class="revnm-card"><div class="revnm-card__label">Built 2015 or later</div><div class="revnm-compare__value">${money(F.age.newer.medianPrice)}</div><div class="revnm-card__body">${money(F.age.newer.medianPpsf)} per sq ft &middot; ${num(F.age.newer.count)} ${W.sales}</div></div>`;
    h += `<div class="revnm-card"><div class="revnm-card__label">Built before 2015</div><div class="revnm-compare__value">${money(F.age.older.medianPrice)}</div><div class="revnm-card__body">${money(F.age.older.medianPpsf)} per sq ft &middot; ${num(F.age.older.count)} ${W.sales}</div></div>`;
    h += '</div>';
  }

  // Local market notes (flagship cities only, reviewed). Placeholder hook.
  if (opts.notesHtml) h += opts.notesHtml;

  // Nearby + rank
  if (nb.length) {
    h += `<h2 class="revnm-h2">Nearby cities</h2><div class="revnm-table-wrap"><table class="revnm-table revnm-table--striped"><tr><th>City</th><th>Distance</th><th>Median</th><th>Per sq ft</th></tr>`;
    h += `<tr class="revnm-row--self"><td>${esc(city)}</td><td>–</td><td>${money(A.medianSalePrice)}</td><td>${money(A.medianPricePerSqFt)}</td></tr>`;
    nb.forEach(x => { h += `<tr><td><a href="/${slugify(x.city, x.state)}/">${esc(x.city)}</a></td><td>${x.miles} mi</td><td>${money(x.medianSalePrice)}${x.dataMode === 'active' ? ' (asking)' : ''}</td><td>${money(x.medianPricePerSqFt)}</td></tr>`; });
    h += '</table></div>';
  }
  if (F.rank) h += `<p class="revnm-note">${esc(city)} ranks ${ordinal(F.rank.price)} by ${W.price} and ${F.rank.pace ? ordinal(F.rank.pace) + ' by sales pace' : ''} among ${F.rank.n} ${esc(stateName)} cities on this site. <a href="/${stateSlug(st)}/">See all ${esc(stateName)} cities</a>.</p>`;

  const rus = (d.roundups || []).filter(x => x.url && x.title);
  if (rus.length) {
    h += `<p class="revnm-note">More on the region: ${rus.map(x => `<a href="${esc(x.url)}">${esc(x.title)}</a>`).join(' &middot; ')}</p>`;
  }

  // Housing at a glance (Census: homes and households, never people's traits)
  if (F.census) {
    h += `<h2 class="revnm-h2">Housing in ${esc(city)} at a glance</h2><div class="revnm-stats revnm-stats--row">`;
    h += stat('Owner occupied', pct(F.census.owner));
    if (has(F.census.value)) h += stat('Census median value', money(F.census.value));
    if (has(F.census.rent)) h += stat('Median rent', money(F.census.rent) + '/mo');
    if (has(F.census.built)) h += stat('Typical year built', String(F.census.built));
    if (has(F.census.income)) h += stat('Median household income', money(F.census.income));
    h += '</div><p class="revnm-note">Source: U.S. Census Bureau, American Community Survey 2020–2024 5-year estimates. Census values are owner estimates and run behind recent sales.</p>';
  }

  // FAQ (3 data answers)
  const faq = [];
  if (n30 && has(A.medianSalePrice)) faq.push([`What is the ${sold ? 'median home price' : 'median asking price'} in ${city}, ${st}?`, `${money(A.medianSalePrice)} ${sold ? 'across ' + num(n30) + ' sales in the 30 days to ' + longDate(report) : 'across ' + num(n30) + ' listings as of ' + longDate(report)}${has(A.medianPricePerSqFt) ? ', or ' + money(A.medianPricePerSqFt) + ' per square foot' : ''}.`]);
  if (F.speed) faq.push([`Are ${city} home ${sold ? 'sales' : 'listings'} rising or falling?`, `${F.speed.word === 'steady' ? 'Steady' : F.speed.word === 'rising' ? 'Rising' : 'Cooling'}. There were ${num(F.speed.b[2].count)} ${W.speed} in the last 30 days, against ${num(F.speed.b[1].count)} in the 30 days before and ${num(F.speed.b[0].count)} in the 30 days before that.`]);
  else if (sold && has(A.medianDaysOnMarket)) faq.push([`How long does it take to sell a home in ${city}?`, `A median of ${num(A.medianDaysOnMarket)} days from listing to closing, for homes that closed in the 30 days to ${longDate(report)}.`]);
  if (zips.length >= 2) { const s = zips.slice().sort((a, b) => b.medianPrice - a.medianPrice); faq.push([`Which ${city} ZIP code has the highest home prices?`, `${s[0].zip}, at a median of ${money(s[0].medianPrice)} over the last 90 days. ${s[s.length - 1].zip} had the lowest of the ZIP codes we report, at ${money(s[s.length - 1].medianPrice)}.`]); }
  if (faq.length) {
    h += `<h2 class="revnm-h2">Questions about ${esc(city)} home values</h2><div class="revnm-faq">`;
    faq.forEach(([q, a]) => { h += `<details class="revnm-faq__item"><summary>${esc(q)}</summary><p>${esc(a)}</p></details>`; });
    h += '</div>';
  }

  // Method line + links up
  h += `<p class="revnm-note revnm-method">${sold ? 'Figures are medians of closed sales from public records' : 'Figures are medians of current listings from public records'}. ${esc(city)} tables use the last 90 days; groups with too few ${W.sales} are left out. <a href="/methodology/">How we measure home values</a>.</p>`;

  // CTA
  h += `<div class="revnm-cta"><div class="revnm-cta__title">What's your ${esc(city)} home worth?</div><div class="revnm-cta__sub">Get a monthly update on ${esc(city)}, ${st} home values</div><div>[wpforms id="${Number(d.formId) || 6585}" title="false"]</div></div>`;
  h += '</div>';

  // ---------- schema ----------
  const url = `${SITE}/${slugify(city, st)}/`;
  const schema = [
    { '@context': 'https://schema.org', '@type': 'BreadcrumbList', itemListElement: [
      { '@type': 'ListItem', position: 1, name: 'Home', item: SITE + '/' },
      { '@type': 'ListItem', position: 2, name: stateName, item: `${SITE}/${stateSlug(st)}/` },
      { '@type': 'ListItem', position: 3, name: city, item: url }] }
  ];
  if (faq.length) schema.push({ '@context': 'https://schema.org', '@type': 'FAQPage', mainEntity: faq.map(([q, a]) => ({ '@type': 'Question', name: q, acceptedAnswer: { '@type': 'Answer', text: a } })) });
  h += schema.map(s => '<script type="application/ld+json">' + JSON.stringify(s).replace(/</g, '\\u003c') + '</script>').join('');

  // ---------- guards ----------
  let bannedFound = [];
  if (!sold) {
    const prose = (answer.join(' ') + ' ' + findings.map(f => f.text).join(' ') + ' ' + faq.map(x => x.join(' ')).join(' '));
    bannedFound = ['sold', 'closed sale', 'sell', 'selling', 'turnover', 'buyer demand'].filter(w => new RegExp('\\b' + w + '\\b', 'i').test(prose));
  }
  const dataMeta = {
    revnm_snapshot: { reportDate: report, mode, All: A, singleFamily: S.singleFamily, condoTownhome: S.condoTownhome },
    revnm_history: hist.map(x => ({ m: x.month, n: x.countSold, p: x.medianSalePrice, ppsf: x.medianPricePerSqFt })),
    revnm_sales90: { reportDate: report, mode, buckets: B }
  };
  return { html: h, title, metaDescription, excerpt, findings, candidates: cand.length, schema, bannedFound, dataMeta, url };
}

const ICON_HOME = '<svg class="revnm-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 9h1m4 0h1m-6 4h1m4 0h1m-6 4h1m4 0h1"/></svg>';
const ICON_BUILDING = '<svg class="revnm-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M3 9l9-6 9 6M4 10v10h16V10"/></svg>';

// Line chart of monthly medians, oldest on the left. Inline SVG colored by tokens, with a table for
// screen readers and for anyone who wants the exact figures.
function trendChart(hist, sold) {
  const W = 640, H = 220, L = 64, R = 34, T = 22, Bm = 32;
  const vals = hist.map(x => x.medianSalePrice);
  let lo = Math.min(...vals), hi = Math.max(...vals);
  const pad = (hi - lo) * 0.15 || hi * 0.05; lo = Math.max(0, lo - pad); hi = hi + pad;
  // Space points by calendar month so a missing month shows as a gap in time, not a squeeze.
  const mi = h => Number(h.month.slice(0, 4)) * 12 + Number(h.month.slice(5)) - 1;
  const m0 = mi(hist[0]), span = Math.max(1, mi(hist[hist.length - 1]) - m0);
  const x = i => L + (mi(hist[i]) - m0) * (W - L - R) / span;
  const y = v => T + (hi - v) / (hi - lo) * (H - T - Bm);
  let s = `<figure class="revnm-chart"><svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${sold ? 'Median sale price' : 'Median asking price'} by month, ${esc(monthLong(hist[0].month))} to ${esc(monthLong(hist[hist.length - 1].month))}">`;
  for (let k = 0; k <= 3; k++) { const v = lo + (hi - lo) * k / 3; s += `<line class="revnm-chart__grid" x1="${L}" x2="${W - R}" y1="${y(v).toFixed(1)}" y2="${y(v).toFixed(1)}"/><text class="revnm-chart__axis" x="${L - 8}" y="${(y(v) + 4).toFixed(1)}" text-anchor="end">${moneyShort(v)}</text>`; }
  s += `<polyline class="revnm-chart__line" points="${hist.map((h, i) => x(i).toFixed(1) + ',' + y(h.medianSalePrice).toFixed(1)).join(' ')}"/>`;
  hist.forEach((h, i) => {
    s += `<circle class="revnm-chart__dot" cx="${x(i).toFixed(1)}" cy="${y(h.medianSalePrice).toFixed(1)}" r="3.5"/>`;
    if (hist.length <= 7 || i % 2 === (hist.length - 1) % 2) s += `<text class="revnm-chart__axis" x="${x(i).toFixed(1)}" y="${H - 10}" text-anchor="middle">${monthLabel(h.month)}</text>`;
  });
  const last = hist[hist.length - 1];
  s += `<text class="revnm-chart__label" x="${(x(hist.length - 1) - 10).toFixed(1)}" y="${(y(last.medianSalePrice) - 12).toFixed(1)}" text-anchor="end">${moneyShort(last.medianSalePrice)}</text>`;
  s += '</svg><details class="revnm-chart__data"><summary>Show the numbers</summary><div class="revnm-table-wrap"><table class="revnm-table revnm-table--striped"><tr><th>Month</th><th>' + (sold ? 'Sales' : 'Listings') + '</th><th>Median</th><th>Per sq ft</th></tr>';
  hist.forEach(h => { s += `<tr><td>${monthLong(h.month)}</td><td>${num(h.countSold)}</td><td>${money(h.medianSalePrice)}</td><td>${money(h.medianPricePerSqFt)}</td></tr>`; });
  s += '</table></div></details></figure>';
  return s;
}

// Three 30-day buckets, oldest left. The number and the word read left to right too.
function speedChart(sp, sold) {
  const max = Math.max(...sp.b.map(b => b.count), 1);
  const dd = sp.b.map(b => Number(b.medianDays));
  // Only show days when every window has a value and they agree within reason; thin samples swing wildly.
  const allDays = sp.b.every(b => has(b.medianDays)) && Math.max(...dd) / Math.min(...dd) < 2;
  let s = `<div class="revnm-speed revnm-speed--${sp.word}"><div class="revnm-speed__summary"><span class="revnm-speed__from">${num(sp.b[0].count)}</span> <span aria-hidden="true">→</span> <span class="revnm-speed__to">${num(sp.b[2].count)}</span> <span class="revnm-speed__word">${sp.word === 'rising' ? 'Rising' : sp.word === 'cooling' ? 'Cooling' : 'Steady'}${sp.word === 'steady' ? '' : ', ' + (sp.change > 0 ? '+' : '−') + pct(sp.change)}</span></div>`;
  s += '<div class="revnm-bars" role="list">';
  sp.b.forEach((b, i) => {
    s += `<div class="revnm-bars__col${i === 2 ? ' revnm-bars__col--now' : ''}" role="listitem"><div class="revnm-bars__track"><div class="revnm-bars__bar" style="height:${Math.max(4, Math.round(b.count / max * 100))}%"></div></div><div class="revnm-bars__value">${num(b.count)}</div><div class="revnm-bars__label">${esc(b.label)}</div>${allDays ? `<div class="revnm-bars__sub">${num(b.medianDays)} ${sold ? 'days to close' : 'days listed'}</div>` : ''}</div>`;
  });
  s += `</div><p class="revnm-note">${sold ? 'Closed sales' : 'New listings'} in each 30-day window, oldest on the left.</p></div>`;
  return s;
}

function bandChart(bands, sold) {
  let s = '<div class="revnm-hbars">';
  bands.forEach(b => {
    s += `<div class="revnm-hbars__row"><div class="revnm-hbars__label">${esc(b.label)}</div><div class="revnm-hbars__track"><div class="revnm-hbars__bar" style="width:${Math.max(2, Math.round(b.share * 100))}%"></div></div><div class="revnm-hbars__value">${Math.round(b.share * 100)}% <span class="revnm-hbars__count">(${num(b.count)})</span></div></div>`;
  });
  return s + '</div>';
}

if (typeof module !== 'undefined') module.exports = { renderCity, slugify };
