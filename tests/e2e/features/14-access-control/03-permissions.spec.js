import { test, expect as baseExpect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

// Pages here are slow to answer on a shared machine: wait longer than the 15 s default.
const expect = baseExpect.configure({ timeout: 45_000 });
test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

test.describe('permissions', () => {
    test.setTimeout(240_000);

    test('the permission list is grouped by area and searched', async ({ page, arrange }) => {
        const admin = arrange('platform.user', { role: 'super-admin' });

        await signIn(page, admin.email);
        await page.goto('/dashboard/permissions');
        await expect(page.getByRole('main').getByRole('heading', { name: 'Hak Akses', level: 1 })).toBeVisible();
        await expect(page.getByText(/^\d+ hak akses terdaftar$/)).toBeVisible();

        // Every area is on the one page, under its heading.
        await expect(page.getByRole('heading', { name: 'Produk', level: 2 })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Pengguna', level: 2 })).toBeVisible();

        // Search narrows the list, by technical name and by label.
        await page.getByPlaceholder('Cari hak akses…').fill('products-export');
        await expect(page.getByText('products-export', { exact: true })).toBeVisible();
        await expect(page.getByText('users-access', { exact: true })).toBeHidden();
        await page.getByPlaceholder('Cari hak akses…').fill('Produk: tambah');
        await expect(page.getByText('products-create', { exact: true })).toBeVisible();
        await expect(page.getByText('products-export', { exact: true })).toBeHidden();
    });
});
