import { test, expect as baseExpect } from '../../support/fixtures.js';
import { confirmPassword, signIn } from '../../support/platform.js';

const expect = baseExpect.configure({ timeout: 45_000 });
test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 AC-03, the cut-off: Cabut and Buat ulang tautan turn an open screen off within 10 seconds.
test.describe('order-ready screens: cut-off', () => {
    test.setTimeout(240_000);

    const clean = ({ arrange }) => {
        arrange('screen.reset', {});
        arrange('queue.reset', {});
    };
    test.beforeEach(clean);
    test.afterEach(clean);

    test('an open screen goes off within ten seconds of a revoke or a new link', { tag: ['@REQ-012-AC-03'] }, async ({ page, browser, arrange }) => {
        arrange('screen.setting', { enabled: 1 });
        const { outlet_id, tokens: [first, second] } = arrange('screen.create', { count: 2 });
        const admin = arrange('platform.user', { role: 'super-admin' });
        await signIn(page, admin.email);
        await confirmPassword(page);

        // Two screens with no login. A second of slack on top of the 10 for a slow machine.
        const open = async (token) => {
            const tv = await browser.newPage();
            await tv.goto(`/layar/${token}`);
            await expect(tv.getByRole('heading', { name: 'Outlet E2E', exact: true, level: 1 })).toBeVisible();
            await expect(tv.getByRole('heading', { name: 'Sedang dibuat' })).toBeVisible();
            await expect(tv.getByRole('heading', { name: 'Siap diambil' })).toBeVisible();
            await expect(tv.getByText(/Diperbarui \d{2}:\d{2}/)).toBeVisible();

            return tv;
        };
        const off = (tv) => expect(tv.getByText('Layar ini sudah tidak aktif')).toBeVisible({ timeout: 11_000 });
        const one = await open(first);
        const two = await open(second);

        await page.goto(`/dashboard/settings/outlets/${outlet_id}/ready-screens`);
        const row = (name) => page.getByRole('main').getByRole('listitem').filter({ hasText: name });
        await expect(row('Layar 1')).not.toContainText('Belum pernah');

        await row('Layar 1').getByRole('button', { name: 'Cabut' }).click();
        await expect(row('Layar 1')).toContainText('Dicabut');
        await off(one);
        await expect(row('Layar 1').getByRole('button')).toHaveCount(0);

        await row('Layar 2').getByRole('button', { name: 'Buat ulang tautan' }).click();
        const link = page.getByRole('main').getByLabel('Tautan layar (hanya tampil sekali)');
        await expect(link).toHaveValue(/\/layar\/[0-9a-f]{64}$/);
        await off(two);

        await two.goto(await link.inputValue());
        await expect(two.getByRole('heading', { name: 'Siap diambil' })).toBeVisible();
        await two.goto(`/layar/${second}`);
        await expect(two.getByText('Layar ini sudah tidak aktif')).toBeVisible();

        expect(arrange('screen.state', {}).audits).toEqual(expect.arrayContaining(['Order-ready screen revoked', 'Order-ready screen link regenerated']));
        await Promise.all([one.close(), two.close()]);
    });
});
