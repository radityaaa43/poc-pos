import { test } from '../../support/fixtures.js';
import { OTHER, arrangeOutlet, cleanUptime, expect, openScreens } from './uptime.js';

test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 "Layar terhubung": the figure in English, for the outlet of the page only.
test.describe('order-ready screens: connected share, own outlet', () => {
    test.setTimeout(240_000);

    const own = { code: 'UPT4' };
    test.afterEach(({ arrange }) => cleanUptime(arrange, own));

    test('another outlet never changes the figure, shown in English', { tag: ['@BR-6', '@BR-2', '@BR-7'] }, async ({ page, arrange }) => {
        arrangeOutlet(arrange, own);
        arrange('screen.minutes', { ...OTHER, from_ago: 200, to_ago: 200 });
        arrange('screen.shift', { ...own, from_ago: 120, to_ago: 61 });
        arrange('screen.minutes', { ...own, from_ago: 120, to_ago: 91 });
        // The other outlet's minutes over the unconnected half, and a shift of its own: neither may count.
        arrange('screen.minutes', { ...OTHER, from_ago: 90, to_ago: 61 });
        arrange('screen.shift', { ...OTHER, from_ago: 50, to_ago: 20 });

        const main = await openScreens(page, arrange, own, 'en');
        const note = main.getByText('Opening hours = time with an open cashier shift at this outlet.', { exact: true });
        await expect(main.getByText('Screens connected (last 7 days): 50% of opening hours', { exact: true })).toBeVisible();
        await expect(note).toBeVisible();

        arrange('screen.minutes-reset', {});
        await page.reload();
        await expect(main.getByText('Screens connected (last 7 days): -', { exact: true })).toBeVisible();
        await expect(note).toBeVisible();
    });
});
