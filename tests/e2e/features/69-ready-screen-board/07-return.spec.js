import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order, polled } from '../../support/ready-screen.js';

// REQ-012 AC-19: returned items no longer count, and the screen never says that anything was cancelled.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('a returned item drops out, and the number leaves when everything is returned', { tag: ['@REQ-012-AC-19'] }, async ({ page, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Retur'), flagged: 2 });
        arrange('kitchen.set-item', { invoice: sale.invoice, index: 0, status: 'preparing' });
        arrange('kitchen.set-item', { invoice: sale.invoice, index: 1, status: 'ready' });
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number]);

        // The item still being made is returned: what is left is ready.
        arrange('kitchen.return', { invoice: sale.invoice, index: 0 });
        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number], { timeout: 12_000 });
        await expect(page.locator('body')).not.toContainText(/dibatalkan/i);

        arrange('kitchen.return', { invoice: sale.invoice, index: 1 });
        await expect(numbers(page, 'Siap diambil')).toHaveCount(0, { timeout: 12_000 });
        await polled(page);
        await expect(numbers(page, 'Sedang dibuat')).toHaveCount(0);
        await expect(page.locator('body')).not.toContainText(/dibatalkan/i);
    });
});
