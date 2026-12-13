import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { fillCell, openWeek, rosterCell } from '../../support/roster.js';

test.describe('103-work-schedule', () => {
    test('a saved time shows as start-end, a night shift as (+1), equal times are refused', { tag: ['@REQ-015-AC-10'] }, async ({ page, arrange }) => {
        const shop = arrange('roster.setup');
        await signIn(page, shop.manager);
        await openWeek(page, shop.today);
        const ayu = rosterCell(page, shop.ayu_name, shop.today);
        const dialog = page.getByRole('dialog');

        await ayu.getByRole('button').click();
        await fillCell(page, { start: '08:00', end: '16:00' });
        await expect(page.getByText('Jadwal kerja berhasil disimpan.')).toBeVisible();
        await expect(dialog).toBeHidden();
        await expect(ayu).toHaveText('08:00–16:00');

        // An end earlier than the start ends the next day.
        await ayu.getByRole('button').click();
        await fillCell(page, { start: '22:00', end: '06:00' });
        await expect(dialog).toBeHidden();
        await expect(ayu).toHaveText('22:00–06:00 (+1)');

        // Failure path: equal times are refused and the cell stays as it was.
        const budi = rosterCell(page, shop.budi_name, shop.today);
        await budi.getByRole('button').click();
        await fillCell(page, { start: '09:00', end: '09:00' });
        await expect(dialog.getByText('Jam selesai harus berbeda dari jam mulai.')).toBeVisible();
        await dialog.getByRole('button', { name: 'Batal', exact: true }).click();
        await expect(dialog).toBeHidden();
        await expect(budi).toHaveText('-');
        expect(arrange('roster.count', { outlet_id: shop.outlet_id, user_id: shop.budi_id }).count).toBe(0);
    });
});
