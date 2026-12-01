import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { expectCard, rp } from '../../support/reports.js';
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
});
