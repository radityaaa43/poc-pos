import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { closeBoard, numbers, openBoard, order, polled } from '../../support/ready-screen.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-012 AC-18: the screen drops a number after the outlet's 15 minutes, or after 2 hours of making; the order stays.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('timed-out numbers leave the screen and can still be handed over', { tag: ['@REQ-012-AC-18', '@BR-6'] }, async ({ page, asRole, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const left = order(arrange, { prefix: uniq('Lewat') });
        arrange('kitchen.set-item', { invoice: left.invoice, status: 'ready', ready_ago: 16 * 60 });
        const stale = order(arrange, { prefix: uniq('Lama') });
        arrange('kitchen.set-item', { invoice: stale.invoice, status: 'preparing', accepted_ago: 121 * 60 });
        const shown = order(arrange, { prefix: uniq('Masih') });
        arrange('kitchen.set-item', { invoice: shown.invoice, status: 'ready', ready_ago: 14 * 60 });

        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Siap diambil')).toHaveText([shown.number]);
        await expect(numbers(page, 'Sedang dibuat')).toHaveCount(0);

        const kitchen = await asRole(cashier);
        await kitchen.goto('/dashboard/kitchen');
        await expect(kitchen.locator('article', { hasText: stale.invoice })).toBeVisible();
        const card = kitchen.locator('article', { hasText: left.invoice });
        const handOver = card.getByRole('listitem').getByRole('button', { name: 'Serahkan', exact: true });
        await expect(handOver).toBeEnabled();
        await handOver.click();
        await expect(card).toHaveCount(0);
    });
});
