import { test, expect as baseExpect } from '../../support/fixtures.js';
import { confirmPassword, field, signIn } from '../../support/platform.js';

const expect = baseExpect.configure({ timeout: 45_000 });
test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 AC-03, the refusals: the cap of ten, the display off, and a user who may not edit the outlet.
test.describe('order-ready screens: limits', () => {
    test.setTimeout(240_000);

    const clean = ({ arrange }) => {
        arrange('screen.reset', {});
        arrange('queue.reset', {});
    };
    test.beforeEach(clean);
    test.afterEach(clean);

    test('an eleventh screen is refused, and nothing can be added while the display is off', { tag: ['@REQ-012-AC-03'] }, async ({ page, arrange }) => {
        arrange('screen.setting', { enabled: 1 });
        const { outlet_id } = arrange('screen.create', { count: 10 });
        const admin = arrange('platform.user', { role: 'super-admin' });
        await signIn(page, admin.email);
        await confirmPassword(page);
        await page.goto(`/dashboard/settings/outlets/${outlet_id}/ready-screens`);

        await page.getByRole('button', { name: 'Tambah layar' }).click();
        await field(page, 'Nama layar').fill('Layar 11');
        await page.getByRole('button', { name: 'Buat layar' }).click();
        await expect(page.getByText('Maksimal 10 layar aktif per outlet.')).toBeVisible();
        expect(arrange('screen.state', {}).screens).toHaveLength(10);

        arrange('screen.setting', { enabled: 0 });
        await page.reload();
        await expect(page.getByText('Nyalakan Layar Pesanan Siap di pengaturan outlet dulu.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Tambah layar' })).toBeDisabled();
    });

    test('a user without outlets-update gets no link and no page', { tag: ['@REQ-012-AC-03'] }, async ({ page, arrange, uniq }) => {
        const role = arrange('platform.role', { name: uniq('outlet-viewer'), permissions: 'dashboard-access,outlets-access' });
        const viewer = arrange('platform.user', { role: role.name });
        const { outlet_id } = arrange('screen.setting', { enabled: 1 });

        await signIn(page, viewer.email);
        await page.goto('/dashboard/settings/outlets');
        await expect(page.getByRole('heading', { name: 'Outlet E2E', exact: true, level: 2 })).toBeVisible();
        await expect(page.getByRole('main').getByRole('link', { name: 'Layar Pesanan Siap' })).toHaveCount(0);

        expect((await page.request.get(`/dashboard/settings/outlets/${outlet_id}/ready-screens`)).status()).toBe(403);
    });
});
