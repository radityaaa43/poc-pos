import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { applyFilters, expectCard, rp } from '../../support/reports.js';

test.describe('99-fixed-costs', () => {
    test('the report lines and the fixed-cost page are also in English', { tag: ['@REQ-013-AC-32'] }, async ({ page, arrange }) => {
        const seed = arrange('fixed-costs.seed');
        await login(page, seed.email);
        await expect(page).toHaveURL(/\/dashboard/);
        await page.goto('/dashboard/reports/profits');
        await applyFilters(page, { start: seed.month_start, end: seed.month_end });

        await page.evaluate(() => localStorage.setItem('i18nextLng', 'en'));
        await page.reload();

        await expectCard(page, 'Fixed costs', rp(seed.amount), 'Monthly amounts spread per day');
        await expectCard(page, 'Net profit (before income tax)', new RegExp(`-${rp(seed.amount).source}`), 'After waste and costs');

        await page.goto('/dashboard/fixed-costs');
        await expect(page.locator('main').getByRole('heading', { name: 'Fixed costs', exact: true })).toBeVisible();
        await expect(page.getByRole('listitem').filter({ hasText: 'Sewa' })).toContainText('Active');
        const row = page.getByRole('listitem').filter({ hasText: 'Sewa' });
        const dialog = page.getByRole('dialog');
        for (const [action, labels] of [
            ['Change amount', ['New amount per month', 'From month']],
            ['End', ['Until month']],
            ['Cancel cost', ['Cancellation reason']],
        ]) {
            await row.getByRole('button', { name: action, exact: true }).click();
            for (const label of labels) await expect(dialog.getByLabel(label, { exact: true })).toBeVisible();
            await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
            await expect(dialog).toBeHidden();
        }

        await page.getByRole('button', { name: 'Add fixed cost' }).click();
        for (const label of ['Name', 'Outlet', 'Amount per month', 'Start month', 'End month (optional)']) {
            await expect(page.getByRole('dialog').getByLabel(label, { exact: true })).toBeVisible();
        }
    });
});
