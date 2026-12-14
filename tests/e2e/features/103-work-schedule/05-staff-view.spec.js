import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { openWeek, rosterRow, sendRoster } from '../../support/roster.js';

test.describe('103-work-schedule', () => {
    test('a staff member without the manage permission sees only their own row, read-only', { tag: ['@REQ-015-AC-13'] }, async ({ page, arrange }) => {
        const shop = arrange('roster.setup');
        arrange('roster.entry', { outlet_id: shop.outlet_id, user_id: shop.ayu_id, date: shop.today });
        arrange('roster.entry', { outlet_id: shop.outlet_id, user_id: shop.budi_id, date: shop.today, start: '10:00', end: '18:00' });
        await signIn(page, shop.ayu);
        await openWeek(page, shop.today);

        await expect(page.getByRole('main').getByRole('heading', { name: 'Jadwal kerja', exact: true })).toBeVisible();
        await expect(rosterRow(page, shop.ayu_name)).toBeVisible();
        await expect(rosterRow(page, shop.ayu_name)).toContainText('08:00–16:00');
        await expect(page.getByRole('row')).toHaveCount(2);
        await expect(page.getByText(shop.budi_name)).toHaveCount(0);
        await expect(page.getByRole('table').getByRole('button')).toHaveCount(0);

        // Failure path: a direct edit with the page's session is refused.
        const edit = { user_id: shop.ayu_id, work_date: shop.tomorrow };
        expect((await sendRoster(page, 'PUT', { ...edit, start: '09:00', end: '17:00' })).status).toBe(403);
        expect((await sendRoster(page, 'DELETE', { user_id: shop.ayu_id, work_date: shop.today })).status).toBe(403);
        expect(arrange('roster.count', { outlet_id: shop.outlet_id })).toEqual({ count: 2, start: '08:00', end: '16:00' });
    });
});
