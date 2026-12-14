import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { clockBar, gotoMine, wibNow } from '../../support/attendance.js';

test.describe('102-attendance-clock', () => {
    test('clocking out at another outlet closes the entry and keeps the outlet it started at', { tag: ['@REQ-015-AC-02'] }, async ({ page, arrange }) => {
        const shop = arrange('attendance.setup');
        const entry = arrange('attendance.entry', { user: shop.user, hours_ago: 1, open: 1, outlet: 'A' });
        await signIn(page, shop.email);

        // The header picker moves the active outlet to B.
        const picker = page.getByRole('banner').getByRole('combobox');
        const switched = page.waitForResponse((response) => response.url().endsWith('/dashboard/outlet') && response.request().method() === 'POST');
        await picker.selectOption(String(shop.outlet_b));
        await switched;
        await expect(picker.locator('option:checked')).toContainText(shop.outlet_b_name);

        const bar = clockBar(page);
        await expect(bar.getByText(`Masuk sejak ${entry.in}`)).toBeVisible();
        const time = wibNow();
        await bar.getByRole('button', { name: 'Absen pulang', exact: true }).click();
        await expect(page.getByText(new RegExp(`^Absen pulang tercatat pukul ${time}\\. Total 1 jam \\d{1,2} menit\\.$`))).toBeVisible();
        await expect(bar.getByRole('button', { name: 'Absen masuk', exact: true })).toBeVisible();
        expect(arrange('attendance.count', { user: shop.user })).toEqual({ total: 1, open: 0 });

        await gotoMine(page, entry.month);
        const row = page.locator('tr', { hasText: shop.outlet_a_name });
        await expect(row).toHaveCount(1);
        await expect(row).toContainText('Selesai');
        await expect(page.locator('tr', { hasText: shop.outlet_b_name })).toHaveCount(0);
    });
});
