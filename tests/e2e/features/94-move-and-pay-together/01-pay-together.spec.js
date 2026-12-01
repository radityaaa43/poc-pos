import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-009 J4 / AC-14: two tables' bills are paid in one payment; each bill is settled once and the orders stay per table.
test.describe('94-move-and-pay-together', () => {
    test('a cashier pays two tables together in one cash payment', { tag: ['@REQ-009-AC-14'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const first = arrange('dine.table', { area: uniq('Area'), name: uniq('Meja A') });
        const second = arrange('dine.table', { area: uniq('Area'), name: uniq('Meja B') });
        const product = arrange('product', { title: uniq('Nasi'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        const billA = arrange('dine.order', { token: first.token, product_id: product.product_id, qty: 1, accept: 1 });
        const billB = arrange('dine.order', { token: second.token, product_id: product.product_id, qty: 2, accept: 1 });
        const total = billA.subtotal + billB.subtotal;

        const page = await asRole(cashier);
        await page.goto(`/dashboard/dine/tables/${first.table_id}/bill`);
        await expect(page.getByText(billA.invoice)).toBeVisible();

        // Pick the second table; the page reloads with both bills grouped.
        await page.getByTestId(`together-table-${second.table_id}`).check();
        await page.getByTestId('together-apply').click();
        await page.waitForURL(/with/);
        await expect(page.getByText('Per meja')).toBeVisible();
        await expect(page.getByText(billB.invoice)).toBeVisible();
        await expect(page.getByTestId('pay-together')).toBeVisible();

        // One cash payment for the union; the receipt names the payment, not a split part.
        await page.locator('#together-cash').fill(String(total));
        await page.getByTestId('pay-together').click();

        // A refused payment toasts the reason instead of paying; fail with that reason, not just a missing receipt.
        const receipt = page.getByTestId('part-receipt');
        const refusal = page.getByRole('status').filter({ hasNotText: 'Pembayaran beberapa meja berhasil' });
        await expect(receipt.or(refusal)).toBeVisible();
        await expect(refusal).toHaveCount(0);
        await expect(receipt).toContainText('Bayar bersama');
        await expect(receipt).toContainText(billA.invoice);
        await expect(receipt).toContainText(billB.invoice);

        // AC-14: both bills are paid; a second attempt finds nothing to pay (the form is gone and the page is empty).
        await page.goto(`/dashboard/dine/tables/${second.table_id}/bill`);
        await expect(page.getByText('Tidak ada tagihan belum lunas')).toBeVisible();
        await expect(page.getByTestId('pay-together')).toHaveCount(0);
    });
});
