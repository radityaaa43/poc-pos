import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { closeBoard, numbers, openBoard, order, polled } from '../../support/ready-screen.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-012 AC-15: ready only when every item of every station is ready.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('a number moves to ready after the last station presses Siap', { tag: ['@REQ-012-AC-15', '@BR-5'] }, async ({ page, asRole, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Stasiun'), flagged: 2, station: uniq('Bar') });
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number]);

        const kitchen = await asRole(cashier);
        await kitchen.goto('/dashboard/kitchen');
        const card = kitchen.locator('article', { hasText: sale.invoice });
        const [first, second] = sale.flagged.map((title) => card.getByRole('listitem').filter({ hasText: title }));
        const finish = async (item) => {
            await item.getByRole('button', { name: 'Mulai buat', exact: true }).click();
            await item.getByRole('button', { name: 'Siap', exact: true }).click();
            await expect(item.getByRole('button', { name: 'Serahkan', exact: true })).toBeVisible();
        };

        await finish(first);
        await polled(page);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number]);
        await expect(numbers(page, 'Siap diambil')).toHaveCount(0);

        await finish(second);
        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number], { timeout: 12_000 });
        await expect(numbers(page, 'Sedang dibuat')).toHaveCount(0);
    });
});
