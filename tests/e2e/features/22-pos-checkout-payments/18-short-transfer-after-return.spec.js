import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { signedIn } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const manager = roles.find((role) => role.key === 'manager');

// #647 BR-2, BR-4: after a return the sale owes less; a short receipt is measured against that.
test.describe('POS checkout: a short transfer on a returned sale', () => {
    test.describe.configure({ timeout: 240_000 });

    test('the rest after the return is asked for and Bayar selisih collects it', { tag: ['@BR-2', '@BR-4'] }, async ({ arrange, browser }) => {
        arrange('pos.open-shift', { cash: 100000 });
        const sale = arrange('shiftclose.transfer-sale'); // 20.000: 2 x 10.000, the transfer waiting
        arrange('paylater.return', { invoice: sale.invoice, qty: 1 });
        const boss = await signedIn(browser, manager.email);
        arrange('pos.open-shift', { cashier: manager.email, cash: 100000 });
        await boss.goto(`/dashboard/transactions/${sale.invoice}/print`);
        const receipt = boss.url();

        await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();
        await boss.getByLabel('Jumlah diterima').fill('5000');
        await expect(boss.getByRole('status').filter({ hasText: 'Jumlah diterima kurang' }))
            .toHaveText('Jumlah diterima kurang Rp 5.000. Sisanya ditagih lewat Bayar selisih.');
        await confirmTransfer(boss, { url: receipt, amount: 5000 });

        await expect(boss.getByText('Belum Lunas', { exact: true })).toBeVisible();
        await expect(boss.getByText(/Sisa tagihan: Rp\s*5\.000/)).toBeVisible();
        await expect(boss.getByText('Sisa tagihan', { exact: true }).locator('xpath=following-sibling::span')).toHaveText(/Rp\s*5\.000/);
        await boss.getByRole('button', { name: 'Bayar dengan cara lain' }).click();
        await boss.getByLabel('Metode pembayaran').selectOption('cash');
        await boss.getByLabel('Uang diterima').fill('5000');
        await boss.getByRole('button', { name: 'Bayar', exact: true }).click();

        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice: sale.invoice }).payment_status).toBe('paid');
    });
});
