import { test, expect } from '../../support/fixtures.js';
import { openPos, productCard } from '../../support/pos.js';
import { signIn } from '../../support/platform.js';

test.describe('68-menu-sold-out', () => {
    test('the offline POS keeps the mark its catalog loaded while online', { tag: ['@REQ-014-AC-09'] }, async ({ page, context, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        await signIn(page, shop.a.email);
        await openPos(page);
        const badge = productCard(page, shop.nasi).getByText('Habis hari ini', { exact: true });
        await expect(productCard(page, shop.nasi)).toBeVisible();
        await expect(badge).toHaveCount(0);

        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        await openPos(page);
        await context.setOffline(true);

        await expect(badge).toBeVisible();
    });
});
