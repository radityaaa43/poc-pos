import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { clockBar, wibNow } from '../../support/attendance.js';

test.describe('102-attendance-clock', () => {
    test('Absen masuk records the entry, toasts the time and the bar shows Masuk sejak', { tag: ['@REQ-015-AC-01', '@BR-7'] }, async ({ page, arrange }) => {
        const shop = arrange('attendance.setup');
        await signIn(page, shop.email);
        const bar = clockBar(page);
        const clockIn = bar.getByRole('button', { name: 'Absen masuk', exact: true });
        await expect(clockIn).toBeVisible();
        expect((await clockIn.boundingBox()).height).toBeGreaterThanOrEqual(44);

        const time = wibNow();
        await clockIn.click();
        await expect(page.getByText(new RegExp(`^Absen masuk tercatat pukul ${time}\\.$`))).toBeVisible();
        await expect(bar.getByText(new RegExp(`^Masuk sejak ${time}$`))).toBeVisible();
        await expect(clockIn).toBeHidden();
        const clockOut = bar.getByRole('button', { name: 'Absen pulang', exact: true });
        await expect(clockOut).toBeVisible();
        expect((await clockOut.boundingBox()).height).toBeGreaterThanOrEqual(44);
        expect(arrange('attendance.count', { user: shop.user })).toEqual({ total: 1, open: 1 });
    });
});
