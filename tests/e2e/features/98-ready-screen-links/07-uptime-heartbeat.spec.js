import { test } from '../../support/fixtures.js';
import { OTHER, arrangeOutlet, cleanUptime, expect, openScreens } from './uptime.js';

test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 "Layar terhubung": a minute in which a screen asks for its state counts as connected.
test.describe('order-ready screens: connected share, heartbeat', () => {
    test.setTimeout(240_000);

    const own = { code: 'UPT1' };
    test.afterEach(({ arrange }) => cleanUptime(arrange, own));

    test('a minute in which the screen asks counts as connected', { tag: ['@BR-1', '@TC-2'] }, async ({ page, browser, arrange }) => {
        const token = arrangeOutlet(arrange, own);
        arrange('screen.minutes', { ...OTHER, from_ago: 200, to_ago: 200 });
        arrange('screen.shift', { ...own, from_ago: 10 });

        const main = await openScreens(page, arrange, own);
        await expect(main.getByText('Layar terhubung (7 hari terakhir): 0% dari jam buka', { exact: true })).toBeVisible();

        const tv = await browser.newPage();
        const asked = tv.waitForResponse((response) => response.url().endsWith(`/layar/${token}/state`) && response.ok(), { timeout: 45_000 });
        await tv.goto(`/layar/${token}`);
        await asked;
        await tv.close();

        // The exact share depends on the minute the screen asked in: one of about eleven opening minutes.
        await page.reload();
        await expect(main.getByText(/^Layar terhubung \(7 hari terakhir\): [1-9]\d?% dari jam buka$/)).toBeVisible();
    });
});
