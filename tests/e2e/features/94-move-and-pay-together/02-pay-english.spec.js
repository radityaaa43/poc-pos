import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-009 AC-22: the pay-together picker, the per-table list and the cash form read in English too.
test.describe('94-move-and-pay-together', () => {
    test('the pay-together picker and cash form read in English', { tag: ['@REQ-009-AC-22'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const first = arrange('dine.table', { area: uniq('Area'), name: uniq('Meja A') });
        const second = arrange('dine.table', { area: uniq('Area'), name: uniq('Meja B') });
        const product = arrange('product', { title: uniq('Nasi'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        arrange('dine.order', { token: first.token, product_id: product.product_id, qty: 1, accept: 1 });
        arrange('dine.order', { token: second.token, product_id: product.product_id, qty: 2, accept: 1 });

        const page = await asRole(cashier);
        // Only the browser's language: changing the shared user's saved language would affect other steps.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto(`/dashboard/dine/tables/${first.table_id}/bill`);

        await expect(page.getByRole('heading', { name: 'Pay with other tables' })).toBeVisible();
        await expect(page.getByTestId(`together-table-${second.table_id}`)).toBeVisible();

        await page.getByTestId(`together-table-${second.table_id}`).check();
        await page.getByTestId('together-apply').click();
        await page.waitForURL(/with/);

        await expect(page.getByRole('heading', { name: 'Per table' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Pay together' })).toBeVisible();
        await expect(page.getByText('Cash received')).toBeVisible();
        await expect(page.getByTestId('pay-together')).toHaveText('Pay together');
    });
});
