import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

test.describe('101-menu-sold-out-report', () => {
    test('the month counts its marks and lists the menus marked most often', { tag: ['@BR-2'] }, async ({ page, arrange }) => {
        const data = arrange('soldoutmetric.setup');
        await signIn(page, data.usage.email);
        await page.goto('/dashboard/reports/menu-sold-out');

        const usage = page.getByTestId('sold-out-usage');
        await expect(usage.getByText('Tanda habis bulan ini: 4', { exact: true })).toBeVisible();
        const table = usage.getByRole('table', { name: 'Menu paling sering habis' });
        await expect(table.getByRole('columnheader')).toHaveText(['Menu', 'Jumlah tanda']);
        await expect(table.locator('tbody tr')).toHaveText([`${data.menu_a}3`, `${data.menu_b}1`]);

        // A month with no mark says so and shows no table.
        await page.getByLabel('Bulan').fill(data.previous_month);
        await page.getByRole('button', { name: 'Terapkan' }).click();
        await expect(usage.getByText('Belum ada menu yang ditandai habis bulan ini.', { exact: true })).toBeVisible();
        await expect(usage.getByRole('table')).toHaveCount(0);
    });
});
