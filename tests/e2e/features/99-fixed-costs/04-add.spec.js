import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { rp } from '../../support/reports.js';

test.describe('99-fixed-costs', () => {
    test('a permitted user adds a fixed cost and sees it in the list as Aktif', { tag: ['@REQ-013-AC-10'] }, async ({ page, arrange }) => {
        const seed = arrange('fixed-costs.seed');
        await login(page, seed.email);
        await expect(page).toHaveURL(/\/dashboard/);
        await page.locator('nav.dashboard-scrollbar').getByRole('link', { name: 'Biaya tetap' }).click();
        await expect(page.locator('main').getByRole('heading', { name: 'Biaya tetap', exact: true })).toBeVisible();

        await page.getByRole('button', { name: 'Tambah biaya tetap' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Nama', { exact: true }).fill('Internet');
        await dialog.getByLabel('Outlet', { exact: true }).selectOption(String(seed.outlet_id));
        await dialog.getByLabel('Nominal per bulan').fill('450000');
        await dialog.getByLabel('Bulan mulai').fill(seed.current_month);
        await dialog.getByRole('button', { name: 'Simpan' }).click();

        await expect(page.getByText('Biaya tetap berhasil ditambahkan.')).toBeVisible();
        await expect(dialog).toBeHidden();
        const row = page.getByRole('listitem').filter({ hasText: 'Internet' });
        await expect(row).toContainText(seed.outlet);
        await expect(row).toContainText(rp(450000));
        await expect(row).toContainText('Aktif');
    });
});
