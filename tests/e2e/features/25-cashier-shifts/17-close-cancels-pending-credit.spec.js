import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { roleOf } from '../../support/crm.js';
import { chooseCustomer, openPos } from '../../support/pos.js';
import { field } from '../../support/inventory.js';
import { confirmPassword } from '../../support/platform.js';

// #495 BR-11: closing a shift cancels its pending credit requests and frees the held basket, with the reason shown.
test.describe('25-cashier-shifts', () => {
    test.describe.configure({ timeout: 240_000 });

    test('closing the shift cancels a pending credit request and frees the held basket', { tag: ['@BR-11'] }, async ({ asRole, arrange, uniq }) => {
        const { product_id } = arrange('product', { title: uniq('tertahan'), stock: 20 });
        const { customer_id, name } = arrange('pos.customer', { name: uniq('Tertahan') });
        arrange('paylater.setting', { enabled: 1 });
        arrange('paylater.credit', { customer_id, limit: 500000 });
        arrange('posops.receivable', { customer_id, total: 100000, due_days: -3 });
        // The customer already has that receivable; the refused checkout must not add a sale or a receivable.
        const before = arrange('paylater.credit-state', { customer_id });
        const { shift_id } = arrange('pos.open-shift', { cash: 100000, cashier: 'cashier@e2e.test' });
        arrange('pos.cart', { product_id, qty: 10 });

        const cashier = await asRole(roleOf(roles, 'cashier'));
        await openPos(cashier);
        await chooseCustomer(cashier, name);
        await cashier.getByText('Bayar Belakangan', { exact: true }).click();
        await expect(cashier.getByRole('checkbox')).toBeChecked();
        await field(cashier, 'Tanggal Jatuh Tempo').fill(new Date(Date.now() + 14 * 86_400_000).toISOString().slice(0, 10));
        await cashier.getByRole('button', { name: 'Selesaikan Transaksi' }).click();
        await cashier.getByRole('dialog').getByRole('button', { name: 'Minta pengecualian' }).click();
        expect(arrange('paylater.credit-requests', { customer_id })).toMatchObject({
            requests: [{ status: 'pending' }],
        });

        // The manager closes the cashier's shift: another user's shift is a forced close, so the badge says so.
        const manager = await asRole(roleOf(roles, 'manager'));
        await confirmPassword(manager);
        await manager.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await manager.getByLabel('Kas Fisik Aktual').fill('100000');
        await manager.getByRole('button', { name: 'Finalisasi Closing' }).click();
        await expect(manager.getByText('Force Closed', { exact: true })).toBeVisible();

        expect(arrange('paylater.credit-requests', { customer_id })).toMatchObject({
            requests: [{ status: 'cancelled' }],
        });

        // The basket is unlocked: with a new shift open, the held card says why it was cancelled and can be resumed.
        // The plain open-shift scenario, not pos.open-shift: that one clears the cashier's carts to give a clean POS.
        arrange('open-shift', { cash: 50000, cashier: 'cashier@e2e.test' });
        await cashier.goto('/dashboard/transactions');
        await openPos(cashier);
        await cashier.getByRole('button', { name: /Transaksi Ditahan/ }).click();
        await expect(cashier.getByText('Shift ditutup')).toBeVisible();
        await expect(cashier.getByTitle('Lanjutkan')).toBeEnabled();
        const after = arrange('paylater.credit-state', { customer_id });
        expect(after.sales).toBe(before.sales);
        expect(after.receivables).toBe(before.receivables);
    });
});
