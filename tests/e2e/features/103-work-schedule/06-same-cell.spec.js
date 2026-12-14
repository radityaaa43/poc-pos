import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { openWeek, rosterCell, sendRoster } from '../../support/roster.js';

test.describe('103-work-schedule', () => {
    test('two saves of the same cell at once leave one schedule, the last one wins', { tag: ['@REQ-015-AC-14'] }, async ({ page, arrange }) => {
        const shop = arrange('roster.setup');
        await signIn(page, shop.manager);
        await openWeek(page, shop.today);

        const same = { user_id: shop.ayu_id, work_date: shop.today };
        const answers = await Promise.all([
            sendRoster(page, 'PUT', { ...same, start: '08:00', end: '10:00' }),
            sendRoster(page, 'PUT', { ...same, start: '09:00', end: '11:00' }),
        ]);
        // Neither save may fail: the second one updates the row the first one made.
        expect(answers.every((answer) => answer.status === 302)).toBe(true);

        const saved = arrange('roster.count', { outlet_id: shop.outlet_id, user_id: shop.ayu_id });
        expect(saved.count).toBe(1);
        expect(`${saved.start}–${saved.end}`).toMatch(/^(08:00–10:00|09:00–11:00)$/);

        await openWeek(page, shop.today);
        await expect(rosterCell(page, shop.ayu_name, shop.today)).toHaveText(`${saved.start}–${saved.end}`);
    });
});
