import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

// BR-1: the tax report uses the sales report's permission, in the menu and on the route.
test.describe('tax report: access by role', () => {
    test('a cashier without reports-access has no menu entry and the page answers 403', { tag: ['@BR-1', '@TC-1'] }, async ({ asRole }) => {
        const page = await asRole(cashier);

        await page.goto('/dashboard');
        const sidebar = page.locator('nav.dashboard-scrollbar');
        await expect(sidebar.getByRole('link', { name: 'Laporan Pajak' })).toHaveCount(0);

        const response = await page.goto('/dashboard/reports/tax');
        expect(response.status()).toBe(403);
    });

    test('a manager opens the tax report from the menu', { tag: ['@BR-1', '@TC-1'] }, async ({ asRole }) => {
        const page = await asRole(manager);

        await page.goto('/dashboard/reports/sales');
        await page.locator('nav.dashboard-scrollbar').getByRole('link', { name: 'Laporan Pajak' }).click();

        await expect(page).toHaveURL(/\/dashboard\/reports\/tax/);
        await expect(page.getByRole('heading', { name: 'Laporan Pajak' }).first()).toBeVisible();
    });
});
