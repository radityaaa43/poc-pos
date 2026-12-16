import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { fillCell, openWeek, rosterCell, sendRoster } from '../../support/roster.js';

test.describe('103-work-schedule', () => {
    test('the page and its two refusals read in English', { tag: ['@BR-6'] }, async ({ page, arrange }) => {
        const shop = arrange('roster.setup', { locale: 'en' });
        arrange('roster.entry', { outlet_id: shop.outlet_id, user_id: shop.ayu_id, date: shop.yesterday });
        await signIn(page, shop.manager);
        // The login page is Indonesian; the app reloads itself once the user's saved English arrives (#761).
        // Wait for that reload: the next navigation would race it (ERR_ABORTED).
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await openWeek(page, shop.today);

        await expect(page.getByRole('main').getByRole('heading', { name: 'Work schedule', exact: true })).toBeVisible();
        for (const day of ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']) {
            await expect(page.getByRole('columnheader', { name: new RegExp(`^${day}`) })).toBeVisible();
        }

        await rosterCell(page, shop.ayu_name, shop.today).getByRole('button').click();
        const dialog = await fillCell(page, { start: '09:00', end: '09:00' }, { start: 'Start time', end: 'End time', save: 'Save' });
        await expect(dialog.getByText('The end time must differ from the start time.')).toBeVisible();

        const past = await sendRoster(page, 'PUT', { user_id: shop.ayu_id, work_date: shop.yesterday, start: '09:00', end: '17:00' });
        expect(past.body.errors.work_date).toEqual(["A schedule for a past day can't be changed."]);
    });
});
