import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { clockBar, wibNow } from '../../support/attendance.js';

test.describe('102-attendance-clock', () => {
    test('the buttons, the bar and every message read in English for an English user', { tag: ['@BR-7'] }, async ({ page, arrange }) => {
        const shop = arrange('attendance.setup', { locale: 'en' });
        await signIn(page, shop.email);
        // The login page is Indonesian; the app reloads itself once the user's saved English arrives (#761).
        // Wait for that reload: a page.reload() here would race it (ERR_ABORTED).
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');

        const bar = clockBar(page);
        const time = wibNow();
        await bar.getByRole('button', { name: 'Clock in', exact: true }).click();
        await expect(page.getByText(new RegExp(`^Clocked in at ${time}\\.$`))).toBeVisible();
        await expect(bar.getByText(new RegExp(`^In since ${time}$`))).toBeVisible();

        // A second tab opens while the entry is open, so it shows Clock out too.
        const other = await page.context().newPage();
        await other.goto('/dashboard/access');
        const staleClockOut = clockBar(other).getByRole('button', { name: 'Clock out', exact: true });
        await expect(staleClockOut).toBeVisible();

        await bar.getByRole('button', { name: 'Clock out', exact: true }).click();
        await expect(page.getByText(new RegExp(`^Clocked out at ${time}\\. Total 0 h [0-2] min\\.$`))).toBeVisible();

        await staleClockOut.click();
        await expect(other.getByText('You are not clocked in.')).toBeVisible();
        await other.close();
    });
});
