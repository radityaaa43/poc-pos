import { test, expect } from '../../support/fixtures.js';
import { signIn, confirmPassword } from '../../support/platform.js';

// Splits a table's bill in two and records a bank transfer for part 1; it waits for its confirmation.
async function transferPart(page, arrange) {
    const bill = arrange('dine.bill', { gateway: 'midtrans', staff: '1', qty: '1', bank: '1' });
    await signIn(page, bill.cashier_email);
    await confirmPassword(page); // confirming or cancelling a transfer needs a recent password confirmation

    await page.goto(`/dashboard/dine/tables/${bill.table_id}/bill`);
    await page.locator('#split-parts').fill('2');
    await expect(page.getByTestId('create-split')).toBeEnabled();
    await page.getByTestId('create-split').click();

    await page.getByTestId('pay-part-open-1').click();
    await page.locator('#method-1').selectOption('bank_transfer');
    await page.locator('#bank-1').selectOption(String(bill.bank_account_id));
    await page.getByTestId('pay-part-submit-1').click();

    await expect(page.getByText('Menunggu transfer, lalu konfirmasi')).toBeVisible();
    await expect(page.getByTestId('pay-part-open-1')).toHaveCount(0);
    await expect(page.getByTestId('cancel-split')).toBeDisabled();
}

// REQ-009 AC-09, BR-3..BR-5: a split part paid by bank transfer waits pending; the cashier confirms it (step-up) and it
// books, or cancels it and the part is payable again.
test.describe('96-split-bill-part', () => {
    test.describe.configure({ timeout: 180_000 });

    test('a part paid by bank transfer waits, is confirmed and prints its receipt', { tag: ['@REQ-009-AC-09', '@BR-3', '@BR-5'] }, async ({ arrange, page }) => {
        await transferPart(page, arrange);
        // BR-5: no amount to type; a short receipt is cancelled, never confirmed.
        await expect(page.getByText(/^Konfirmasi hanya jika transfer masuk penuh \(Rp\s5\.000\)\. Jika kurang, batalkan transfer lalu bayar dengan cara lain\.$/)).toBeVisible();

        await page.getByTestId('confirm-transfer-1').click();

        await expect(page.getByText('Transfer dikonfirmasi. Bagian lunas.')).toBeVisible();
        await expect(page.getByTestId('part-receipt')).toContainText('Transfer Bank');
        await expect(page.getByTestId('print-receipt-1')).toBeVisible();
    });

    test('a cancelled transfer leaves the part payable again', { tag: ['@BR-4'] }, async ({ arrange, page }) => {
        await transferPart(page, arrange);

        await page.getByTestId('cancel-transfer-1').click();

        await expect(page.getByText('Transfer dibatalkan. Bagian bisa dibayar dengan metode lain.')).toBeVisible();
        await expect(page.getByTestId('pay-part-open-1')).toBeEnabled();
        await expect(page.getByTestId('cancel-split')).toBeEnabled();
    });
});
