import { test } from '../../support/fixtures.js';
import { OTHER, arrangeOutlet, cleanUptime, expect, openScreens } from './uptime.js';

test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 "Layar terhubung": a dash with no opening minute in the window, nothing for an outlet without screens.
test.describe('order-ready screens: connected share, nothing to measure', () => {
    test.setTimeout(240_000);

    const own = { code: 'UPT3' };
    test.afterEach(({ arrange }) => cleanUptime(arrange, own));

    test('opening time before the first screen is not counted, and no screen shows no figure', { tag: ['@BR-4', '@BR-5', '@BR-7', '@TC-5'] }, async ({ page, arrange }) => {
        arrangeOutlet(arrange, own);
        arrange('screen.minutes', { ...OTHER, from_ago: 400, to_ago: 400 });
        // Over before the screen was made 200 minutes ago: counted, it would read 50%.
        arrange('screen.shift', { ...own, from_ago: 300, to_ago: 241 });
        arrange('screen.minutes', { ...own, from_ago: 300, to_ago: 271 });

        const main = await openScreens(page, arrange, own);
        const note = main.getByText('Jam buka = waktu ada shift kasir terbuka di outlet ini.', { exact: true });
        await expect(main.getByText('Layar terhubung (7 hari terakhir): -', { exact: true })).toBeVisible();
        await expect(note).toBeVisible();
        await expect(main.getByText(/dari jam buka/)).toHaveCount(0);

        arrange('screen.reset', own);
        await page.reload();
        await expect(main.getByText('Belum ada layar.')).toBeVisible();
        await expect(main.getByText(/Layar terhubung \(/)).toHaveCount(0);
        await expect(note).toHaveCount(0);
    });
});
