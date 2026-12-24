import { test, expect } from '../../support/fixtures.js';
import { qrCard } from '../../support/sold-out.js';

const SEND = 'Pesan — Bayar Belakangan';

test.describe('68-menu-sold-out', () => {
    test('a QR order holding a menu marked after the page opened is refused and kept', { tag: ['@REQ-014-AC-12'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        arrange('public.reset-throttle');
        const shop = arrange('soldout.setup');
        await page.goto(`/dine/${shop.a.table_token}`);
        await qrCard(page, shop.nasi).getByRole('button', { name: '+ Tambah' }).click();
        await qrCard(page, shop.teh).getByRole('button', { name: '+ Tambah' }).click();
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });

        const cart = page.getByRole('dialog');
        await page.getByRole('button', { name: /2 item/ }).click();
        await cart.getByRole('button', { name: SEND }).click();

        await expect(page.getByText(`Maaf, ${shop.nasi} baru saja habis. Hapus dari pesanan untuk melanjutkan.`)).toBeVisible();
        expect(arrange('dine.table-orders', { name: shop.a.table }).orders).toHaveLength(0);

        await page.getByRole('button', { name: /2 item/ }).click();
        await expect(cart.getByText(shop.teh, { exact: true })).toBeVisible();
        await cart.locator('div.border-b', { hasText: shop.nasi }).getByRole('button', { name: `Kurangi ${shop.nasi}`, exact: true }).click();
        await expect(cart.getByText(shop.nasi, { exact: true })).toHaveCount(0);
        await cart.getByRole('button', { name: SEND }).click();

        await page.waitForURL(/\/dine-order\//);
        expect(arrange('dine.table-orders', { name: shop.a.table }).orders).toHaveLength(1);
    });
});
