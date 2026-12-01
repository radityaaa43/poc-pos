import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { applyFilters, expectCard, rp } from '../../support/reports.js';

const NET = 'Laba bersih (sebelum pajak penghasilan)';
const DESCRIPTION = 'Dicatat dikurangi yang dibatalkan';

test.describe('profit report: net profit', () => {
    test('an invoice filter hides Biaya harian and Laba bersih and says why', { tag: ['@REQ-013-AC-28'] }, async ({ page, arrange }) => {
        const seed = arrange('expenses.seed-report');
        await signIn(page, seed.email);
        await page.goto('/dashboard/reports/profits');

        await applyFilters(page, { start: seed.date, end: seed.date });
        await expectCard(page, 'Biaya harian', rp(5000), DESCRIPTION);

        await applyFilters(page, { invoice: 'EXP' });
        await expectCard(page, 'Total Profit', rp(15000));
        await expect(page.getByText('Biaya harian', { exact: true })).toHaveCount(0);
        await expect(page.getByText(NET, { exact: true })).toHaveCount(0);
        await expect(
            page.getByText('Biaya harian, biaya tetap, biaya transaksi pembayaran, dan laba bersih tidak ditampilkan saat filter faktur, kasir, pelanggan, atau gudang aktif.'),
        ).toBeVisible();
    });
});
