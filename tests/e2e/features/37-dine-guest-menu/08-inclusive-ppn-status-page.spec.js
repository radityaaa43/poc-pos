import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// REQ-010 BR-3 / TC-11: a tax-inclusive price already holds its PPN, so the bill reports it once and never adds it.
test.describe('37-dine-guest-menu', () => {
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    const accept = async (asRole, table_name) => {
        const page = await asRole(manager);
        await page.goto('/dashboard/dine-orders');
        const card = page.locator('div.rounded-2xl', { hasText: table_name });
        await card.getByRole('button', { name: 'Terima' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Terima', exact: true }).click();

        return page;
    };

    test('an inclusive 111,000 menu totals 111,000, is paid at the counter and reports the PPN inside it', { tag: ['@BR-3', '@TC-11'] }, async ({ asRole, page: guest, arrange, uniq }) => {
        const { table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const { product_id } = arrange('product', { title: uniq('Paket'), stock: 5, sell_price: 111000, tax_rate: 11, tax_type: 'inclusive' });
        const { access_token } = arrange('dine.order', { token, product_id, qty: 1 });
        arrange('open-shift', { cashier: manager.email, cash: 100000 });
        arrange('billsettings.reset', {});

        const page = await accept(asRole, table_name);

        const accepted = arrange('dine.order-state', { access_token, product_id });
        expect(accepted.grand_total).toBe(111000);

        await guest.goto(`/dine-order/${access_token}`);
        await expect(guest.getByTestId('dine-status')).toHaveText('Menunggu Pembayaran');
        await expect(guest.getByText('Subtotal', { exact: true }).locator('..')).toContainText(/Rp\s*111\.000/);
        await expect(guest.getByText(/Termasuk PPN 11%:\s*Rp\s*11\.000/)).toBeVisible();
        await expect(guest.getByText('Total', { exact: true }).locator('..')).toContainText(/Rp\s*111\.000/);
        await expect(guest.getByText('PPN 11%', { exact: true })).toHaveCount(0);

        // Paying at the counter charges the price once: no PPN is added at the till.
        await page.goto(`/dashboard/transactions/history?invoice=${accepted.invoice}`);
        const row = page.getByRole('row').filter({ hasText: accepted.invoice });
        await row.getByRole('button', { name: 'Bayar' }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog.getByText('Total tagihan', { exact: true }).locator('..')).toContainText(/Rp\s*111\.000/);
        await expect(dialog.getByText(/Termasuk PPN 11%:\s*Rp\s*11\.000/)).toBeVisible();
        await dialog.getByLabel('Uang diterima').fill('111000');
        await dialog.getByRole('button', { name: 'Bayar', exact: true }).click();
        await page.waitForURL(new RegExp(`/transactions/${accepted.invoice}/print`));

        // TC-11 on the receipt too: the printed sale reports the included PPN and never adds it.
        await expect(page.getByText('Termasuk PPN 11%', { exact: true }).first().locator('..')).toContainText(/Rp\s*11\.000/);

        expect(arrange('dine.order-state', { access_token, product_id })).toMatchObject({
            payment_status: 'paid', cash: 111000, change: 0, grand_total: 111000,
        });

        // The stored bill is unchanged after the payment.
        await guest.reload();
        await expect(guest.getByText(/Termasuk PPN 11%:\s*Rp\s*11\.000/)).toBeVisible();
        await expect(guest.getByText('Total', { exact: true }).locator('..')).toContainText(/Rp\s*111\.000/);
    });

    test('an exclusive 100,000 menu shows + PPN 11% and 111,000, so the two never look alike', { tag: ['@BR-3', '@TC-11'] }, async ({ asRole, page: guest, arrange, uniq }) => {
        const { table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const { product_id } = arrange('product', { title: uniq('Menu'), stock: 5, sell_price: 100000, tax_rate: 11, tax_type: 'exclusive' });
        const { access_token } = arrange('dine.order', { token, product_id, qty: 1 });
        arrange('open-shift', { cashier: manager.email, cash: 100000 });
        arrange('billsettings.reset', {});

        await accept(asRole, table_name);

        expect(arrange('dine.order-state', { access_token, product_id }).grand_total).toBe(111000);

        await guest.goto(`/dine-order/${access_token}`);
        await expect(guest.getByTestId('dine-status')).toHaveText('Menunggu Pembayaran');
        await expect(guest.getByText('PPN 11%', { exact: true }).locator('..')).toContainText(/\+\s*Rp\s*11\.000/);
        await expect(guest.getByText('Total', { exact: true }).locator('..')).toContainText(/Rp\s*111\.000/);
        await expect(guest.getByText(/Termasuk PPN/)).toHaveCount(0);
    });
});
