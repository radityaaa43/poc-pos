import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { applyFilters, expectCard, rp } from '../../support/reports.js';

const NET = 'Laba bersih (sebelum pajak penghasilan)';
const PER_DAY = 'Nominal bulanan dibagi per hari';
// The report prints a loss as "-Rp 1.000.000".
const minus = (amount) => new RegExp(`-${rp(amount).source}`);

test.describe('99-fixed-costs', () => {
    test('the profit report subtracts the fixed cost per day, and nothing before its start month', { tag: ['@REQ-013-AC-12', '@REQ-013-AC-27', '@REQ-013-AC-34'] }, async ({ page, arrange }) => {
        const seed = arrange('fixed-costs.seed');
        await login(page, seed.email);
        await expect(page).toHaveURL(/\/dashboard/);
        await page.goto('/dashboard/reports/profits');

        // A full month is the monthly amount; with no sales the net profit is that amount as a loss.
        await applyFilters(page, { start: seed.month_start, end: seed.month_end });
        await expectCard(page, 'Biaya tetap', rp(seed.amount), PER_DAY);
        await expectCard(page, NET, minus(seed.amount));

        await applyFilters(page, { start: seed.month_start, end: seed.tenth });
        await expectCard(page, 'Biaya tetap', rp(1000000), PER_DAY);
        await expectCard(page, NET, minus(1000000));

        await applyFilters(page, { start: seed.before_start, end: seed.before_end });
        await expectCard(page, 'Biaya tetap', rp(0), PER_DAY);
        await expectCard(page, NET, rp(0));
    });
});
