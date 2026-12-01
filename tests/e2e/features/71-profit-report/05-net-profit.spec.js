import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { applyFilters, expectCard, rp } from '../../support/reports.js';

const NET = 'Laba bersih (sebelum pajak penghasilan)';
const DESCRIPTION = 'Dicatat dikurangi yang dibatalkan';
// The report prints a loss or a reversal as "-Rp 1.000".
const minus = (amount) => new RegExp(`-${rp(amount).source}`);

test.describe('profit report: net profit', () => {
    test('Biaya harian is its own line, Laba bersih subtracts it, and a cancellation reverses on its own day', { tag: ['@REQ-013-AC-07', '@REQ-013-AC-27'] }, async ({ page, arrange }) => {
        const seed = arrange('expenses.seed-report');
        await signIn(page, seed.email);
        await page.goto('/dashboard/reports/profits');

        await applyFilters(page, { start: seed.date, end: seed.date });
        await expectCard(page, 'Total Profit', rp(15000));
        await expectCard(page, 'Biaya harian', rp(5000), DESCRIPTION);
        await expectCard(page, NET, rp(10000));

        // Today holds only the cancellation, so the line is negative and adds to the net profit.
        await applyFilters(page, { start: seed.today, end: seed.today });
        await expectCard(page, 'Biaya harian', minus(1000), DESCRIPTION);
        await expectCard(page, NET, rp(1000));

        // The line equals Total bulan of the list for the month that holds the expenses.
        await expect(page.getByRole('link', { name: 'Lihat biaya harian' })).toBeVisible();
        await page.goto(`/dashboard/expenses?month=${seed.month}`);
        await expect(page.locator('dl', { hasText: 'Total bulan' }).locator('dd')).toHaveText(/^Rp\s?5\.000$/);
    });
});
