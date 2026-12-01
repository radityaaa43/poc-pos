import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, openPos, productCard } from '../../support/pos.js';
import { confirmPassword, signIn } from '../../support/platform.js';
import { addButton, chooseAction } from '../../support/sold-out.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('68-menu-sold-out', () => {
    test('a cashier marks a menu sold out for today', { tag: ['@REQ-014-AC-01'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        await signIn(page, shop.a.email);
        await openPos(page);
        await expect(addButton(page, shop.nasi)).toBeEnabled();

        await chooseAction(page, shop.nasi, 'Tandai habis hari ini');

        await expect(page.getByText(`${shop.nasi} ditandai habis sampai akhir hari ini.`)).toBeVisible();
        await expect(productCard(page, shop.nasi).getByText('Habis hari ini', { exact: true })).toBeVisible();
        await expect(addButton(page, shop.nasi)).toBeDisabled();
        await expect(addButton(page, shop.teh)).toBeEnabled();
        await page.reload();
        await expect(productCard(page, shop.nasi).getByText('Habis hari ini', { exact: true })).toBeVisible();
    });

    test('the cashier makes it available again and sells it', { tag: ['@REQ-014-AC-04'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });
        await signIn(page, shop.a.email);
        await openPos(page);
        await expect(addButton(page, shop.nasi)).toBeDisabled();

        await chooseAction(page, shop.nasi, 'Tersedia lagi');

        await expect(page.getByText(`${shop.nasi} tersedia lagi.`)).toBeVisible();
        await expect(productCard(page, shop.nasi).getByText('Habis hari ini', { exact: true })).toHaveCount(0);
        await addToCart(page, shop.nasi);
        await expect(page.getByText('Rp 10.000 × 1')).toBeVisible();
    });

    test('the audit log shows who marked and unmarked which menu, where', { tag: ['@REQ-014-AC-14'] }, async ({ page, asRole, arrange }) => {
        test.setTimeout(240_000);
        const shop = arrange('soldout.setup');
        await signIn(page, shop.a.email);
        await openPos(page);
        await chooseAction(page, shop.nasi, 'Tandai habis hari ini');
        await expect(addButton(page, shop.nasi)).toBeDisabled();
        await chooseAction(page, shop.nasi, 'Tersedia lagi');
        await expect(addButton(page, shop.nasi)).toBeEnabled();

        const admin = await asRole(superAdmin);
        await confirmPassword(admin);
        await admin.goto('/dashboard/audit-logs');
        const search = admin.getByPlaceholder('Cari target atau deskripsi');
        await search.fill(shop.nasi);
        await search.press('Enter');
        const rows = admin.getByRole('table').getByRole('row').filter({ hasText: shop.nasi });
        await expect(rows).toHaveCount(2, { timeout: 45_000 });
        const marked = rows.filter({ hasText: 'menu.sold_out_marked' });
        // When and who are columns of the row; the outlet is in the saved values.
        await expect(marked.getByRole('cell').first()).toHaveText(/\d{4}/);
        await expect(marked).toContainText(shop.a.cashier);
        await expect(rows.filter({ hasText: 'menu.sold_out_cleared' })).toContainText(shop.a.cashier);

        await marked.getByRole('link', { name: 'Detail' }).click();
        await expect(admin.getByRole('heading', { name: 'After' }).locator('xpath=..').getByText(shop.a.outlet)).toBeVisible();
    });
});
