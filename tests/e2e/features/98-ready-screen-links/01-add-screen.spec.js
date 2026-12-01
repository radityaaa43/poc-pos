import { test, expect as baseExpect } from '../../support/fixtures.js';
import { confirmPassword, field, signIn } from '../../support/platform.js';

// Pages here are slow to answer on a shared machine: wait longer than the 15 s default.
const expect = baseExpect.configure({ timeout: 45_000 });
test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 AC-03: an owner adds a screen, copies its link once, replaces it and revokes it.
test.describe('order-ready screens', () => {
    test.setTimeout(240_000);

    // Every step starts and leaves the outlet with no screens and the display never saved.
    const clean = ({ arrange }) => {
        arrange('screen.reset', {});
        arrange('queue.reset', {});
    };
    test.beforeEach(clean);
    test.afterEach(clean);

    test('a screen is added, its link shows once, and it can be replaced and revoked', { tag: ['@REQ-012-AC-03'] }, async ({ page, arrange }) => {
        arrange('screen.setting', { enabled: 1 });
        const admin = arrange('platform.user', { role: 'super-admin' });
        await signIn(page, admin.email);
        await confirmPassword(page);
        await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);

        await page.goto('/dashboard/settings/outlets');
        const outletRow = page.locator('div.p-4').filter({ has: page.getByRole('heading', { name: 'Outlet E2E', exact: true, level: 2 }) });
        await outletRow.getByRole('link', { name: 'Layar Pesanan Siap' }).click();
        const main = page.getByRole('main');
        await expect(main.getByRole('heading', { name: 'Layar Pesanan Siap', level: 1 })).toBeVisible();
        await expect(main.getByText('Belum ada layar.')).toBeVisible();

        const add = async () => {
            await page.getByRole('button', { name: 'Tambah layar' }).click();
            await field(page, 'Nama layar').fill('TV depan');
            await main.getByLabel('Bahasa', { exact: true }).selectOption('id');
            await page.getByRole('button', { name: 'Buat layar' }).click();
        };
        await add();
        await expect(page.getByText('Layar berhasil dibuat.')).toBeVisible();
        const link = main.getByLabel('Tautan layar (hanya tampil sekali)');
        await expect(link).toHaveValue(/\/layar\/[0-9a-f]{64}$/);
        const first = await link.inputValue();
        await page.getByRole('button', { name: 'Salin tautan' }).click();
        await expect(page.getByText('Tautan disalin.')).toBeVisible();
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(first);

        // Shown once.
        await page.reload();
        await expect(link).toHaveCount(0);
        const row = main.getByRole('listitem').filter({ hasText: 'TV depan' });
        await expect(row).toContainText('Aktif');
        await expect(row).toContainText('Terakhir terhubung: Belum pernah');

        await row.getByRole('button', { name: 'Buat ulang tautan' }).click();
        await expect(link).toHaveValue(/\/layar\/[0-9a-f]{64}$/);
        await expect(link).not.toHaveValue(first);

        await row.getByRole('button', { name: 'Cabut' }).click();
        await expect(row).toContainText('Dicabut');
        await expect(row.getByRole('button')).toHaveCount(0);

        const state = arrange('screen.state', { token: first.split('/').pop() });
        expect(state).toMatchObject({
            screens: [{ name: 'TV depan', status: 'revoked' }],
            audits: ['Order-ready screen created', 'Order-ready screen link regenerated', 'Order-ready screen revoked'],
            token_stored: false,
        });

        // The revoked screen's name is free; a second active one with it is refused.
        await add();
        await expect(link).toHaveValue(/\/layar\/[0-9a-f]{64}$/);
        await add();
        await expect(main.getByText('Nama layar sudah dipakai di outlet ini.')).toBeVisible();
        expect(arrange('screen.state', {}).screens).toHaveLength(2);
    });
});
