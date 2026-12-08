/*
 * Regenerates the README screenshots in docs/screenshots from the seeded demo workspace.
 *
 *   php artisan migrate:fresh --seed
 *   npm run build && php artisan serve          # and php artisan reverb:start
 *   node scripts/screenshots.cjs                # APP_URL=http://localhost:8000 by default
 *
 * Needs Playwright with Chromium (npx playwright install chromium).
 */
const path = require('node:path');
const { chromium, devices } = require('playwright');

const BASE = process.env.APP_URL || 'http://localhost:8000';
const OUT = path.join(__dirname, '..', 'docs', 'screenshots');

async function login(page) {
    await page.goto(`${BASE}/login`);
    await page.fill('input[name=email]', 'ben@example.com');
    await page.fill('input[name=password]', 'password');
    await page.click('button[type=submit]');
    await page.waitForLoadState('networkidle');
}

async function shoot(page, url, name, prepare) {
    await page.goto(BASE + url);
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.waitForTimeout(600);
    if (prepare) {
        await prepare(page);
        await page.waitForTimeout(300);
    }
    await page.screenshot({ path: path.join(OUT, `${name}.png`) });
    console.log(`${name}.png  ${url}`);
}

// The thread view scrolls to the newest message; show the start of the thread instead.
const scrollToTop = (page) =>
    page.evaluate(() => {
        for (const el of document.querySelectorAll('*')) {
            const { overflowY } = getComputedStyle(el);
            if ((overflowY === 'auto' || overflowY === 'scroll') && el.scrollHeight > el.clientHeight) el.scrollTop = 0;
        }
    });

(async () => {
    const browser = await chromium.launch();
    const errors = [];

    const desktop = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2 })).newPage();
    desktop.on('pageerror', (e) => errors.push(`${desktop.url()}: ${e.message}`));
    await login(desktop);
    await shoot(desktop, '/channels/1/threads/1', 'thread', scrollToTop);
    await shoot(desktop, '/inbox', 'inbox');
    await shoot(desktop, '/agents', 'agents');
    await shoot(desktop, '/agents/2', 'agent-profile');
    await shoot(desktop, '/agents/1/connection', 'connection');
    await shoot(desktop, '/agents/2/edit', 'builder');
    await shoot(desktop, '/knowledge', 'knowledge');
    await shoot(desktop, '/knowledge/5', 'knowledge-base');
    await shoot(desktop, '/skills/1/versions/2', 'skill-review');

    const phone = await (await browser.newContext({ ...devices['iPhone 15 Pro'] })).newPage();
    phone.on('pageerror', (e) => errors.push(`${phone.url()}: ${e.message}`));
    await login(phone);
    await shoot(phone, '/inbox', 'mobile-inbox');
    await shoot(phone, '/channels/1/threads/1', 'mobile-thread');

    await browser.close();
    if (errors.length) {
        console.error(`Page errors:\n${errors.join('\n')}`);
        process.exit(1);
    }
})();
