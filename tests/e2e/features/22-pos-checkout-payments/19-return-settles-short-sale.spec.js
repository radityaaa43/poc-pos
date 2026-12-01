import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { signedIn } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const manager = roles.find((role) => role.key === 'manager');

// #647 BR-3: a return that brings the sale under the money received settles it and flags the excess.
test.describe('POS checkout: a return settles a short transfer', () => {
    test.describe.configure({ timeout: 240_000 });

    test('the sale becomes Lunas with the excess to refund by hand', { tag: ['@BR-3'] }, async ({ arrange, browser }) => {
        // The manager's own sale: Riwayat lists only the signed-in user's sales, and Retur starts there.
        arrange('pos.open-shift', { cashier: manager.email, cash: 100000 });
        const sale = arrange('shiftclose.transfer-sale', { cashier: manager.email }); // 20.000: 2 x 10.000, the transfer waiting
        const boss = await signedIn(browser, manager.email);
        await boss.goto(`/dashboard/transactions/${sale.invoice}/print`);
        await confirmTransfer(boss, { url: boss.url(), amount: 15000 });
        await expect(boss.getByText('Belum Lunas', { exact: true })).toBeVisible();

        await boss.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        await boss.getByRole('link', { name: 'Retur', exact: true }).click();
        await boss.getByRole('spinbutton').fill('1');
        await boss.getByPlaceholder('Alasan retur').fill('Kemasan rusak');
        await boss.getByRole('button', { name: 'Buat Draft' }).click();
        await boss.getByRole('button', { name: 'Selesaikan Retur' }).click();
        await expect(boss.getByText('Completed', { exact: true })).toBeVisible({ timeout: 30_000 });

        await boss.goto(`/dashboard/transactions/${sale.invoice}/print`);
        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();
        // The receipt carries the refund notice; the Bayar ganda mark is on the Riwayat row.
        await expect(boss.getByRole('status').filter({ hasText: 'Kelebihan bayar' })).toContainText(/Kelebihan bayar Rp\s*5\.000 setelah retur — refund manual\./);
        await boss.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        await expect(boss.getByRole('row').filter({ hasText: sale.invoice })).toContainText('Bayar ganda — refund manual');
        expect(arrange('shiftclose.sale-state', { invoice: sale.invoice }).audit['payment.overpaid_after_return']).toBe(1);
    });
});
