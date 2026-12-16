import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

test.describe('27-sales-returns: kitchen items', () => {
    test('a user without the return permission has no way to remove a kitchen item', { tag: ['@REQ-003-AC-22'] }, async ({ asRole, arrange, uniq }) => {
        const sale = arrange('kitchen-sale', { prefix: uniq('Tanpa retur'), flagged: 1 });
        const page = await asRole(cashier);

        // No return button on the sale and no sales returns page...
        await page.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        await expect(page.getByText(sale.invoice).first()).toBeVisible();
        await expect(page.getByRole('link', { name: 'Retur', exact: true })).toHaveCount(0);
        expect((await page.goto('/dashboard/sales-returns')).status()).toBe(403);

        // ...and the kitchen display offers no remove or cancel action on the item: only the steps of making it.
        await page.goto('/dashboard/kitchen');
        const card = page.locator('article', { hasText: sale.invoice });
        await expect(card.getByRole('button', { name: 'Mulai buat', exact: true })).toBeVisible();
        await expect(card.getByRole('button', { name: /hapus|batal|cancel/i })).toHaveCount(0);
    });

    test('a manager with the return permission returns a sale another cashier rang up (#730)', { tag: ['@REQ-003-AC-22'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(120_000); // several pages on a shared CI machine
        arrange('open-shift', { cashier: 'manager@e2e.test', cash: 100000 });
        // Rung up by the cashier, not by the manager. The history list is not the way in (it still shows a cashier only their own sales): open the return page of the sale.
        const sale = arrange('posops.sale', { cashier: 'cashier@e2e.test', qty: 1, left: 9, customer: uniq('Siti'), title: uniq('Kopi') });
        const page = await asRole(manager);

        await page.goto(`/dashboard/transactions/history/${sale.transaction_id}/sales-return/create`);
        await expect(page.getByText(`Invoice ${sale.invoice}`)).toBeVisible();
        await page.getByRole('spinbutton').fill('1');
        await page.getByPlaceholder('Alasan retur').fill('Salah pesan');
        await page.getByRole('button', { name: 'Buat Draft' }).click();
        await expect(page.getByText('Draft', { exact: true })).toBeVisible();
        await page.getByRole('button', { name: 'Selesaikan Retur' }).click();
        await expect(page.getByText('Completed', { exact: true })).toBeVisible({ timeout: 30_000 });

        // The return of the other cashier's sale is in the manager's list.
        await page.goto(`/dashboard/sales-returns?invoice=${sale.invoice}`);
        await expect(page.getByRole('row').filter({ hasText: sale.invoice })).toContainText('Completed');
    });
});
