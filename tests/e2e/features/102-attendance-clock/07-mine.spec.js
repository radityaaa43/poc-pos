import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

test.describe('102-attendance-clock', () => {
    test('Absensi saya lists the month with its tags and durations, switches month and says when a month is empty', { tag: ['@REQ-015-AC-07', '@BR-8'] }, async ({ page, arrange }) => {
        const shop = arrange('attendance.setup');
        arrange('attendance.entry', { user: shop.user, months_ago: 0, at_hours: 1, open: 0, minutes: 90, corrected: 1 });
        arrange('attendance.entry', { user: shop.user, months_ago: 0, at_hours: 3, open: 0, minutes: 45, source: 'manager', outlet: 'B' });
        const last = arrange('attendance.entry', { user: shop.user, months_ago: 1, open: 0, minutes: 480 });
        await signIn(page, shop.email);

        await page.locator('nav.dashboard-scrollbar').getByRole('link', { name: 'Absensi saya' }).click();
        await expect(page.locator('main').getByRole('heading', { name: 'Absensi saya', level: 1 })).toBeVisible();
        for (const name of ['Tanggal', 'Outlet', 'Masuk', 'Pulang', 'Durasi', 'Status']) {
            await expect(page.getByRole('columnheader', { name })).toBeVisible();
        }

        const corrected = page.locator('tr', { hasText: 'Dikoreksi' });
        await expect(corrected).toHaveCount(1);
        await expect(corrected).toContainText(shop.outlet_a_name);
        await expect(corrected).toContainText('1 jam 30 menit');
        await expect(corrected).toContainText('Selesai');
        const added = page.locator('tr', { hasText: 'Ditambahkan manajer' });
        await expect(added).toHaveCount(1);
        await expect(added).toContainText(shop.outlet_b_name);
        await expect(added).toContainText('0 jam 45 menit');
        await expect(page.getByText('8 jam 0 menit')).toHaveCount(0);

        // Last month: its own row only.
        await page.getByLabel('Bulan', { exact: true }).fill(last.month);
        const old = page.locator('tr', { hasText: '8 jam 0 menit' });
        await expect(old).toHaveCount(1);
        await expect(old).toContainText(`${last.month}-10`);
        await expect(old).toContainText('Selesai');
        await expect(page.getByText('Dikoreksi')).toHaveCount(0);

        // A month with nothing in it.
        await page.getByLabel('Bulan', { exact: true }).fill('2020-01');
        await expect(page.getByText('Belum ada absen di bulan ini.')).toBeVisible();
        await expect(page.getByRole('table')).toHaveCount(0);
    });
});
