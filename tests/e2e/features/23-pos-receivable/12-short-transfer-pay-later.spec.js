import { test, expect } from '../../support/fixtures.js';
import { openPos, rupiah } from '../../support/pos.js';
import { roles } from '../../support/roles.js';
import { cashSales, nonCash, signedIn } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

// #648: a transfer received short on a Bayar Belakangan bill without a receivable leaves the bill owing the rest.
test.describe('POS: a short transfer on a pay-later bill', () => {
    test.describe.configure({ timeout: 240_000 });

    test('the bill keeps the money received, asks only the rest in Belum Lunas, and cash pays it', { tag: ['@BR-1', '@BR-2', '@BR-5'] }, async ({ arrange, browser, asRole }) => {
        const { shift_id } = arrange('pos.open-shift', { cash: 100000 });
        const { invoice } = arrange('posretry.pay-later-transfer');
        const boss = await signedIn(browser, manager.email);

        await confirmTransfer(boss, { url: `/dashboard/transactions/${invoice}/print`, amount: 6000 });

        await expect(boss.getByText(`Pembayaran sebagian untuk invoice ${invoice} dicatat: Rp 6.000 dari Rp 10.000. Sisa Rp 4.000 ditagih dengan Bayar selisih.`)).toBeVisible();
        await expect(boss.getByText('Belum Lunas', { exact: true })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('unpaid');

        const till = await asRole(cashier);
        await till.goto(`/dashboard/transactions/history?invoice=${invoice}`);
        await expect(till.getByRole('row').filter({ hasText: invoice }).getByRole('button', { name: 'Bayar selisih' })).toBeVisible();

        await openPos(till);
        await till.getByRole('button', { name: /Belum Lunas/ }).click();
        const row = till.getByTestId('open-bills').getByRole('listitem').filter({ hasText: invoice });
        await expect(row).toContainText(rupiah(4000));
        await row.getByRole('button', { name: 'Bayar selisih' }).click();
        const dialog = till.getByRole('dialog');
        await expect(dialog.getByText('Total tagihan', { exact: true }).locator('xpath=following-sibling::span')).toHaveText(/Rp\s*4\.000/);
        await dialog.getByLabel('Uang diterima').fill('4000');
        await dialog.getByRole('button', { name: 'Bayar', exact: true }).click();
        await till.waitForURL(new RegExp(`/transactions/${invoice}/print`));

        await expect(till.getByText('Lunas', { exact: true })).toBeVisible();
        await expect(till.getByText('2 tender', { exact: true })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('paid');
        // The 6.000 transfer and the 4.000 cash are each counted once.
        await boss.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(boss)).toHaveText(/Rp\s*6\.000/);
        await expect(cashSales(boss)).toHaveText(/Rp\s*4\.000/);
    });
});
