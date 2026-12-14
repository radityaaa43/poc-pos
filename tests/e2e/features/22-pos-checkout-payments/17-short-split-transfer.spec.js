import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { signedIn } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

// #647 BR-1, BR-4: only the transfer part of a split sale is short; Bayar selisih collects the rest.
test.describe('POS checkout: a short transfer part of a split sale', () => {
    test.describe.configure({ timeout: 240_000 });

    test('what arrived is recorded, the cash part stays and the rest is asked for with Bayar selisih', { tag: ['@BR-1', '@BR-4'] }, async ({ arrange, asRole, browser }) => {
        arrange('pos.open-shift', { cash: 100000 });
        const split = arrange('shiftclose.split-sale'); // 20.000: 5.000 cash paid, 15.000 transfer waiting
        const boss = await signedIn(browser, manager.email);
        await boss.goto(`/dashboard/transactions/${split.invoice}/print`);
        const receipt = boss.url();

        await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();
        await boss.getByLabel('Jumlah diterima').fill('10000');
        await expect(boss.getByRole('status').filter({ hasText: 'Jumlah diterima kurang' }))
            .toHaveText('Jumlah diterima kurang Rp 5.000. Sisanya ditagih lewat Bayar selisih.');
        await confirmTransfer(boss, { url: receipt, amount: 10000 });

        await expect(boss.getByText(`Pembayaran sebagian untuk invoice ${split.invoice} dicatat: Rp 10.000 dari Rp 15.000. Sisa Rp 5.000 ditagih dengan Bayar selisih.`)).toBeVisible();
        await expect(boss.getByText('Belum Lunas', { exact: true })).toBeVisible();
        await expect(boss.getByText(/Sisa tagihan: Rp\s*5\.000/)).toBeVisible();

        const till = await asRole(cashier);
        await till.goto('/dashboard/transactions');
        await till.getByRole('button', { name: /Belum Lunas/ }).click();
        const row = till.getByRole('listitem').filter({ hasText: split.invoice });
        await expect(row).toContainText(/Rp\s*5\.000/);
        await row.getByRole('link', { name: 'Bayar selisih' }).click();
        await till.getByRole('button', { name: 'Bayar dengan cara lain' }).click();
        await till.getByLabel('Metode pembayaran').selectOption('cash');
        await till.getByLabel('Uang diterima').fill('5000');
        await till.getByRole('button', { name: 'Bayar', exact: true }).click();

        await expect(till.getByText('Lunas', { exact: true })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice: split.invoice }).payment_status).toBe('paid');
    });
});
