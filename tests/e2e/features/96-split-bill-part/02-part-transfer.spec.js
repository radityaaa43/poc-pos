import { test, expect } from '../../support/fixtures.js';
import { signIn, confirmPassword } from '../../support/platform.js';

// REQ-009 AC-09/BR-3/BR-4: a split part paid by bank transfer waits pending; the cashier confirms it (step-up) and it books.
test.describe('96-split-bill-part', () => {
    test.describe.configure({ timeout: 180_000 });

    test('a part paid by bank transfer is confirmed and books', { tag: ['@REQ-009-AC-09'] }, async ({ arrange, page }) => {
        const bill = arrange('dine.bill', { gateway: 'midtrans', staff: '1', qty: '1', bank: '1' });
        await signIn(page, bill.cashier_email);
        await confirmPassword(page); // the confirm-transfer route needs a recent password confirmation

        await page.goto(`/dashboard/dine/tables/${bill.table_id}/bill`);
        await page.locator('#split-parts').fill('2');
        await expect(page.getByTestId('create-split')).toBeEnabled();
        await page.getByTestId('create-split').click();

        await page.getByTestId('pay-part-open-1').click();
        await page.locator('#method-1').selectOption('bank_transfer');
        await page.locator('#bank-1').selectOption(String(bill.bank_account_id));
        await page.getByTestId('pay-part-submit-1').click();

        await expect(page.getByText('Menunggu transfer, lalu konfirmasi')).toBeVisible();
        await page.getByTestId('confirm-transfer-1').click();

        await expect(page.getByTestId('print-receipt-1')).toBeVisible({ timeout: 15_000 });
    });
});
