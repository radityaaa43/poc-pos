import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { expectCard, rp } from '../../support/reports.js';
import { expectMethod, feeTitle, notify, openReport, openShop, sell } from './fees.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: a returned sale', () => {
    test.describe.configure({ timeout: 180_000 });
    test.use({ actionTimeout: 30_000 });
    test.afterEach(({ arrange }) => arrange('paymentfees.close'));

    test('the fee of a paid sale is still counted after its return', { tag: ['@REQ-013-AC-23'] }, async ({ asRole, arrange, request }) => {
        const shop = openShop(arrange, 'qris:0.7:0');
        const sale = sell(arrange, 100000, 'qris');
        await notify({ arrange, request }, shop, sale, 'settlement');

        const page = await openReport(asRole, superAdmin);
        await expectCard(page, feeTitle, rp(700));

        await page.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        await page.getByRole('link', { name: 'Retur', exact: true }).click();
        await expect(page.getByText(`Invoice ${sale.invoice}`)).toBeVisible();
        await page.getByRole('spinbutton').fill('1');
        await page.getByPlaceholder('Alasan retur').fill('Kemasan rusak');
        await page.getByRole('button', { name: 'Buat Draft' }).click();
        await page.getByRole('button', { name: 'Selesaikan Retur' }).click();
        await expect(page.getByText('Completed', { exact: true })).toBeVisible({ timeout: 30_000 });

        await page.goto('/dashboard/reports/profits');
        await expectCard(page, feeTitle, rp(700));
        await expectMethod(page, 'QRIS', 1, rp(100000), rp(700));
    });
});
