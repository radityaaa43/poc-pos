import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { expectCard, rp } from '../../support/reports.js';
import { expectMethod, feeTitle, methodCells, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: table-bill parts and receivable payments', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('each part of a table bill and each receivable payment is charged once, on its own day', { tag: ['@REQ-013-AC-20'] }, async ({ asRole, arrange }) => {
        openShop(arrange, 'cash:1:0,bank_transfer:0.5:0');
        // A table bill of Rp 40.000 split in two: one part paid in cash, one by transfer and confirmed.
        const bill = arrange('paymentfees.table-bill', { pay: 'cash,bank_transfer' });
        arrange('paymentfees.confirm-part', { id: bill.part_id });
        // A credit sale of Rp 100.000: Rp 30.000 paid by transfer today, Rp 10.000 in cash yesterday.
        const credit = sell(arrange, 100000, 'later');
        arrange('paymentfees.receivable-payment', { id: credit.id, method: 'bank_transfer', amount: '30000' });
        const earlier = arrange('paymentfees.receivable-payment', { id: credit.id, method: 'cash', amount: '10000', days_ago: '1' });

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(550));
        await expectMethod(page, 'Tunai', 2, rp(30000), rp(300));
        await expectMethod(page, 'Transfer Bank', 2, rp(50000), rp(250));

        // The cash receivable payment belongs to yesterday: that day alone shows only it.
        await page.goto(`/dashboard/reports/profits?start_date=${earlier.day}&end_date=${earlier.day}`);

        await expectCard(page, feeTitle, rp(100));
        await expectMethod(page, 'Tunai', 1, rp(10000), rp(100));
        await expect(methodCells(page, 'Transfer Bank')).toHaveCount(0);
    });
});
