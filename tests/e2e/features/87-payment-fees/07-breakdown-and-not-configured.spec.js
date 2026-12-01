import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { card, expectCard, rp } from '../../support/reports.js';
import { expectMethod, feeTitle, methodCells, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: breakdown per method', () => {
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('each method shows its payments and fee, and an outlet without rates says it is not set', { tag: ['@REQ-013-AC-24'] }, async ({ asRole, arrange }) => {
        openShop(arrange, 'cash:1:0,bank_transfer:0:1000');
        sell(arrange, 20000, 'cash');
        sell(arrange, 30000, 'cash');
        arrange('paymentfees.confirm-transfer', { id: sell(arrange, 80000, 'cash:30000,bank_transfer:50000').id });
        // No rate can be set for a gateway's own method name.
        sell(arrange, 10000, 'gopay');

        const page = await openReport(asRole, superAdmin);
        await expect(page.getByRole('heading', { name: 'Rincian biaya transaksi' })).toBeVisible();
        await expectCard(page, feeTitle, rp(1800));
        await expectMethod(page, 'Tunai', 3, rp(80000), rp(800));
        await expectMethod(page, 'Transfer Bank', 1, rp(50000), rp(1000));
        await expectMethod(page, 'Metode lain', 1, rp(10000), '-');

        openShop(arrange);
        sell(arrange, 20000, 'cash');
        await page.reload();

        await expectCard(page, feeTitle, 'Belum diatur');
        await expect(card(page, feeTitle)).not.toContainText('Rp');
        await expectMethod(page, 'Tunai', 1, rp(20000), 'Belum diatur');
        await expect(methodCells(page, 'Transfer Bank')).toHaveCount(0);
    });

    test('the fee line, its breakdown and the net profit read in English', { tag: ['@REQ-013-AC-32'] }, async ({ asRole, arrange }) => {
        openShop(arrange);
        sell(arrange, 20000, 'cash');
        const page = await asRole(superAdmin);
        // Only the browser's language, so the shared account keeps its own.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto('/dashboard/reports/profits');

        await expectCard(page, 'Payment transaction fees', 'Not set');
        await expect(card(page, 'Net profit (before income tax)')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Payment fee breakdown' })).toBeVisible();
        await expect(methodCells(page, 'Cash').last()).toHaveText('Not set');
    });
});
