import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { applyFilters, expectCard, rp } from '../../support/reports.js';

test.describe('profit report: net profit', () => {
    test('with profits-access only the totals show, but not the expense list or its link', { tag: ['@REQ-013-AC-31'] }, async ({ page, arrange }) => {
        const seed = arrange('expenses.seed-report');
        await login(page, seed.viewer_email);
        await expect(page).toHaveURL(/\/dashboard/);
        await page.goto('/dashboard/reports/profits');

        await applyFilters(page, { start: seed.date, end: seed.date });
        await expectCard(page, 'Biaya harian', rp(5000));
        await expectCard(page, 'Laba bersih (sebelum pajak penghasilan)', rp(10000));
        await expect(page.getByRole('link', { name: 'Lihat biaya harian' })).toHaveCount(0);

        const list = await page.request.get('/dashboard/expenses');
        expect(list.status()).toBe(403);
    });
});
