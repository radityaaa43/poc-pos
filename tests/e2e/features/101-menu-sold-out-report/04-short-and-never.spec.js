import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

test.describe('101-menu-sold-out-report', () => {
    test('a short after period is named', { tag: ['@BR-4'] }, async ({ page, arrange }) => {
        const data = arrange('soldoutmetric.setup');
        await signIn(page, data.rejected.email);
        await page.goto('/dashboard/reports/menu-sold-out');

        await expect(page.getByText('Periode sesudah baru 11 hari.', { exact: true })).toBeVisible();
    });

    test('an outlet that never marked a menu sees only that sentence', { tag: ['@BR-4'] }, async ({ page, arrange }) => {
        const data = arrange('soldoutmetric.setup');
        await signIn(page, data.never.email);
        await page.goto('/dashboard/reports/menu-sold-out');

        await expect(page.getByTestId('sold-out-rejections')).toHaveText('Outlet ini belum pernah menandai menu habis.');
    });
});
