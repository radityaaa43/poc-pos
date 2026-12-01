import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { nonCash, signedIn } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const manager = roles.find((role) => role.key === 'manager');

// #646 BR-2: a short transfer confirmed after the sale's shift closed counts in the confirming cashier's open shift.
test.describe('POS checkout: a short transfer received after the shift closed', () => {
    test.describe.configure({ timeout: 240_000 });

    test('the money counts in the confirming shift and the closed recap stays', { tag: ['@BR-2'] }, async ({ arrange, browser }) => {
        const late = arrange('posretry.late-transfer');
        const closed = arrange('shiftclose.state', { shift_id: late.shift_id });
        const boss = await signedIn(browser, manager.email);
        const mine = arrange('pos.open-shift', { cashier: manager.email, cash: 100000 });
        await boss.goto(`/dashboard/transactions/${late.invoice}/print`);

        await confirmTransfer(boss, { url: boss.url(), amount: 5000 });

        await expect(boss.getByText('Belum Lunas', { exact: true })).toBeVisible();
        await boss.goto(`/dashboard/cashier-shifts/${mine.shift_id}`);
        await expect(nonCash(boss)).toHaveText(/Rp\s*5\.000/);
        expect(arrange('shiftclose.state', { shift_id: late.shift_id })).toMatchObject({
            non_cash_sales_total: closed.non_cash_sales_total,
            expected_cash: closed.expected_cash,
        });
    });

    test('a cashier without an open shift is told to open one and nothing is recorded', { tag: ['@BR-2'] }, async ({ arrange, browser }) => {
        const late = arrange('posretry.late-transfer');
        const { email } = arrange('shiftclose.manager', { shift_id: late.shift_id });
        const boss = await signedIn(browser, email);
        await boss.goto(`/dashboard/transactions/${late.invoice}/print`);

        await confirmTransfer(boss, { url: boss.url(), amount: 5000 });

        await expect(boss.getByRole('alert')).toContainText('Buka shift dulu untuk mencatat transfer setelah shift ditutup.');
        expect(arrange('shiftclose.sale-state', { invoice: late.invoice }).payment_status).toBe('unpaid');
    });
});
