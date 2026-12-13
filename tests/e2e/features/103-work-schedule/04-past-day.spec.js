import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { expectNoControl, openWeek, rosterCell, sendRoster } from '../../support/roster.js';

const PAST = 'Jadwal hari yang sudah lewat tidak bisa diubah.';

test.describe('103-work-schedule', () => {
    test('a past day has no form and the server refuses to add, change or clear it', { tag: ['@REQ-015-AC-12'] }, async ({ page, arrange }) => {
        const shop = arrange('roster.setup');
        arrange('roster.entry', { outlet_id: shop.outlet_id, user_id: shop.ayu_id, date: shop.yesterday });
        await signIn(page, shop.manager);
        // Yesterday may sit in last week (on a Monday): open the week that holds it.
        await openWeek(page, shop.yesterday);
        const cell = rosterCell(page, shop.ayu_name, shop.yesterday);

        await expect(cell).toHaveText('08:00–16:00');
        await expectNoControl(cell);
        await expectNoControl(rosterCell(page, shop.budi_name, shop.yesterday));

        const data = { user_id: shop.ayu_id, work_date: shop.yesterday };
        for (const [method, extra] of [['PUT', { start: '09:00', end: '17:00' }], ['DELETE', {}]]) {
            const refused = await sendRoster(page, method, { ...data, ...extra });
            expect(refused.status).toBe(422);
            expect(refused.body.errors.work_date).toEqual([PAST]);
        }
        // Adding to an empty past cell is refused as well.
        const added = await sendRoster(page, 'PUT', { user_id: shop.budi_id, work_date: shop.yesterday, start: '09:00', end: '17:00' });
        expect(added.body.errors.work_date).toEqual([PAST]);

        // The schedule of that day is untouched.
        expect(arrange('roster.count', { outlet_id: shop.outlet_id })).toEqual({ count: 1, start: '08:00', end: '16:00' });
    });
});
