import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-009 AC-06: #427 lets the cashier open a table's bill from the Orders queue, which lists orders only up to
// handover. A pay-later table served unpaid has left that queue, so its bill is reached from the POS Belum Lunas panel.
test.describe('92-split-bill', () => {
    test.describe.configure({ timeout: 240_000 });

    test('a served table bill is opened from the POS Belum Lunas panel', { tag: ['@REQ-009-AC-06'] }, async ({ asRole, arrange, uniq }) => {
        const { table_id, table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const title = uniq('Soto');
        const { product_id } = arrange('product', { title, stock: 5 });
        arrange('kitchen.flag', { product_id });
        const { access_token } = arrange('dine.order', { token, product_id, qty: 1, option: 'pay_later' });
        arrange('open-shift', { cashier: cashier.email, cash: 100000 });

        const page = await asRole(cashier);

        // Accepted, made and served unpaid: the order leaves the Orders queue, its bill stays on Belum Lunas.
        await page.goto('/dashboard/dine-orders');
        const card = page.locator('div.rounded-2xl', { hasText: table_name });
        page.once('dialog', (confirm) => confirm.accept());
        await card.getByRole('button', { name: 'Terima' }).click();

        await page.goto('/dashboard/kitchen');
        const item = page.locator('article', { hasText: table_name }).getByRole('listitem').filter({ hasText: title });
        await item.getByRole('button', { name: 'Mulai buat', exact: true }).click();
        await expect(item).toContainText('Sedang dibuat');
        await item.getByRole('button', { name: 'Siap', exact: true }).click();
        await item.getByRole('button', { name: 'Serahkan', exact: true }).click();
        const served = arrange('dine.order-state', { access_token });
        expect(served).toMatchObject({ status: 'served', served: true, payment_status: 'unpaid' });

        // It is no longer in the Orders queue; the POS panel still lists it with a link to the table's bill.
        await page.goto('/dashboard/dine-orders');
        await expect(page.locator('div.rounded-2xl', { hasText: table_name })).toHaveCount(0);

        await page.goto('/dashboard/transactions');
        await page.getByRole('button', { name: /Belum Lunas/ }).click();
        const row = page.getByTestId('open-bills').getByRole('listitem').filter({ hasText: served.invoice });
        await expect(row).toContainText('Sudah diserahkan');
        await row.getByRole('link', { name: `Tagihan meja ${table_name}` }).click();
        await page.waitForURL(new RegExp(`/dine/tables/${table_id}/bill$`));
        await expect(page.getByText(served.invoice)).toBeVisible();
    });
});
