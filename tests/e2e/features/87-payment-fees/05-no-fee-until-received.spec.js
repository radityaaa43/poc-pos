import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { expectCard, rp } from '../../support/reports.js';
import { expectMethod, feeTitle, methodCells, notify, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: money not received', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('a pending, expired, unpaid or cancelled payment carries no fee until it is paid', { tag: ['@REQ-013-AC-22'] }, async ({ asRole, arrange, request }) => {
        const shop = openShop(arrange, 'qris:0.7:0');
        const waiting = sell(arrange, 100000, 'qris');
        await notify({ arrange, request }, shop, sell(arrange, 70000, 'qris'), 'expire');
        sell(arrange, 40000, 'later');
        arrange('paymentfees.cancel', { id: sell(arrange, 30000, 'qris').id });

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(0));
        await expect(page.getByText('Belum ada pembayaran pada periode ini')).toBeVisible();
        await expect(methodCells(page, 'QRIS')).toHaveCount(0);

        await notify({ arrange, request }, shop, waiting, 'settlement');
        await page.reload();

        await expectCard(page, feeTitle, rp(700));
        await expectMethod(page, 'QRIS', 1, rp(100000), rp(700));
    });
});
