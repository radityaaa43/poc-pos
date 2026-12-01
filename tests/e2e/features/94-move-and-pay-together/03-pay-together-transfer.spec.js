import { test, expect } from '../../support/fixtures.js';
import { signIn, confirmPassword } from '../../support/platform.js';

// Two tables of one outlet with an unpaid bill each (10.000 and 20.000), and their cashier's page of the first table
// with the second one picked. The cashier holds transactions-confirm-payment.
async function twoTables(page, arrange) {
    const first = arrange('dine.bill', { gateway: 'none', staff: '1', qty: '1', bank: '1' });
    const table = arrange('dine.table', { outlet: first.outlet_code });
    const second = arrange('dine.order', { token: table.token, product_id: first.product_id, qty: 2, accept: 1, cashier: first.cashier_email });
    await signIn(page, first.cashier_email);

    await page.goto(`/dashboard/dine/tables/${first.table_id}/bill`);
    await page.getByTestId(`together-table-${table.table_id}`).check();
    await page.getByTestId('together-apply').click();
    await page.waitForURL(/with/);

    return { first, second, url: page.url() };
}

// A pay-together transfer to the outlet's bank account; both bills wait for its confirmation.
async function payByTransfer(page, bankAccountId) {
    await page.locator('#together-method').selectOption('bank_transfer');
    await page.locator('#together-bank').selectOption(String(bankAccountId));
    await page.getByTestId('pay-together').click();

    await expect(page.getByText('Transfer dicatat. Konfirmasi setelah uang masuk.')).toBeVisible();
    await expect(page.getByTestId('together-transfer')).toContainText('Menunggu transfer, lalu konfirmasi');
    await expect(page.getByTestId('pay-together')).toHaveCount(0);
    await expect(page.locator('[data-testid^="pay-full-"]')).toHaveCount(0);
    await expect(page.getByTestId('part-receipt')).toHaveCount(0);
}

// #663: several tables paid together by bank transfer; it waits, holds the bills, and is confirmed or cancelled.
test.describe('94-move-and-pay-together', () => {
    test.describe.configure({ timeout: 180_000 });

    test('two tables paid by transfer wait, and the confirmation after the password check pays both', { tag: ['@TC-1', '@TC-3'] }, async ({ arrange, page }) => {
        const { first, second, url } = await twoTables(page, arrange);
        await payByTransfer(page, first.bank_account_id);
        await expect(page.getByText(/^Konfirmasi hanya jika transfer masuk penuh \(Rp\s30\.000\)\./)).toBeVisible();

        // TC-3: confirming needs a recent password confirmation.
        await page.getByTestId('confirm-together').click();
        await page.waitForURL(/confirm-password/);
        await confirmPassword(page);
        await page.goto(url);
        await page.getByTestId('confirm-together').click();

        await expect(page.getByText('Transfer dikonfirmasi. Semua tagihan lunas.')).toBeVisible();
        const receipt = page.getByTestId('part-receipt');
        await expect(receipt).toContainText('Transfer Bank');
        await expect(receipt).toContainText(first.invoice);
        await expect(receipt).toContainText(second.invoice);
        await page.goto(url);
        await expect(page.getByText('Tidak ada tagihan belum lunas')).toBeVisible();
    });

    test('while it waits another payment is refused, and a cancelled transfer reopens both bills', { tag: ['@TC-1', '@TC-2'] }, async ({ arrange, page }) => {
        const { first, second, url } = await twoTables(page, arrange);
        // A second window opened before the transfer still shows the cash form.
        const stale = await page.context().newPage();
        await stale.goto(url);
        await payByTransfer(page, first.bank_account_id);

        await stale.locator('#together-cash').fill('30000');
        await stale.getByTestId('pay-together').click();
        await expect(stale.getByText('Tagihan ini sedang menunggu konfirmasi transfer bayar bersama. Konfirmasi atau batalkan transfer itu dulu.')).toBeVisible();
        await stale.close();

        await confirmPassword(page);
        await page.goto(url);
        await page.getByTestId('cancel-together').click();

        await expect(page.getByText('Transfer dibatalkan. Tagihan bisa dibayar dengan metode lain.')).toBeVisible();
        await expect(page.getByTestId('pay-together')).toBeVisible();
        await expect(page.getByText(first.invoice)).toBeVisible();
        await expect(page.getByText(second.invoice)).toBeVisible();
        await expect(page.locator('[data-testid^="pay-full-"]')).toHaveCount(2);
    });
});
