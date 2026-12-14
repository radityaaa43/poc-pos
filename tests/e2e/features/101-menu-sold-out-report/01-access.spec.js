import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

test.describe('101-menu-sold-out-report', () => {
    test('a cashier without reports-access has no menu entry and the page answers 403', { tag: ['@BR-1'] }, async ({ asRole }) => {
        const page = await asRole(cashier);

        await page.goto('/dashboard');
        await expect(page.locator('nav.dashboard-scrollbar').getByRole('link', { name: 'Menu habis', exact: true })).toHaveCount(0);

        const response = await page.goto('/dashboard/reports/menu-sold-out');
        expect(response.status()).toBe(403);
    });

    test('a manager opens the report from the menu, among the reports', { tag: ['@BR-1', '@BR-5'] }, async ({ asRole }) => {
        const page = await asRole(manager);

        await page.goto('/dashboard/reports/sales');
        await page.locator('nav.dashboard-scrollbar').getByRole('link', { name: 'Menu habis', exact: true }).click();

        await expect(page).toHaveURL(/\/dashboard\/reports\/menu-sold-out/);
        await expect(page.getByRole('main').getByRole('heading', { name: 'Menu habis' })).toBeVisible();
    });
});
