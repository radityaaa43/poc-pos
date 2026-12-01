import { confirmPassword, signIn } from '../../support/platform.js';
import { describeShiftClose, expect, test } from '../../support/shift-close.js';

const nonCash = (page) => page.getByText('Penjualan Non Tunai', { exact: true }).locator('xpath=following-sibling::p');

// #529 BR-1.
describeShiftClose(() => {
    test('a waiting single bank transfer is not non-cash; confirmed in Riwayat it counts Rp 20.000', { tag: ['@BR-1'] }, async ({ arrange, page }) => {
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
        // An open shift's stored columns are still empty; the page below reads the live recap, which is what BR-1 is about.
        await page.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(page)).toHaveText(/Rp\s*20\.000$/);
    });

    // BR-3 (Jumlah diterima + excess). After #523's dialog this step lands; keep the arrange self-contained: a return
    // recorded while the transfer waited makes the sale owe 10.000, so the 20.000 the bank shows holds 10.000 excess.
    test('a receipt above what the sale still owes is flagged and the recap keeps only the owed amount', { tag: ['@BR-3'] }, async ({ arrange, page }) => {
        const { shift_id } = arrange('open-shift', { cashier: 'manager@e2e.test', cash: 100000 });
        const sale = arrange('shiftclose.transfer-sale', { cashier: 'manager@e2e.test' });
        arrange('paylater.return', { invoice: sale.invoice, qty: 1 });

        await signIn(page, 'manager@e2e.test');
        await page.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(page)).toHaveText(/Rp\s*0$/);

        await confirmPassword(page);
        await page.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        const row = page.getByRole('row').filter({ hasText: sale.invoice });
        await row.getByRole('button', { name: 'Pending - Konfirmasi' }).click();
        // The dialog is prefilled with the 20.000 the transfer asked, which is what the bank showed.
        await expect(page.getByLabel('Jumlah diterima')).toHaveValue('20000');
        await page.getByRole('button', { name: 'Konfirmasi Lunas' }).click();
        await expect(row).toContainText('Lunas');
        await expect(row).toContainText('Bayar ganda — refund manual');

        expect(arrange('shiftclose.sale-state', { invoice: sale.invoice }).audit['payment.overpaid_after_return']).toBe(1);
        await page.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(page)).toHaveText(/Rp\s*10\.000$/);
    });
});
