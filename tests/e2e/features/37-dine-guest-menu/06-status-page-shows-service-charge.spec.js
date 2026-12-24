import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// REQ-010 AC-05: a QR bill carries the outlet's service charge, and the cashier's bill names it.
test.describe('37-dine-guest-menu', () => {
    // The steps set the E2E outlet's bill rules and the suite shares that outlet: leave it as "never saved".
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    test('the status page and the cashier bill show the service charge', { tag: ['@REQ-010-AC-05'] }, async ({ asRole, page: guest, arrange, uniq }) => {
        const { table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const { product_id } = arrange('product', { title: uniq('Sate'), stock: 5, tax_rate: 11 });
        const { access_token } = arrange('dine.order', { token, product_id, qty: 2 });
        arrange('open-shift', { cashier: manager.email, cash: 100000 });
        arrange('billsettings.reset', {});
        arrange('billsettings.set', { service_charge_rate: 5 });

        // Before accept: an estimate with the service charge and the note that the final total comes at accept.
        await guest.goto(`/dine-order/${access_token}`);
        await expect(guest.getByText('Menunggu Konfirmasi', { exact: true })).toBeVisible();
        await expect(guest.getByText('Service charge', { exact: true }).locator('..')).toContainText(/Rp\s*1\.000/);
        await expect(guest.getByText(/Perkiraan\. Total akhir ditetapkan saat staf menerima pesanan Anda\./)).toBeVisible();

        const page = await asRole(manager);
        await page.goto('/dashboard/dine-orders');
        const card = page.locator('div.rounded-2xl', { hasText: table_name });
        await card.getByRole('button', { name: 'Terima' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Terima', exact: true }).click();

        // 20,000 items + 1,000 service charge + PPN (2,200 on the items + 110 on the service charge).
        const accepted = arrange('dine.order-state', { access_token, product_id });
        expect(accepted.grand_total).toBe(23310);

        // After accept: the stored figures, the estimate note gone.
        await expect(guest.getByTestId('dine-status')).toHaveText('Menunggu Pembayaran', { timeout: 30_000 });
        await expect(guest.getByText('Service charge', { exact: true }).locator('..')).toContainText(/Rp\s*1\.000/);
        await expect(guest.getByText('PPN 11%', { exact: true }).locator('..')).toContainText(/Rp\s*2\.310/);
        await expect(guest.getByText('Total', { exact: true }).locator('..')).toContainText(/Rp\s*23\.310/);
        await expect(guest.getByText(/Perkiraan\./)).toHaveCount(0);

        // The cashier's bill says what the total already includes.
        await page.goto(`/dashboard/transactions/history?invoice=${accepted.invoice}`);
        const row = page.getByRole('row').filter({ hasText: accepted.invoice });
        await row.getByRole('button', { name: 'Bayar' }).click();
        await expect(page.getByRole('dialog').getByText(/Sudah termasuk Service charge Rp\s*1\.000 · PPN Rp\s*2\.310/)).toBeVisible();
    });
});
