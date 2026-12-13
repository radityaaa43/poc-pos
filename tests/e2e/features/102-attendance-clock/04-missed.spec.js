import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { clockBar, gotoMine, wibNow } from '../../support/attendance.js';

test.describe('102-attendance-clock', () => {
    test('an entry open for 17 hours is a missed clock-out: it does not block a new clock-in and counts no hours', { tag: ['@REQ-015-AC-04'] }, async ({ page, arrange }) => {
        const shop = arrange('attendance.setup');
        const old = arrange('attendance.entry', { user: shop.user, hours_ago: 17, open: 1, outlet: 'A' });
        await signIn(page, shop.email);

        const bar = clockBar(page);
        const time = wibNow();
        await bar.getByRole('button', { name: 'Absen masuk', exact: true }).click();
        await expect(page.getByText(new RegExp(`^Absen masuk tercatat pukul ${time}\\.$`))).toBeVisible();
        expect(arrange('attendance.count', { user: shop.user })).toEqual({ total: 2, open: 2 });

        // The old row may belong to last month when this runs in the first hours of a month.
        await gotoMine(page, old.month);
        const row = page.locator('tr', { hasText: 'Lupa absen pulang' });
        await expect(row).toHaveCount(1);
        const cells = row.locator('td');
        await expect(cells.nth(2)).toHaveText(old.in);
        await expect(cells.nth(3)).toHaveText('-');
        await expect(cells.nth(4)).toHaveText('-');
    });
});
