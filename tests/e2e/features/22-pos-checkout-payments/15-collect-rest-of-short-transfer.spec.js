import { test, expect } from '../../support/fixtures.js';
import { openPos } from '../../support/pos.js';
import { roles } from '../../support/roles.js';
import { cashSales, nonCash, signedIn, transferSale } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

// #646 BR-3: the rest of a short transfer is collected with Bayar selisih, by any method, in the shift that takes it.
test.describe('POS checkout: collect the rest of a short transfer', () => {
    test.describe.configure({ timeout: 240_000 });

    test('Bayar selisih takes the rest in cash in another shift and each shift counts what it received', { tag: ['@BR-3'] }, async ({ arrange, uniq, browser, asRole }) => {
        const { invoice, shift_id } = await transferSale(arrange, uniq, await asRole(cashier));
        const boss = await signedIn(browser, manager.email);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        await confirmTransfer(boss, { url: boss.url(), amount: 6000 });
        await expect(boss.getByText('Belum Lunas', { exact: true })).toBeVisible();

        const taking = arrange('pos.open-shift', { cashier: manager.email, cash: 100000 });
        // History lists a cashier's own sales only; another open shift of the outlet collects from the POS list (#530 BR-4).
        await openPos(boss);
        await boss.getByRole('button', { name: /Belum Lunas/ }).click();
        await boss.getByTestId('open-bills').getByRole('listitem').filter({ hasText: invoice }).getByRole('link', { name: 'Bayar selisih' }).click();

        // The list being left has other bills' "Bayar selisih" links too: wait for the sale's own page.
        await expect(boss).toHaveURL(new RegExp(`/dashboard/transactions/${invoice}/print`));
        await expect(boss.getByRole('button', { name: 'Bayar dengan cara lain' })).toBeVisible();
        await expect(boss.getByText('Bayar selisih', { exact: true })).toBeVisible();
        await expect(boss.getByText(/Sisa tagihan: Rp\s*4\.000/)).toBeVisible();
        await boss.getByRole('button', { name: 'Bayar dengan cara lain' }).click();
        await boss.getByLabel('Metode pembayaran').selectOption('cash');
        await boss.getByLabel('Uang diterima').fill('4000');
        await boss.getByRole('button', { name: 'Bayar', exact: true }).click();

        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('paid');
        // The sale's shift keeps the 6.000 transfer, the taking shift counts the 4.000 cash and no transfer.
        await boss.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(boss)).toHaveText(/Rp\s*6\.000/);
        await boss.goto(`/dashboard/cashier-shifts/${taking.shift_id}`);
        await expect(nonCash(boss)).toHaveText(/Rp\s*0$/);
        await expect(cashSales(boss)).toHaveText(/Rp\s*4\.000/);
    });
});
