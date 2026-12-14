import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { openWeek, expectNoControl, rosterCell } from '../../support/roster.js';

test.describe('103-work-schedule', () => {
    test('an empty cell shows a dash and opens the form; an outlet without staff says so', { tag: ['@BR-7'] }, async ({ page, arrange }) => {
        const shop = arrange('roster.setup');
        await signIn(page, shop.manager);
        await openWeek(page, shop.today);

        // Today: the dash opens the form for a manager.
        const today = rosterCell(page, shop.ayu_name, shop.today);
        await expect(today).toHaveText('-');
        await today.getByRole('button', { name: '-', exact: true }).click();
        await expect(page.getByRole('dialog').getByLabel('Jam mulai', { exact: true })).toBeVisible();
        await page.getByRole('dialog').getByRole('button', { name: 'Batal', exact: true }).click();
        await expect(page.getByRole('dialog')).toBeHidden();

        // A past day: the dash is plain text.
        await openWeek(page, shop.yesterday);
        const past = rosterCell(page, shop.ayu_name, shop.yesterday);
        await expect(past).toHaveText('-');
        await expectNoControl(past);

        const empty = arrange('roster.setup', { staff: '0' });
        await page.context().clearCookies();
        await signIn(page, empty.manager);
        await openWeek(page, empty.today);
        await expect(page.getByText('Belum ada staf untuk outlet ini.')).toBeVisible();
        await expect(page.getByRole('table')).toHaveCount(0);
    });
});
