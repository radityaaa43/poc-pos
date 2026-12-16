import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

test.describe('101-menu-sold-out-report', () => {
    test('the report reads in English', { tag: ['@BR-5'] }, async ({ page, arrange }) => {
        const data = arrange('soldoutmetric.setup', { locale: 'en' });
        await signIn(page, data.usage.email);
        // The login page is Indonesian; the app reloads itself once the user's saved English arrives (#761).
        // Wait for that reload: the next navigation would race it (ERR_ABORTED).
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await page.goto('/dashboard/reports/menu-sold-out');

        await expect(page.getByRole('main').getByRole('heading', { name: 'Sold-out menus' })).toBeVisible();
        await expect(page.getByText('Sold-out marks this month: 4', { exact: true })).toBeVisible();
        const table = page.getByRole('table', { name: 'Menus most often sold out' });
        await expect(table.getByRole('columnheader')).toHaveText(['Menu', 'Marks']);
        const block = page.getByTestId('sold-out-rejections');
        await expect(block.getByText(/^Started marking \d{1,2} [A-Z][a-z]+ \d{4}$/)).toBeVisible();
        await expect(block.getByText('The after period has only 1 days so far.', { exact: true })).toBeVisible();
        await expect(block.getByRole('columnheader')).toHaveText(['Before', 'After']);
        await expect(block.getByRole('rowheader', { name: 'QR orders rejected as sold out', exact: true })).toBeVisible();
    });
});
