import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-009 AC-12: a guest's online charge is in flight, so the bill is not split and nothing is written.
test.describe('92-split-bill', () => {
    test('a split is refused while a guest online payment waits and writes nothing', { tag: ['@REQ-009-AC-12'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const { table_id, table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const product = arrange('product', { title: uniq('Sate'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        const guest = arrange('dine.order', { token, product_id: product.product_id, qty: 1, accept: 1, pending: 1 });

        const page = await asRole(cashier);
        await page.goto(`/dashboard/dine/tables/${table_id}/bill`);
        await expect(page.getByText(guest.invoice)).toBeVisible();

        await page.getByTestId('create-split').click();
        await expect(page.getByText('Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.')).toBeVisible();
        await expect(page.getByTestId('cancel-split')).toHaveCount(0);
        expect(arrange('dine.split-state', { name: table_name })).toMatchObject({ splits: 0, parts: 0 });
    });

    // REQ-009 AC-12: while a split is open the guest's online payment is refused and the status page sends them to the counter.
    test('an open split sends the guest to pay at the counter with no online payment', { tag: ['@REQ-009-AC-12'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const { table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const product = arrange('product', { title: uniq('Soto'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        const guest = arrange('dine.order', { token, product_id: product.product_id, qty: 1, accept: 1 });
        expect(arrange('dine.split-open', { name: table_name, parts: 2 })).toMatchObject({ parts: 2 });

        const page = await asRole(cashier);
        await page.goto(`/dine-order/${guest.access_token}`);

        const panel = page.getByTestId('guest-pay');
        await expect(panel.getByRole('heading', { name: 'Silakan bayar di kasir' })).toBeVisible();
        await expect(page.getByText(/Silakan menuju kasir untuk membayar/)).toBeVisible();
        await expect(panel.getByRole('button')).toHaveCount(0);
    });
});
