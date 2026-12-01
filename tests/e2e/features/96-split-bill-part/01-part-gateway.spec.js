import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { midtransNotification } from '../../support/dine-bill.js';

// Opens a table's bill, splits it in two and charges part 1 by QRIS; returns the arranged bill and the pending payment row.
async function chargePartByQris(page, arrange) {
    const bill = arrange('dine.bill', { gateway: 'midtrans', staff: '1', qty: '1' });
    await signIn(page, bill.cashier_email);

    await page.goto(`/dashboard/dine/tables/${bill.table_id}/bill`);
    await page.locator('#split-parts').fill('2');
    await expect(page.getByTestId('create-split')).toBeEnabled();
    await page.getByTestId('create-split').click();

    await page.getByTestId('pay-part-open-1').click();
    await page.locator('#method-1').selectOption('qris');
    await page.getByTestId('pay-part-submit-1').click();
    await expect(page.getByTestId('part-qr-1')).toBeVisible();

    const part = arrange('dine.latest-part-payment', { table_id: bill.table_id });
    expect(part.status).toBe('pending');

    return { bill, part };
}

const notify = (request, bill, part, status) => request.post('/api/webhooks/midtrans', {
    data: midtransNotification(bill, `BP${part.id}`, status, { gross_amount: `${part.amount}.00` }),
});

// REQ-009 AC-09/AC-12/AC-22, BR-1/BR-2: a split part paid by QRIS has its own gateway charge (BP{id}) that holds the part;
// the signed webhook books it and the cashier's bill page follows by polling, then offers the part receipt.
test.describe('96-split-bill-part', () => {
    test.describe.configure({ timeout: 180_000 });

    test('a part paid by QRIS books on the webhook and prints its receipt', { tag: ['@REQ-009-AC-09'] }, async ({ arrange, page, request }) => {
        const { bill, part } = await chargePartByQris(page, arrange);
        await expect(page.getByText(/Menunggu pembayaran · QRIS/)).toBeVisible();

        expect((await notify(request, bill, part, 'settlement')).status()).toBe(200);

        // The page polls the split: the part reads paid and offers Cetak struk, the QR is gone.
        await expect(page.getByText('Pembayaran bagian diterima')).toBeVisible({ timeout: 20_000 });
        await expect(page.getByTestId('print-receipt-1')).toBeVisible();
        await expect(page.getByTestId('part-qr-1')).toHaveCount(0);

        await page.getByTestId('print-receipt-1').click();
        await expect(page.getByTestId('part-receipt')).toContainText('Bagian 1 dari 2');
        await expect(page.getByTestId('part-receipt')).toContainText('QRIS');
    });

    test('a waiting charge blocks cancelling; a failed one frees the part, and a late payment is flagged', { tag: ['@REQ-009-AC-12', '@BR-1', '@BR-2'] }, async ({ arrange, page, request }) => {
        const { bill, part } = await chargePartByQris(page, arrange);

        // AC-12: the split cannot be cancelled and this part cannot be paid again; the other part still can.
        await expect(page.getByTestId('cancel-split')).toBeDisabled();
        await expect(page.getByText(/Ada pembayaran yang menunggu/)).toBeVisible();
        await expect(page.getByTestId('pay-part-open-1')).toHaveCount(0);
        await expect(page.getByTestId('pay-part-open-2')).toBeEnabled();

        // BR-2: a failed charge leaves the part unpaid and payable another way.
        expect((await notify(request, bill, part, 'deny')).status()).toBe(200);
        await expect(page.getByText('Gagal', { exact: true })).toBeVisible({ timeout: 20_000 });
        await expect(page.getByTestId('cancel-split')).toBeEnabled();
        await page.getByTestId('pay-part-open-1').click();
        await page.locator('#cash-1').fill(String(part.amount));
        await page.getByTestId('pay-part-submit-1').click();
        await expect(page.getByTestId('part-receipt')).toBeVisible();

        // BR-1: the failed charge is paid after all: not booked twice, flagged for a manual refund.
        expect((await notify(request, bill, part, 'settlement')).status()).toBe(200);
        await page.reload();
        await expect(page.getByText('Bayar ganda — refund manual')).toBeVisible();
    });

    test('the waiting charge reads in English', { tag: ['@REQ-009-AC-22'] }, async ({ arrange, page }) => {
        const bill = arrange('dine.bill', { gateway: 'midtrans', staff: '1', qty: '1' });
        await signIn(page, bill.cashier_email);
        // After sign-in (the login helper reads Indonesian). Only the browser's language: a saved one would affect other steps.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto(`/dashboard/dine/tables/${bill.table_id}/bill`);
        await page.locator('#split-parts').fill('2');
        await page.getByTestId('create-split').click();

        await page.getByTestId('pay-part-open-1').click();
        await expect(page.getByLabel('Payment method')).toBeVisible();
        await page.locator('#method-1').selectOption('qris');
        await page.getByTestId('pay-part-submit-1').click();

        await expect(page.getByText(/Waiting for payment · QRIS/)).toBeVisible();
        await expect(page.getByText(/Expires in \d\d:\d\d/)).toBeVisible();
        await expect(page.getByText('Scan the QR to pay')).toBeVisible();
        await expect(page.getByText(/A payment is waiting/)).toBeVisible();
    });
});
