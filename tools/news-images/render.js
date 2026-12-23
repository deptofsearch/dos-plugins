// Turns build/*.html into 1600x900 JPEGs. Uses CHROME_PATH if set, otherwise Playwright's own Chromium.
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

(async () => {
  const dir = path.join(__dirname, 'build');
  const only = process.argv.slice(2);
  const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || undefined });
  for (const file of fs.readdirSync(dir).filter((f) => f.endsWith('.html'))) {
    const slug = file.replace('.html', '');
    if (only.length && !only.includes(slug)) continue;
    const page = await browser.newPage({ viewport: { width: 1600, height: 900 } });
    await page.goto('file://' + path.join(dir, file));
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: path.join(dir, slug + '.jpg'), type: 'jpeg', quality: 88 });
    await page.close();
  }
  await browser.close();
})();
