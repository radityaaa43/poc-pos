import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// REQ-010 TC-11 / BR-3: a tax-inclusive price already holds its PPN, so the bill reports it once and never adds it.
test.describe('37-dine-guest-menu', () => {
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    test('an inclusive 111,000 menu totals 111,000 and reports the PPN inside it', { tag: ['@BR-3', '@TC-11'] }, async ({ asRole, page: guest, arrange, uniq }) => {
        const { table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const { product_id } = arrange('product', { title: uniq('Paket'), stock: 5, sell_price: 111000, tax_rate: 11, tax_type: 'inclusive' });
        const { access_token } = arrange('dine.order', { token, product_id, qty: 1 });
        arrange('open-shift', { cashier: manager.email, cash: 100000 });
        arrange('billsettings.reset', {});

        const page = await asRole(manager);
        await page.goto('/dashboard/dine-orders');
        const card = page.locator('div.rounded-2xl', { hasText: table_name });
        page.once('dialog', (confirm) => confirm.accept());
        await card.getByRole('button', { name: 'Terima' }).click();

        const accepted = arrange('dine.order-state', { access_token, product_id });
        expect(accepted.grand_total).toBe(111000);

        await guest.goto(`/dine-order/${access_token}`);
        await expect(guest.getByTestId('dine-status')).toHaveText('Menunggu Pembayaran');
        await expect(guest.getByText('Subtotal', { exact: true }).locator('..')).toContainText(/Rp\s*111\.000/);
        await expect(guest.getByText(/Termasuk PPN 11%:\s*Rp\s*11\.000/)).toBeVisible();
        await expect(guest.getByText('Total', { exact: true }).locator('..')).toContainText(/Rp\s*111\.000/);
    });
});
