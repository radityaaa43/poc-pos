import { test, expect } from '../../support/fixtures.js';
import { addToCart, openPos } from '../../support/pos.js';
import { signIn } from '../../support/platform.js';
import { openTables, tableButton } from '../../support/table-order.js';

test.describe('68-menu-sold-out', () => {
    test('a table order holding a marked menu is refused and the cart stays', { tag: ['@REQ-014-AC-08'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        await signIn(page, shop.a.email);
        await openPos(page);
        await addToCart(page, shop.nasi);
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });

        const dialog = await openTables(page);
        await tableButton(dialog, shop.a.table).click();
        await dialog.getByRole('radio', { name: 'Bayar Belakangan' }).check();
        await dialog.getByRole('button', { name: 'Kirim pesanan' }).click();

        await expect(page.getByText(`${shop.nasi} sudah habis hari ini. Hapus dari keranjang untuk melanjutkan.`)).toBeVisible();
        await expect(page.getByText('Rp 10.000 × 1')).toBeVisible();
        expect(arrange('dine.table-orders', { name: shop.a.table }).orders).toHaveLength(0);
        expect(arrange('soldout.sales', { outlet_id: shop.a.outlet_id }).sales).toBe(0);
    });
});
