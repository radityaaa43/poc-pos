import { test, expect } from '../../support/fixtures.js';
import { openPos, productCard } from '../../support/pos.js';
import { signIn } from '../../support/platform.js';

test.describe('68-menu-sold-out', () => {
    test('the Habis hari ini filter lists only the marked menus and is hidden with none', { tag: ['@REQ-014-AC-03'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        await signIn(page, shop.a.email);
        await openPos(page);
        const anyFilter = page.getByRole('button', { name: /^Habis hari ini \(/ });
        await expect(productCard(page, shop.nasi)).toBeVisible();
        await expect(anyFilter).toHaveCount(0);

        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.teh_id });
        await openPos(page);
        await page.getByRole('button', { name: 'Habis hari ini (2)', exact: true }).click();

        // The recipe short of ingredients reads Habis but is not marked: it is not listed.
        const grid = productCard(page, shop.nasi).locator('xpath=parent::div');
        await expect(grid.getByRole('heading', { level: 3 })).toHaveCount(2);
        await expect(productCard(page, shop.teh)).toBeVisible();
        await expect(productCard(page, shop.es)).toHaveCount(0);

        await page.getByRole('button', { name: 'Semua', exact: true }).click();
        await expect(productCard(page, shop.es)).toBeVisible();
    });
});
