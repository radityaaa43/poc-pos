import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { applyFilters, card, expectCard, rp } from '../../support/reports.js';
import { feeTitle, netTitle, notify, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: net profit', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('net profit is the profit after waste less the cost lines, and can be negative', { tag: ['@REQ-013-AC-27'] }, async ({ asRole, arrange, request }) => {
        const shop = openShop(arrange, 'qris:0.7:0');
        // The product costs half its price.
        const sale = sell(arrange, 100000, 'qris');
        await notify({ arrange, request }, shop, sale, 'settlement');

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, 'Total Profit', rp(50000));
        await expectCard(page, feeTitle, rp(700));
        await expectCard(page, netTitle, rp(49300), 'Setelah waste dan biaya');

        // One unit of waste costs as much as the sale earned: only the fee is left, below zero.
        arrange('paymentfees.waste', { product_id: sale.product_id });
        await page.reload();

        await expectCard(page, 'Biaya waste', rp(50000));
        await expectCard(page, 'Profit setelah waste', rp(0));
        await expectCard(page, netTitle, /-Rp\s700(?!\d)/);
    });

    test('a filter hides the fee, its breakdown and the net profit, and the page says why', { tag: ['@BR-2'] }, async ({ asRole, arrange }) => {
        openShop(arrange, 'cash:1:0');
        const sale = sell(arrange, 20000, 'cash');
        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(200));

        await applyFilters(page, { invoice: sale.invoice });

        await expect(page.getByText('Biaya harian, biaya tetap, biaya transaksi pembayaran, dan laba bersih tidak ditampilkan saat filter faktur, kasir, pelanggan, atau gudang aktif.', { exact: true })).toBeVisible();
        await expect(card(page, feeTitle)).toHaveCount(0);
        await expect(card(page, netTitle)).toHaveCount(0);
        await expect(page.getByRole('heading', { name: 'Rincian biaya transaksi' })).toHaveCount(0);
    });
});
