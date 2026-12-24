import { roles } from '../../support/roles.js';
import { cashier, closeRefused, closeUnheld, describeShiftClose, expect, test } from '../../support/shift-close.js';

const manager = roles.find((role) => role.key === 'manager');

// #509 BR-3: a sale whose discount was denied never holds the close; a split the cashier chose still does.
describeShiftClose(() => {
    test('a denied discount never holds the close and the sale keeps Bayar selisih', { tag: ['@BR-3', '@TC-4'] }, async ({ asRole, arrange }) => {
        const { shift_id } = arrange('open-shift', { cash: 100000 });
        const sale = arrange('posops.pending-discount', { shift_id, total: 20000, discount: 5000 });

        const approval = await asRole(manager);
        await approval.goto('/dashboard/discount-approvals');
        const card = approval.locator('div').filter({ hasText: sale.invoice }).filter({ has: approval.getByRole('button', { name: 'Tolak' }) }).last();
        await card.getByRole('button', { name: 'Tolak' }).click();
        await approval.getByRole('dialog').getByRole('button', { name: 'Tolak', exact: true }).click();
        await expect(approval.getByText(sale.invoice)).toHaveCount(0);

        // The denied sale names no unfinished item, so the cashier closes normally.
        const page = await asRole(cashier);
        await closeUnheld(page, shift_id);

        // The money taken stays and the rest is still asked for.
        await page.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        const row = page.getByRole('row').filter({ hasText: sale.invoice });
        await expect(row).toContainText('Belum Lunas');
        await expect(row.getByRole('link', { name: 'Bayar selisih' })).toBeVisible();
    });

    test('a split the cashier chose still holds the close', { tag: ['@BR-3', '@TC-4'] }, async ({ asRole, arrange }) => {
        const { shift_id } = arrange('open-shift', { cash: 100000 });
        const split = arrange('shiftclose.split-sale');

        const page = await asRole(cashier);
        await page.goto(`/dashboard/cashier-shifts/${shift_id}`);
        const rows = page.getByRole('region', { name: 'Belum selesai' }).getByRole('listitem');
        await expect(rows).toHaveCount(1);
        await expect(rows).toContainText(split.invoice);
        await closeRefused(page, '105000');
        expect(arrange('shiftclose.state', { shift_id }).status).toBe('open');
    });
});
