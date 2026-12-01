import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order, polled } from '../../support/ready-screen.js';

// REQ-012 AC-30: a screen of one outlet never shows another outlet's numbers.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    // Its own outlet, so the shared one is never changed; left inactive afterwards.
    const own = { code: 'SCRB' };
    test.afterEach(({ arrange }) => {
        arrange('screen.reset', own);
        arrange('queue.reset', own);
        arrange('screen.outlet', { ...own, is_active: 0, is_sales_enabled: 0 });
    });

    test('another outlet\'s screen stays empty while this outlet sells', { tag: ['@REQ-012-AC-30'] }, async ({ page, browser, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        arrange('screen.outlet', own);
        arrange('screen.reset', own);
        arrange('screen.setting', { ...own, enabled: 1 });
        const theirs = arrange('screen.create', own).tokens[0];
        const context = await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' });
        const other = await context.newPage();
        await page.goto(`/layar/${token}`);
        await other.goto(`/layar/${theirs}`);

        const sale = order(arrange, { prefix: uniq('Cabang') });

        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number], { timeout: 12_000 });
        await polled(other);
        await expect(other.getByRole('heading', { level: 1 })).toHaveText('Outlet SCRB');
        await expect(other.getByRole('listitem')).toHaveCount(0);
        await context.close();
    });
});
