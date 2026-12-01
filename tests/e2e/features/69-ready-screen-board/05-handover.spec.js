import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { closeBoard, numbers, openBoard, order, polled } from '../../support/ready-screen.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-012 AC-17: a number stays while something is still to be handed over, and leaves with the last item.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('the number leaves when the last ready item is handed over', { tag: ['@REQ-012-AC-17', '@BR-6'] }, async ({ page, asRole, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Serah'), flagged: 2 });
        for (const index of [0, 1]) arrange('kitchen.set-item', { invoice: sale.invoice, index, status: 'ready' });
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number]);

        const kitchen = await asRole(cashier);
        await kitchen.goto('/dashboard/kitchen');
        const items = kitchen.locator('article', { hasText: sale.invoice }).getByRole('listitem');
        await items.filter({ hasText: sale.flagged[0] }).getByRole('button', { name: 'Serahkan', exact: true }).click();
        await expect(items).toHaveCount(1);
        await polled(page);
        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number]);

        await items.getByRole('button', { name: 'Serahkan', exact: true }).click();
        await expect(items).toHaveCount(0);
        await expect(numbers(page, 'Siap diambil')).toHaveCount(0, { timeout: 12_000 });
        await expect(numbers(page, 'Sedang dibuat')).toHaveCount(0);
    });
});
