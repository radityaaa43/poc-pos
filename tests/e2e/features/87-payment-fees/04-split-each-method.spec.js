import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { expectCard, rp } from '../../support/reports.js';
import { expectMethod, feeTitle, notify, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: a split payment', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('each part of a split payment uses the rate of its own method', { tag: ['@REQ-013-AC-21'] }, async ({ asRole, arrange, request }) => {
        const shop = openShop(arrange, 'qris:0.7:0,bank_transfer:0:1000');
        const withQris = sell(arrange, 100000, 'cash:40000,qris:60000');
        await notify({ arrange, request }, shop, withQris, 'settlement', { orderId: `${withQris.invoice}-qris`, amount: 60000 });

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(420));
        await expectMethod(page, 'QRIS', 1, rp(60000), rp(420));
        await expectMethod(page, 'Tunai', 1, rp(40000), 'Belum diatur');

        const withTransfer = sell(arrange, 80000, 'cash:30000,bank_transfer:50000');
        arrange('paymentfees.confirm-transfer', { id: withTransfer.id });
        await page.reload();

        await expectCard(page, feeTitle, rp(1420));
        await expectMethod(page, 'Transfer Bank', 1, rp(50000), rp(1000));
        await expectMethod(page, 'QRIS', 1, rp(60000), rp(420));
        await expectMethod(page, 'Tunai', 2, rp(70000), 'Belum diatur');
    });
});
