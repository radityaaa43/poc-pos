import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { clockBar } from '../../support/attendance.js';

test.describe('102-attendance-clock', () => {
    test('a second clock-in while one is open is refused and names the outlet and the time', { tag: ['@REQ-015-AC-03'] }, async ({ page, arrange }) => {
        const shop = arrange('attendance.setup');
        // This tab still shows Absen masuk when the other device clocks in.
        await signIn(page, shop.email);
        const bar = clockBar(page);
        const clockIn = bar.getByRole('button', { name: 'Absen masuk', exact: true });
        await expect(clockIn).toBeVisible();

        const entry = arrange('attendance.entry', { user: shop.user, hours_ago: 2, open: 1, outlet: 'A' });
        await clockIn.click();
        await expect(page.getByText(`Anda sudah absen masuk di ${shop.outlet_a_name} sejak ${entry.in}.`)).toBeVisible();
        expect(arrange('attendance.count', { user: shop.user })).toEqual({ total: 1, open: 1 });

        // The refused click refreshed the bar, and so does a reload.
        for (const reload of [false, true]) {
            if (reload) await page.reload();
            await expect(bar.getByText(`Masuk sejak ${entry.in}`)).toBeVisible();
            await expect(clockIn).toHaveCount(0);
        }
    });
});
