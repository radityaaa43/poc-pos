import { test, expect } from '../../support/fixtures.js';
import { addToCart, cashInput, openPos, productCard } from '../../support/pos.js';
import { signIn } from '../../support/platform.js';
import { chooseAction } from '../../support/sold-out.js';

test.describe('68-menu-sold-out', () => {
    test('the action, the badge, the toasts and the refusal read in English', { tag: ['@REQ-014-BR-8'] }, async ({ page, arrange }) => {
        test.setTimeout(240_000);
        const shop = arrange('soldout.setup', { locale: 'en' });
        await signIn(page, shop.a.email);
        // After signing in: the login helper reads the Indonesian form.
        await page.evaluate(() => localStorage.setItem('i18nextLng', 'en'));
        await openPos(page);
        await addToCart(page, shop.nasi);
        // The add's redirect must land first: the next visit would cancel it and the cart would stay empty on screen.
        await expect(page.getByText('Rp 10.000 × 1')).toBeVisible();
        const options = 'Set availability';

        await chooseAction(page, shop.nasi, 'Mark sold out for today', options);
        await expect(page.getByText(`${shop.nasi} is marked sold out until the end of today.`)).toBeVisible();
        await expect(productCard(page, shop.nasi).getByText('Sold out today', { exact: true })).toBeVisible();

        await cashInput(page).fill('20000');
        await page.getByRole('button', { name: 'Selesaikan Transaksi' }).click();
        await expect(page.getByText(`${shop.nasi} is sold out today. Remove it from the cart to continue.`)).toBeVisible();

        await chooseAction(page, shop.nasi, 'Available again', options);
        await expect(page.getByText(`${shop.nasi} is available again.`)).toBeVisible();
    });
});
