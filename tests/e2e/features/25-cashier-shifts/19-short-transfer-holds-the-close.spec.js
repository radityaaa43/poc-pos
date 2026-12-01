import { roles } from '../../support/roles.js';
import { cashier, closeRefused, describeShiftClose, expect, test } from '../../support/shift-close.js';
import { cashSales, nonCash, signedIn, transferSale } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const manager = roles.find((role) => role.key === 'manager');

// #646 BR-4: a short transfer receipt holds its shift close until the rest is collected.
describeShiftClose(() => {
    test('a short transfer holds the close until the rest is collected', { tag: ['@BR-4'] }, async ({ asRole, arrange, uniq, browser }) => {
        const till = await asRole(cashier);
        const { invoice, shift_id } = await transferSale(arrange, uniq, till);
        const boss = await signedIn(browser, manager.email);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        await confirmTransfer(boss, { url: boss.url(), amount: 6000 });
        await expect(boss.getByText('Belum Lunas', { exact: true })).toBeVisible();

        await till.goto(`/dashboard/cashier-shifts/${shift_id}`);
        const rows = till.getByRole('region', { name: 'Belum selesai' }).getByRole('listitem');
        await expect(rows).toHaveCount(1);
        await expect(rows).toContainText(invoice);
        await expect(rows).toContainText(/Split pembayaran belum lunas — sisa Rp\s*4\.000/);
        // Only the money received is in the recap.
        await expect(nonCash(till)).toHaveText(/Rp\s*6\.000/);
        await closeRefused(till, '100000');
        expect(arrange('shiftclose.state', { shift_id }).status).toBe('open');

        await till.goto(`/dashboard/transactions/${invoice}/print`);
        await till.getByRole('button', { name: 'Bayar dengan cara lain' }).click();
        await till.getByLabel('Metode pembayaran').selectOption('cash');
        await till.getByLabel('Uang diterima').fill('4000');
        await till.getByRole('button', { name: 'Bayar', exact: true }).click();
        await expect(till.getByText('Lunas', { exact: true })).toBeVisible();

        // Opening 100.000 + the 4.000 rest in cash.
        await till.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(cashSales(till)).toHaveText(/Rp\s*4\.000/);
        await till.getByRole('spinbutton').fill('104000');
        await till.getByRole('button', { name: 'Finalisasi Closing' }).click();
        await expect(till.getByText('Shift Closed', { exact: true })).toBeVisible();
        expect(arrange('shiftclose.state', { shift_id })).toMatchObject({ cash_sales_total: 4000, non_cash_sales_total: 6000 });
    });
});
