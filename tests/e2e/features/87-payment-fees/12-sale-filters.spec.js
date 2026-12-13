import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { applyFilters, card, expectCard, rp } from '../../support/reports.js';
import { feeTitle, netTitle, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: sale filters', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('a filter hides the fee, which also counts receivable payments, and says why', { tag: ['@REQ-013-AC-28'] }, async ({ asRole, arrange }) => {
        openShop(arrange, 'cash:1:0');
        const credit = sell(arrange, 100000, 'later');
        arrange('paymentfees.receivable-payment', { id: credit.id, method: 'cash', amount: '50000' });
        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(500));

        await applyFilters(page, { invoice: credit.invoice });

        await expect(page.getByText('Biaya harian, biaya tetap, biaya transaksi pembayaran, dan laba bersih tidak ditampilkan saat filter faktur, kasir, pelanggan, atau gudang aktif.', { exact: true })).toBeVisible();
        await expect(card(page, feeTitle)).toHaveCount(0);
        await expect(card(page, netTitle)).toHaveCount(0);
        await expect(page.getByRole('heading', { name: 'Rincian biaya transaksi' })).toHaveCount(0);
    });
});
