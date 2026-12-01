import { test, expect } from '../../support/fixtures.js';
import { addToCart, cashInput, finish, openPos } from '../../support/pos.js';
import { signIn } from '../../support/platform.js';
import { addButton } from '../../support/sold-out.js';

test.describe('68-menu-sold-out', () => {
    test('pressing a marked menu card adds nothing', { tag: ['@REQ-014-AC-07'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        await signIn(page, shop.a.email);
        await openPos(page);

        await expect(addButton(page, shop.nasi)).toBeDisabled();
        await addButton(page, shop.nasi).click({ force: true });
        await page.waitForLoadState('networkidle');

        await expect(page.getByText('Keranjang kosong', { exact: true })).toBeVisible();
    });

    test('a cart holding a menu marked after it was added is not sold until the line is removed', { tag: ['@REQ-014-AC-08'] }, async ({ page, arrange }) => {
        test.setTimeout(240_000);
        const shop = arrange('soldout.setup');
        await signIn(page, shop.a.email);
        await openPos(page);
        await addToCart(page, shop.nasi);
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });

        await cashInput(page).fill('20000');
        await page.getByRole('button', { name: 'Selesaikan Transaksi' }).click();

        await expect(page.getByText(`${shop.nasi} sudah habis hari ini. Hapus dari keranjang untuk melanjutkan.`)).toBeVisible();
        await expect(page.getByText('Rp 10.000 × 1')).toBeVisible();
        expect(arrange('soldout.sales', { outlet_id: shop.a.outlet_id }).sales).toBe(0);

        await page.getByText(shop.nasi, { exact: true }).last().locator('xpath=ancestor::div[contains(@class,"group")][1]').getByRole('button').last().click();
        await expect(page.getByText('Item dihapus dari keranjang')).toBeVisible();
        await addToCart(page, shop.teh);
        await cashInput(page).fill('20000');
        await finish(page);

        expect(arrange('soldout.sales', { outlet_id: shop.a.outlet_id }).sales).toBe(1);
    });
});
