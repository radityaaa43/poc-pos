import { test } from '../../support/fixtures.js';
import { OTHER, arrangeOutlet, cleanUptime, expect, openScreens } from './uptime.js';

test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 "Layar terhubung": connected opening minutes ÷ opening minutes, overlapping shifts counted once.
test.describe('order-ready screens: connected share, figure', () => {
    test.setTimeout(240_000);

    const own = { code: 'UPT2' };
    test.afterEach(({ arrange }) => cleanUptime(arrange, own));

    test('half of the opening minutes had a screen, each minute counted once', { tag: ['@BR-2', '@BR-3', '@TC-4'] }, async ({ page, arrange }) => {
        arrangeOutlet(arrange, own);
        arrange('screen.minutes', { ...OTHER, from_ago: 200, to_ago: 200 });
        // 60 opening minutes (120 to 61 minutes ago), a screen in 30 of them.
        arrange('screen.shift', { ...own, from_ago: 120, to_ago: 61 });
        arrange('screen.minutes', { ...own, from_ago: 120, to_ago: 91 });

        const main = await openScreens(page, arrange, own);
        const figure = main.getByText('Layar terhubung (7 hari terakhir): 50% dari jam buka', { exact: true });
        await expect(figure).toBeVisible();
        await expect(main.getByText('Jam buka = waktu ada shift kasir terbuka di outlet ini.', { exact: true })).toBeVisible();

        // A second shift inside the first: counted twice, the figure would drop below 40%.
        arrange('screen.shift', { ...own, from_ago: 90, to_ago: 70 });
        await page.reload();
        await expect(figure).toBeVisible();
    });
});
