import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { expectCard, rp } from '../../support/reports.js';
import { expectMethod, feeTitle, notify, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: the fee of what was paid', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('a QRIS payment is charged its rate, and cash without one says it is not set', { tag: ['@REQ-013-AC-20', '@BR-1'] }, async ({ asRole, arrange, request }) => {
        const shop = openShop(arrange, 'qris:0.7:0');
        await notify({ arrange, request }, shop, sell(arrange, 100000, 'qris'), 'settlement');
        sell(arrange, 50000, 'cash');

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(700), 'Dari tarif dan pembayaran yang diterima');
        await expectMethod(page, 'QRIS', 1, rp(100000), rp(700));
        // BR-1: no rate is "Belum diatur", never Rp 0.
        await expectMethod(page, 'Tunai', 1, rp(50000), 'Belum diatur');

        // A saved 0 % rate is a rate: that one reads Rp 0.
        openShop(arrange, 'cash:0:0');
        sell(arrange, 20000, 'cash');
        await page.reload();
        await expectMethod(page, 'Tunai', 1, rp(20000), rp(0));
        await expectCard(page, feeTitle, rp(0));
    });
});
