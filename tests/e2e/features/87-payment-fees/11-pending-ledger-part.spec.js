import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { expectCard, rp } from '../../support/reports.js';
import { expectMethod, feeTitle, methodCells, openReport, openShop } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: a table-bill part still waiting', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('a transfer part of a table bill carries no fee until the cashier confirms it', { tag: ['@REQ-013-AC-22'] }, async ({ asRole, arrange }) => {
        openShop(arrange, 'cash:1:0,bank_transfer:0.5:0');
        const bill = arrange('paymentfees.table-bill', { pay: 'cash,bank_transfer' });

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(200));
        await expectMethod(page, 'Tunai', 1, rp(20000), rp(200));
        await expect(methodCells(page, 'Transfer Bank')).toHaveCount(0);

        arrange('paymentfees.confirm-part', { id: bill.part_id });
        await page.reload();

        await expectCard(page, feeTitle, rp(300));
        await expectMethod(page, 'Transfer Bank', 1, rp(20000), rp(100));
        await expectMethod(page, 'Tunai', 1, rp(20000), rp(200));
    });
});
