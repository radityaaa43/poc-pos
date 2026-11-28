import { confirmPassword, signIn } from '../../support/platform.js';
import { describeShiftClose, expect, test } from '../../support/shift-close.js';

const nonCash = (page) => page.getByText('Penjualan Non Tunai', { exact: true }).locator('xpath=following-sibling::p');

// #529 BR-1.
describeShiftClose(() => {
    test('a waiting single bank transfer is not non-cash; confirmed in Riwayat it counts Rp 20.000', async ({ arrange, page }) => {
        const { shift_id } = arrange('open-shift', { cashier: 'manager@e2e.test', cash: 100000 });
        const sale = arrange('shiftclose.transfer-sale', { cashier: 'manager@e2e.test' });

        await signIn(page, 'manager@e2e.test');
        await page.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(page)).toHaveText(/Rp\s*0$/);

        await confirmPassword(page);
        await page.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        const row = page.getByRole('row').filter({ hasText: sale.invoice });
        await row.getByRole('button', { name: 'Pending - Konfirmasi' }).click();
        await page.getByRole('button', { name: 'Konfirmasi Lunas' }).click();
        await expect(row).toContainText('Lunas');

        expect(arrange('shiftclose.sale-state', { invoice: sale.invoice }).payment_status).toBe('paid');
        expect(arrange('shiftclose.state', { shift_id })).toMatchObject({ non_cash_sales_total: 20000 });
        await page.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(page)).toHaveText(/Rp\s*20\.000$/);
    });

    // BR-3 (Jumlah diterima + excess) lands after #523 merges; see PR body.
});
