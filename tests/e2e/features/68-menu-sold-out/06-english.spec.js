import { test, expect } from '../../support/fixtures.js';
import { addToCart, cashInput, openPos, productCard } from '../../support/pos.js';
import { signIn } from '../../support/platform.js';
import { chooseAction, qrCard } from '../../support/sold-out.js';

test.describe('68-menu-sold-out', () => {
    test('the action, the badge, the filter, the toasts and the refusals read in English', { tag: ['@REQ-014-BR-8', '@REQ-014-AC-03', '@BR-4'] }, async ({ page, browser, arrange }) => {
        test.setTimeout(240_000);
        const shop = arrange('soldout.setup', { locale: 'en' });
        await signIn(page, shop.a.email);
        // The login page is Indonesian; the app reloads itself once the user's saved English arrives (#761).
        // Wait for that reload: the next navigation would race it (ERR_ABORTED).
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await openPos(page);
        await addToCart(page, shop.nasi);
        // The add's redirect must land first: the next visit would cancel it and the cart would stay empty on screen.
        await expect(page.getByText('Rp 10.000 × 1')).toBeVisible();
        const options = 'Set availability';

        await chooseAction(page, shop.nasi, 'Mark sold out for today', options);
        await expect(page.getByText(`${shop.nasi} is marked sold out until the end of today.`)).toBeVisible();
        await expect(productCard(page, shop.nasi).getByText('Sold out today', { exact: true })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Sold out today (1)', exact: true })).toBeVisible();

        await cashInput(page).fill('20000');
        await page.getByRole('button', { name: 'Selesaikan Transaksi' }).click();
        await expect(page.getByText(`${shop.nasi} is sold out today. Remove it from the cart to continue.`)).toBeVisible();

        await chooseAction(page, shop.nasi, 'Available again', options);
        await expect(page.getByText(`${shop.nasi} is available again.`)).toBeVisible();

        // A guest whose browser is English: the QR refusal answers in it. The buttons of that page are Indonesian only.
        const guestContext = await browser.newContext({ locale: 'en-US' });
        const guest = await guestContext.newPage();
        await guest.goto(`/dine/${shop.a.table_token}`);
        await qrCard(guest, shop.nasi).getByRole('button', { name: '+ Tambah' }).click();
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        await guest.getByRole('button', { name: /1 item/ }).click();
        await guest.getByRole('dialog').getByRole('button', { name: 'Pesan — Bayar Belakangan' }).click();
        await expect(guest.getByText(`Sorry, ${shop.nasi} has just sold out. Remove it from your order to continue.`)).toBeVisible();
        await guestContext.close();
    });
});
