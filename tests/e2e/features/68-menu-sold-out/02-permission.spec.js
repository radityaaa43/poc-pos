import { test, expect } from '../../support/fixtures.js';
import { addToCart, openPos, productCard } from '../../support/pos.js';
import { signIn } from '../../support/platform.js';
import { actionsButton, addButton } from '../../support/sold-out.js';

// A request of the signed-in browser carries the CSRF token the app's own requests send.
const csrf = async (page) => ({
    'X-XSRF-TOKEN': decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN').value),
});

test.describe('68-menu-sold-out', () => {
    test('without the permission there is no action and a direct request is refused', { tag: ['@REQ-014-AC-05'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        const { email } = arrange('soldout.cashier-without-permission', { outlet_id: shop.a.outlet_id });
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        await signIn(page, email);
        await openPos(page);

        await expect(productCard(page, shop.nasi).getByText('Habis hari ini', { exact: true })).toBeVisible();
        await expect(actionsButton(page, shop.nasi)).toHaveCount(0);
        await expect(actionsButton(page, shop.teh)).toHaveCount(0);

        const headers = await csrf(page);
        const unmark = await page.request.delete(`/dashboard/transactions/menu-sold-out/${shop.nasi_id}`, { headers, maxRedirects: 0 });
        expect(unmark.status()).toBe(403);
        const mark = await page.request.post('/dashboard/transactions/menu-sold-out', { headers, data: { product_id: shop.es_id }, maxRedirects: 0 });
        expect(mark.status()).toBe(403);

        await page.reload();
        await expect(addButton(page, shop.nasi)).toBeDisabled();
        await expect(productCard(page, shop.es).getByText('Habis hari ini', { exact: true })).toHaveCount(0);
        await addToCart(page, shop.teh);
        await expect(page.getByText('Rp 10.000 × 1')).toBeVisible();
    });
});
