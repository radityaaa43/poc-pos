import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { clockBar } from '../../support/attendance.js';

test.describe('102-attendance-clock', () => {
    test('offline, Absen masuk says it needs the internet and sends nothing', { tag: ['@REQ-015-AC-06'] }, async ({ page, arrange }) => {
        const shop = arrange('attendance.setup');
        await signIn(page, shop.email);
        const clockIn = clockBar(page).getByRole('button', { name: 'Absen masuk', exact: true });
        await expect(clockIn).toBeVisible();

        const sent = [];
        page.on('request', (request) => request.url().includes('/attendance/') && sent.push(request.url()));
        await page.context().setOffline(true);
        await clockIn.click();
        await expect(page.getByText('Absen butuh koneksi internet.')).toBeVisible();
        await page.context().setOffline(false);

        expect(sent).toEqual([]);
        await expect(clockIn).toBeVisible();
        expect(arrange('attendance.count', { user: shop.user })).toEqual({ total: 0, open: 0 });
    });
});
