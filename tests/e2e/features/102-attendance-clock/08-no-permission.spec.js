import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { clockBar, postClock } from '../../support/attendance.js';

test.describe('102-attendance-clock', () => {
    test('without attendance-clock there is no button, no menu entry, and the server refuses', { tag: ['@REQ-015-AC-08'] }, async ({ page, arrange }) => {
        const staff = arrange('attendance.no-permission');
        await signIn(page, staff.email);
        // The sign-in may land on the POS, which has no sidebar.
        await page.goto('/dashboard');
        const menu = page.locator('nav.dashboard-scrollbar');
        await expect(menu.getByRole('link').first()).toBeVisible();
        await expect(menu.getByRole('link', { name: 'Absensi saya' })).toHaveCount(0);
        await expect(clockBar(page)).toHaveCount(0);

        expect(await postClock(page, 'clock-in')).toEqual([403]);
        expect(await postClock(page, 'clock-out')).toEqual([403]);
        expect((await page.goto('/dashboard/attendance/mine')).status()).toBe(403);
        expect(arrange('attendance.count', { user: staff.user })).toEqual({ total: 0, open: 0 });
    });
});
