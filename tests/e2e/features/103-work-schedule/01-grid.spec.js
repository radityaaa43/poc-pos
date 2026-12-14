import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { openWeek, rosterRow } from '../../support/roster.js';

test.describe('103-work-schedule', () => {
    test('the manager sees a Monday to Sunday grid of the outlet staff and moves between weeks', { tag: ['@REQ-015-AC-09'] }, async ({ page, arrange }) => {
        const shop = arrange('roster.setup');
        await signIn(page, shop.manager);
        await openWeek(page, shop.week);

        await expect(page.getByRole('main').getByRole('heading', { name: 'Jadwal kerja', exact: true })).toBeVisible();
        for (const day of ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu']) {
            await expect(page.getByRole('columnheader', { name: new RegExp(`^${day}`) })).toBeVisible();
        }
        await expect(rosterRow(page, shop.ayu_name)).toBeVisible();
        await expect(rosterRow(page, shop.budi_name)).toBeVisible();
        await expect(page.getByRole('row')).toHaveCount(3);
        // Failure path: a staff member of another outlet is not listed.
        await expect(page.getByText(shop.citra_name)).toHaveCount(0);

        const next = new Date(`${shop.week}T00:00:00Z`);
        next.setUTCDate(next.getUTCDate() + 7);
        await page.getByRole('button', { name: 'Minggu berikutnya', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`week=${next.toISOString().slice(0, 10)}`));
        await expect(rosterRow(page, shop.ayu_name)).toBeVisible();

        await page.getByRole('button', { name: 'Minggu sebelumnya', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`week=${shop.week}`));
    });
});
