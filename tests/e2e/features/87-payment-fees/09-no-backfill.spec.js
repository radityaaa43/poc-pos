import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { expectCard, rp } from '../../support/reports.js';
import { expectMethod, feeTitle, netTitle, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: no backfill', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('a rate does not charge the money received before its first day', { tag: ['@REQ-013-AC-34'] }, async ({ asRole, arrange }) => {
        openShop(arrange, 'cash:1:0', { from: 'today' });
        arrange('paymentfees.yesterday', { id: sell(arrange, 100000, 'cash').id });

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(0));
        await expectMethod(page, 'Tunai', 1, rp(100000), 'Belum diatur');
        await expectCard(page, netTitle, rp(50000));

        sell(arrange, 20000, 'cash');
        await page.reload();

        await expectCard(page, feeTitle, rp(200));
        await expectMethod(page, 'Tunai', 2, rp(120000), rp(200));
    });

    test('without any rate the net profit is the profit after waste', { tag: ['@REQ-013-AC-34'] }, async ({ asRole, arrange }) => {
        openShop(arrange);
        sell(arrange, 100000, 'cash');

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, 'Profit setelah waste', rp(50000));
        await expectCard(page, feeTitle, 'Belum diatur');
        await expectCard(page, netTitle, rp(50000));
    });
});
