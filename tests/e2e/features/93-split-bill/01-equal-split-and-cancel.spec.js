import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');
// AC-06 (A8): a cashier opens the table's bill from the orders queue, through the Bayar action on this table's card.
const tableBill = async (page, tableName) => {
    await page.goto('/dashboard/dine-orders');
    await page.getByTestId('dine-order-card').filter({ hasText: tableName }).first().getByRole('button', { name: 'Bayar' }).click();
    await page.waitForURL(/\/dine\/tables\/\d+\/bill$/);
};

// Pays one whole bill through the existing modal; the dine pay path redirects to the bill's print page.
async function payFull(page, billId, amount) {
    await page.getByTestId(`pay-full-${billId}`).click();
    const modal = page.getByRole('dialog');
    await modal.getByLabel('Uang diterima').fill(String(amount));
    await modal.getByRole('button', { name: 'Bayar', exact: true }).click();
    await page.waitForURL(/\/transactions\/TRX-[A-Z0-9]+\/print/);
}

// REQ-009 J3 core: the table's bills split equally, one part is paid in cash, the split is cancelled, the rest is paid
// in full, and the shift recap counts each rupiah once.
test.describe('93-split-bill', () => {
    test('a table splits equally, keeps the paid part on cancel, and the recap counts each rupiah once', { tag: ['@REQ-009-AC-06', '@REQ-009-AC-08', '@REQ-009-AC-09', '@REQ-009-AC-10', '@REQ-009-AC-11'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const { table_id, table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const product = arrange('product', { title: uniq('Nasi'), stock: 10 });
        const { shift_id } = arrange('pos.open-shift', { cash: 100000 });
        // Two bills on one table: a QR order and a POS add-on, both accepted and unpaid, 10.000 each.
        const qr = arrange('dine.order', { token, product_id: product.product_id, qty: 1, accept: 1 });
        const addOn = arrange('dine.order', { token, product_id: product.product_id, qty: 1, accept: 1, source: 'pos', add_on_to: qr.order_id });

        const page = await asRole(cashier);
        await tableBill(page, table_name);

        // AC-06: every unpaid bill of the table, its source and the total.
        await expect(page.getByText(qr.invoice)).toBeVisible();
        await expect(page.getByText(addOn.invoice)).toBeVisible();
        await expect(page.getByRole('row').filter({ hasText: qr.invoice }).getByRole('cell').nth(1)).toHaveText('QR');
        await expect(page.getByRole('row').filter({ hasText: addOn.invoice }).getByRole('cell').nth(1)).toHaveText('POS');
        await expect(page.getByText('Total', { exact: true }).locator('xpath=following-sibling::span')).toHaveText(/^Rp\s*20\.000$/);

        // AC-08: 20.000 / 3 = 6.666 + 6.666 + 6.668, the remainder on the last.
        await page.locator('#split-parts').fill('3');
        const preview = page.getByText('Pratinjau bagian', { exact: true }).locator('xpath=following-sibling::ul').getByRole('listitem');
        await expect(preview).toHaveCount(3);
        await expect(preview.nth(0)).toContainText(/Rp\s*6\.666/);
        await expect(preview.nth(1)).toContainText(/Rp\s*6\.666/);
        await expect(preview.nth(2)).toContainText(/Rp\s*6\.668/);
        await page.getByTestId('create-split').click();
        const splitSection = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Split · 3 Bagian' }) });
        await expect(splitSection).toBeVisible();

        // AC-09: part 1 is paid in cash and gets its own receipt naming the share. No step-up: a cash part needs no password (A7).
        await page.getByTestId('pay-part-open-1').click();
        await page.locator('#cash-1').fill('6666');
        await page.getByTestId('pay-part-submit-1').click();
        await expect(page.getByTestId('part-receipt')).toBeVisible();
        const receipt = page.getByTestId('part-receipt');
        await expect(receipt).toContainText('Bagian 1 dari 3');
        await expect(receipt).toContainText('Porsi');
        await expect(receipt).toContainText('Tunai');
        await expect(receipt).toContainText('6.666');
        await expect(splitSection.getByRole('listitem').nth(0)).toContainText('Lunas');

        // AC-11: cancelling keeps the paid part; the table still owes the difference.
        await page.getByTestId('cancel-split').click();
        await page.getByRole('dialog').getByRole('button', { name: 'Batalkan split', exact: true }).click();
        await expect(page.getByTestId('cancel-split')).toHaveCount(0);
        await expect(page.getByRole('row').filter({ hasText: qr.invoice })).toContainText(/Rp\s*3\.334/);
        await expect(page.getByRole('row').filter({ hasText: addOn.invoice })).toContainText(/Rp\s*10\.000/);
        expect(arrange('dine.split-state', { name: table_name })).toMatchObject({ splits: 1, open_splits: 0, parts: 3, paid_parts: 1 });

        // Pay the rest in full, bill by bill. These are the test moving on, not the AC-06 entry: once a bill is paid
        // its order leaves the queue, so the bill page is opened directly.
        await payFull(page, qr.bill_id, 3334);
        await page.goto(`/dashboard/dine/tables/${table_id}/bill`);
        await payFull(page, addOn.bill_id, 10000);
        await page.goto(`/dashboard/dine/tables/${table_id}/bill`);
        await expect(page.getByText('Tidak ada tagihan belum lunas')).toBeVisible();

        // AC-10: each rupiah once: 6.666 by part + 3.334 + 10.000 by the two bills; 100.000 opening + 20.000.
        await page.goto(`/dashboard/cashier-shifts/${shift_id}`);
        // The tiles print their title in a span above the value; the transaction count is a plain label paragraph.
        const tile = (title) => page.getByText(title, { exact: true }).locator('xpath=../../p');
        await expect(tile('Penjualan Tunai')).toHaveText(/^Rp\s*20\.000$/);
        await expect(tile('Expected Cash')).toHaveText(/^Rp\s*120\.000$/);
        await expect(page.getByText('Total Transaksi', { exact: true }).locator('xpath=following-sibling::p')).toHaveText('2');
    });
});
