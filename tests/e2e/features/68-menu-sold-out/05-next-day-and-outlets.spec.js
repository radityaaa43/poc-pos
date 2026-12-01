import { test, expect } from '../../support/fixtures.js';
import { addToCart, openPos, productCard } from '../../support/pos.js';
import { signIn } from '../../support/platform.js';
import { actionsButton, addButton } from '../../support/sold-out.js';

test.describe('68-menu-sold-out', () => {
    test('a mark ends with its date, and a recipe short of ingredients still reads Habis', { tag: ['@REQ-014-AC-02'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id, days_ago: 1 });
        await signIn(page, shop.a.email);
        await openPos(page);

        await expect(productCard(page, shop.nasi).getByText('Habis hari ini', { exact: true })).toHaveCount(0);
        await addToCart(page, shop.nasi);
        await expect(page.getByText('Rp 10.000 × 1')).toBeVisible();

        await expect(productCard(page, shop.es).getByText('Habis', { exact: true })).toBeVisible();
        await expect(addButton(page, shop.es)).toBeDisabled();
        await actionsButton(page, shop.es).click();
        await expect(page.getByRole('menuitem', { name: 'Tandai habis hari ini', exact: true })).toBeVisible();
    });

    test('a mark never reaches another outlet', { tag: ['@REQ-014-AC-02'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        await signIn(page, shop.b.email);
        await openPos(page);

        await expect(productCard(page, shop.nasi).getByText('Habis hari ini', { exact: true })).toHaveCount(0);
        await addToCart(page, shop.nasi);
        await expect(page.getByText('Rp 10.000 × 1')).toBeVisible();
    });
});
