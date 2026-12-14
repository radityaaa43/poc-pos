import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { clockBar, postClock } from '../../support/attendance.js';

test.describe('102-attendance-clock', () => {
    test('two clock-ins at once leave one open entry, and a clock-out with none open is refused', { tag: ['@REQ-015-AC-05'] }, async ({ page, arrange }) => {
        const shop = arrange('attendance.setup');
        await signIn(page, shop.email);
        await expect(clockBar(page).getByRole('button', { name: 'Absen masuk', exact: true })).toBeVisible();

        // Two devices tapping together: one wins, the other is refused.
        await postClock(page, 'clock-in', 2);
        expect(arrange('attendance.count', { user: shop.user })).toEqual({ total: 1, open: 1 });

        // This tab shows Absen pulang; another device clocks out first.
        await page.reload();
        const clockOut = clockBar(page).getByRole('button', { name: 'Absen pulang', exact: true });
        await expect(clockOut).toBeVisible();
        await postClock(page, 'clock-out');
        expect(arrange('attendance.count', { user: shop.user })).toEqual({ total: 1, open: 0 });

        await clockOut.click();
        await expect(page.getByText('Anda belum absen masuk.')).toBeVisible();
        await expect(clockBar(page).getByRole('button', { name: 'Absen masuk', exact: true })).toBeVisible();
        expect(arrange('attendance.count', { user: shop.user })).toEqual({ total: 1, open: 0 });
    });
});
