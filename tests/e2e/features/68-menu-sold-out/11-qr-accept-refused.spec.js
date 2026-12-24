import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

test.describe('68-menu-sold-out', () => {
    test('staff cannot accept a pending QR order holding a marked menu', { tag: ['@REQ-014-AC-13', '@BR-2'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        arrange('dine.order', { token: shop.a.table_token, product_id: shop.nasi_id });
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        await signIn(page, shop.a.email);
        await page.goto('/dashboard/dine-orders');
        const card = page.locator('div.rounded-2xl', { hasText: shop.a.table });
        const accept = card.getByRole('button', { name: 'Terima' });

        await accept.click();
        await page.getByRole('dialog').getByRole('button', { name: 'Terima', exact: true }).click();

        await expect(page.getByText(`Pesanan ini berisi ${shop.nasi} yang habis hari ini. Tolak pesanan atau minta tamu mengganti menu.`)).toBeVisible();
        await expect(accept).toBeVisible();
        expect(arrange('soldout.sales', { outlet_id: shop.a.outlet_id }).sales).toBe(0);

        arrange('soldout.clear', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        await accept.click();
        await page.getByRole('dialog').getByRole('button', { name: 'Terima', exact: true }).click();

        await expect(card).toContainText('Menunggu Pembayaran');
        expect(arrange('soldout.sales', { outlet_id: shop.a.outlet_id }).sales).toBe(1);
    });
});
