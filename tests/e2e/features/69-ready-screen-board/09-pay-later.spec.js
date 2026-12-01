import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { closeBoard, numbers, openBoard, order, polled } from '../../support/ready-screen.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-012 AC-21: an unpaid pay-later order shows like any other; only the staff see that it is unpaid.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('an unpaid pay-later number is listed without its payment state', { tag: ['@REQ-012-AC-21'] }, async ({ page, asRole, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Nanti'), pay_later: 1 });
        arrange('kitchen.set-item', { invoice: sale.invoice, status: 'ready' });

        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number]);
        await expect(page.locator('body')).not.toContainText(/belum lunas|unpaid|Rp/i);

        const kitchen = await asRole(cashier);
        await kitchen.goto('/dashboard/kitchen');
        const card = kitchen.locator('article', { hasText: sale.invoice });
        await expect(card).toContainText('Belum lunas');
        await expect(card.getByRole('listitem').getByRole('button', { name: 'Serahkan', exact: true })).toBeVisible();
    });
});
