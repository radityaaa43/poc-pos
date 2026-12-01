import { test, expect as baseExpect } from '../../support/fixtures.js';
import { confirmPassword, signIn } from '../../support/platform.js';
import { roles } from '../../support/roles.js';

// Pages here are slow to answer on a shared machine: wait longer than the 15 s default.
const expect = baseExpect.configure({ timeout: 45_000 });
test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

const cashier = roles.find((role) => role.key === 'cashier');

const pages = [
    { path: 'store', heading: 'Pengaturan Toko' },
    { path: 'target', heading: 'Target Penjualan' },
    { path: 'printer', heading: 'Pengaturan Printer' },
    { path: 'loyalty', heading: 'Loyalty Settings' },
];

// #650: store settings are saved only with settings-manage. The 403 itself is SettingsManagePermissionTest's.
test.describe('settings-manage', () => {
    test.setTimeout(240_000);

    test('a cashier reads the store settings but cannot change them', { tag: ['@BR-1', '@BR-2', '@TC-1'] }, async ({ asRole }) => {
        const page = await asRole(cashier);

        for (const { path, heading } of pages) {
            await page.goto(`/dashboard/settings/${path}`);
            // The top bar repeats the title as a second h1: look inside the page.
            await expect(page.getByRole('main').getByRole('heading', { name: heading, level: 1 })).toBeVisible();
            await expect(page.getByRole('main').locator('form input').first()).toBeDisabled();
            await expect(page.getByRole('main').locator('form button[type="submit"]')).toHaveCount(0);
        }
    });

    test('the role editor offers settings-manage', { tag: ['@BR-2'] }, async ({ page, arrange }) => {
        const admin = arrange('platform.user', { role: 'super-admin' });

        await signIn(page, admin.email);
        await confirmPassword(page);
        await page.goto('/dashboard/roles');
        await page.getByRole('button', { name: 'Tambah Group' }).click();
        await page.getByRole('button', { name: 'Pilh Hak Akses' }).click();

        await expect(page.getByRole('option', { name: 'settings-manage' })).toBeVisible();
    });
});
