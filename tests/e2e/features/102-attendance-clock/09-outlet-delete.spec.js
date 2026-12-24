import { test, expect } from '../../support/fixtures.js';
import { confirmPassword, signIn } from '../../support/platform.js';

test.describe('102-attendance-clock', () => {
    test('an outlet whose only history is an attendance entry cannot be deleted', { tag: ['@BR-5'] }, async ({ page, arrange }) => {
        const admin = arrange('platform.user', { role: 'super-admin' });
        const seed = arrange('attendance.outlet-with-entry');
        await signIn(page, admin.email);
        await confirmPassword(page);
        await page.goto('/dashboard/settings/outlets');

        const row = page.locator('div.p-4').filter({ has: page.getByRole('heading', { name: seed.outlet_name, level: 2 }) });
        await expect(row).toBeVisible();
        await row.getByRole('button').last().click();
        await page.getByRole('dialog').getByRole('button', { name: 'Hapus', exact: true }).click();

        await expect(page.getByText('Outlet ini punya data absensi dan tidak bisa dihapus.')).toBeVisible();
        await expect(page.getByRole('heading', { name: seed.outlet_name, level: 2 })).toBeVisible();
    });
});
