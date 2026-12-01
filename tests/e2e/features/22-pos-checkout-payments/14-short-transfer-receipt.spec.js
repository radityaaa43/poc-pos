import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { nonCash, signedIn, transferSale } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

// #646 BR-1, BR-5: a transfer received short is recorded as a part payment; a receipt above the ask stays an excess.
test.describe('POS checkout: a short transfer receipt', () => {
    test.describe.configure({ timeout: 240_000 });

    test('a pay-now transfer received short records what arrived and leaves the rest owed', { tag: ['@BR-1'] }, async ({ arrange, uniq, browser, asRole }) => {
        const till = await asRole(cashier);
        const { invoice } = await transferSale(arrange, uniq, till);
        const boss = await signedIn(browser, manager.email);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        const receipt = boss.url();

        await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();
        await boss.getByLabel('Jumlah diterima').fill('6000');
        await expect(boss.getByRole('status').filter({ hasText: 'Jumlah diterima kurang' }))
            .toHaveText('Jumlah diterima kurang Rp 4.000. Sisanya ditagih lewat Bayar selisih.');

        await confirmTransfer(boss, { url: receipt, amount: 6000 });

        await expect(boss.getByText(`Pembayaran sebagian untuk invoice ${invoice} dicatat: Rp 6.000 dari Rp 10.000. Sisa Rp 4.000 ditagih dengan Bayar selisih.`)).toBeVisible();
        await expect(boss.getByText('Belum Lunas', { exact: true })).toBeVisible();
        await expect(boss.getByText(/Sisa tagihan: Rp\s*4\.000/)).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('unpaid');
        // The sale's own cashier also gets Bayar selisih on the row in History.
        await till.goto(`/dashboard/transactions/history?invoice=${invoice}`);
        await expect(till.getByRole('row').filter({ hasText: invoice }).getByRole('link', { name: 'Bayar selisih' })).toBeVisible();
    });

    test('an amount of zero is refused under the field and nothing is recorded', { tag: ['@BR-1'] }, async ({ arrange, uniq, browser, asRole }) => {
        const { invoice } = await transferSale(arrange, uniq, await asRole(cashier));
        const boss = await signedIn(browser, manager.email);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);

        await confirmTransfer(boss, { url: boss.url(), amount: 0 });

        await expect(boss.getByRole('alert')).toContainText('Jumlah diterima harus angka bulat minimal Rp 1.');
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('pending');
    });

    test('a receipt above the ask pays the sale and flags the excess for a manual refund', { tag: ['@BR-5'] }, async ({ arrange, uniq, browser, asRole }) => {
        const { invoice, shift_id } = await transferSale(arrange, uniq, await asRole(cashier));
        const boss = await signedIn(browser, manager.email);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);

        await confirmTransfer(boss, { url: boss.url(), amount: 12000 });

        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();
        await expect(boss.getByRole('status').filter({ hasText: 'Kelebihan bayar' })).toContainText(/Rp\s*2\.000/);
        await boss.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(boss)).toHaveText(/Rp\s*10\.000/);
    });
});
