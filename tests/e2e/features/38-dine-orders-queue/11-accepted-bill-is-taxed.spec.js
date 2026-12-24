import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// REQ-010 AC-03 / AC-07: a QR bill at a PPN outlet is taxed like the POS sale of the same items, and the cashier
// sees the PPN the total already adds.
test.describe('38-dine-orders-queue', () => {
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    test('accepting a guest order stores the POS PPN on the bill', { tag: ['@REQ-010-AC-03', '@REQ-010-AC-07'] }, async ({ asRole, page: guest, arrange, uniq }) => {
        const { table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const { product_id } = arrange('product', { title: uniq('Ayam'), stock: 5, tax_rate: 11 });
        const { access_token } = arrange('dine.order', { token, product_id, qty: 2 });
        arrange('open-shift', { cashier: manager.email, cash: 100000 });
        // A default PPN outlet: no service charge, the product's 11 % PPN added on top.
        arrange('billsettings.reset', {});

        const page = await asRole(manager);
        await page.goto('/dashboard/dine-orders');
        const card = page.locator('div.rounded-2xl', { hasText: table_name });
        await card.getByRole('button', { name: 'Terima' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Terima', exact: true }).click();

        // The same items at the POS: 20,000 + 11 % = 22,200.
        const accepted = arrange('dine.order-state', { access_token, product_id });
        expect(accepted.grand_total).toBe(22200);

        await guest.goto(`/dine-order/${access_token}`);
        await expect(guest.getByTestId('dine-status')).toHaveText('Menunggu Pembayaran');
        await expect(guest.getByText('Subtotal', { exact: true }).locator('..')).toContainText(/Rp\s*20\.000/);
        await expect(guest.getByText('PPN 11%', { exact: true }).locator('..')).toContainText(/\+\s*Rp\s*2\.200/);
        // AC-03/TC-07: a 0% outlet adds no service charge, so its row never renders.
        await expect(guest.getByText('Service charge', { exact: true })).toHaveCount(0);
        await expect(guest.getByText('Total', { exact: true }).locator('..')).toContainText(/Rp\s*22\.200/);
        // The PPN charged on top is never worded like the part an inclusive price already holds.
        await expect(guest.getByText(/Termasuk PPN/)).toHaveCount(0);

        // The cashier's open bill names the PPN inside the total.
        await page.goto(`/dashboard/transactions/history?invoice=${accepted.invoice}`);
        const row = page.getByRole('row').filter({ hasText: accepted.invoice });
        await row.getByRole('button', { name: 'Bayar' }).click();
        await expect(page.getByRole('dialog').getByText(/Sudah termasuk PPN Rp\s*2\.200/)).toBeVisible();
    });
});
