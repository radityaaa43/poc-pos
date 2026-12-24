import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// REQ-010 AC-06: a PB1 outlet charges PB1 on a QR bill instead of the product PPN, as at the POS.
test.describe('37-dine-guest-menu', () => {
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    test('the status page shows PB1, not the product PPN', { tag: ['@REQ-010-AC-06'] }, async ({ asRole, page: guest, arrange, uniq }) => {
        const { table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        // The product carries PPN 11 %, which a PB1 outlet ignores.
        const { product_id } = arrange('product', { title: uniq('Nasi'), stock: 5, tax_rate: 11 });
        const { access_token } = arrange('dine.order', { token, product_id, qty: 2 });
        arrange('open-shift', { cashier: manager.email, cash: 100000 });
        arrange('billsettings.reset', {});
        arrange('billsettings.set', { tax_kind: 'pb1', pb1_rate: 10 });

        await guest.goto(`/dine-order/${access_token}`);
        await expect(guest.getByText('PB1 10%', { exact: true }).locator('..')).toContainText(/Rp\s*2\.000/);
        await expect(guest.getByText('PPN 11%', { exact: true })).toHaveCount(0);

        const page = await asRole(manager);
        await page.goto('/dashboard/dine-orders');
        const card = page.locator('div.rounded-2xl', { hasText: table_name });
        await card.getByRole('button', { name: 'Terima' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Terima', exact: true }).click();

        // 10 % of 20,000; no PPN on the products.
        const accepted = arrange('dine.order-state', { access_token, product_id });
        expect(accepted.grand_total).toBe(22000);

        await expect(guest.getByTestId('dine-status')).toHaveText('Menunggu Pembayaran', { timeout: 30_000 });
        await expect(guest.getByText('PB1 10%', { exact: true }).locator('..')).toContainText(/Rp\s*2\.000/);
        await expect(guest.getByText('Total', { exact: true }).locator('..')).toContainText(/Rp\s*22\.000/);
        await expect(guest.getByText('PPN 11%', { exact: true })).toHaveCount(0);
    });
});
