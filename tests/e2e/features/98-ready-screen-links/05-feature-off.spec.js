import { test, expect as baseExpect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

const expect = baseExpect.configure({ timeout: 45_000 });
test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 AC-27: with the display off, or the outlet closed, the screen says so and the kitchen works as before.
test.describe('order-ready screens: switched off', () => {
    test.setTimeout(240_000);

    // Its own outlet, so the shared one is never closed; left inactive afterwards.
    const own = { code: 'SCRA' };
    test.beforeEach(({ arrange }) => {
        arrange('screen.outlet', own);
        arrange('screen.reset', own);
    });
    test.afterEach(({ arrange }) => {
        arrange('screen.reset', own);
        arrange('screen.setting', { ...own, enabled: 0 });
        arrange('screen.outlet', { ...own, is_active: 0, is_sales_enabled: 0 });
    });

    test('a switched-off screen shows no columns and comes back without a reload', { tag: ['@REQ-012-AC-27'] }, async ({ page, browser, arrange }) => {
        arrange('screen.setting', { ...own, enabled: 1 });
        const token = arrange('screen.create', own).tokens[0];
        await page.goto(`/layar/${token}`);
        const columns = page.getByRole('heading', { name: 'Siap diambil' });
        const off = page.getByText('Layar pesanan siap dimatikan untuk outlet ini');
        await expect(columns).toBeVisible();

        arrange('screen.setting', { ...own, enabled: 0 });
        await expect(off).toBeVisible({ timeout: 11_000 });
        await expect(page.getByRole('heading', { level: 2 })).toHaveCount(0);
        await page.reload();
        await expect(off).toBeVisible();

        const staff = await browser.newPage();
        const admin = arrange('platform.user', { role: 'super-admin' });
        await signIn(staff, admin.email);
        await staff.goto('/dashboard/kitchen');
        await expect(staff.getByRole('main').getByRole('heading', { name: 'Layar Dapur', exact: true })).toBeVisible();
        await staff.close();

        arrange('screen.setting', { ...own, enabled: 1 });
        await expect(columns).toBeVisible({ timeout: 11_000 });

        for (const closed of [{ is_sales_enabled: 0 }, { is_active: 0 }]) {
            arrange('screen.outlet', { ...own, ...closed });
            await expect(off).toBeVisible({ timeout: 11_000 });
            await expect(columns).toHaveCount(0);
            arrange('screen.outlet', own);
            await expect(columns).toBeVisible({ timeout: 11_000 });
        }
    });
});
