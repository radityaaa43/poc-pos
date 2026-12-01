import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { applyFilters, card } from '../../support/reports.js';

const NET = 'Laba bersih (sebelum pajak penghasilan)';
const NOTE = 'Biaya harian, biaya tetap, biaya transaksi pembayaran, dan laba bersih tidak ditampilkan saat filter faktur, kasir, pelanggan, atau gudang aktif.';

test.describe('99-fixed-costs', () => {
    // The warehouse filter has no control on this page; FixedCostReportTest covers it.
    test('an invoice filter hides the fixed cost and the net profit, and says why', { tag: ['@REQ-013-AC-28'] }, async ({ page, arrange }) => {
        const seed = arrange('fixed-costs.seed');
        await login(page, seed.email);
        await expect(page).toHaveURL(/\/dashboard/);
        await page.goto('/dashboard/reports/profits');

        await applyFilters(page, { start: seed.month_start, end: seed.month_end });
        await expect(card(page, NET)).toHaveCount(1);
        await expect(page.getByText(NOTE)).toHaveCount(0);

        await applyFilters(page, { invoice: 'X' });
        await expect(page.getByText(NOTE)).toBeVisible();
        await expect(card(page, 'Biaya tetap')).toHaveCount(0);
        await expect(card(page, NET)).toHaveCount(0);
    });
});
