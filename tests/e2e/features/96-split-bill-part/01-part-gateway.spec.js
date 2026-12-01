import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { midtransNotification } from '../../support/dine-bill.js';

// REQ-009 AC-09/AC-22: a split part paid by QRIS gets its own gateway charge (BP{id}); the signed webhook books
// it and the cashier's bill page follows by polling, then offers the part receipt.
test.describe('96-split-bill-part', () => {
    test.describe.configure({ timeout: 180_000 });

    test('a part paid by QRIS books on the webhook and prints its receipt', { tag: ['@REQ-009-AC-09', '@REQ-009-AC-22'] }, async ({ arrange, page, request }) => {
        const bill = arrange('dine.bill', { gateway: 'midtrans', staff: '1', qty: '1' });
        await signIn(page, bill.cashier_email);

        await page.goto(`/dashboard/dine/tables/${bill.table_id}/bill`);
        await page.locator('#split-parts').fill('2');
        await expect(page.getByTestId('create-split')).toBeEnabled();
        await page.getByTestId('create-split').click();

        // Part 1 is charged by QRIS: a pending charge, its QR on screen, the part held.
        await page.getByTestId('pay-part-open-1').click();
        await page.locator('#method-1').selectOption('qris');
        await page.getByTestId('pay-part-submit-1').click();
        await expect(page.getByTestId('part-qr-1')).toBeVisible();
        await expect(page.getByText(/Menunggu pembayaran/)).toBeVisible();

        const part = arrange('dine.latest-part-payment', { table_id: bill.table_id });
        expect(part.status).toBe('pending');

        const settled = await request.post('/api/webhooks/midtrans', {
            data: midtransNotification(bill, `BP${part.id}`, 'settlement', { gross_amount: `${part.amount}.00` }),
        });
        expect(settled.status()).toBe(200);

        // The page polls the split: the part reads paid and offers Cetak struk, the QR is gone.
        await expect(page.getByTestId('print-receipt-1')).toBeVisible({ timeout: 20_000 });
        await expect(page.getByTestId('part-qr-1')).toHaveCount(0);

        await page.getByTestId('print-receipt-1').click();
        await expect(page.getByTestId('part-receipt')).toBeVisible();
    });
});
