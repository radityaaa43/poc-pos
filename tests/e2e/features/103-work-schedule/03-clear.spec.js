import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { openWeek, rosterCell } from '../../support/roster.js';

test.describe('103-work-schedule', () => {
    test('Hapus empties the cell and removes the schedule of that day', { tag: ['@REQ-015-AC-11'] }, async ({ page, arrange }) => {
        const shop = arrange('roster.setup');
        arrange('roster.entry', { outlet_id: shop.outlet_id, user_id: shop.ayu_id, date: shop.today });
        await signIn(page, shop.manager);
        await openWeek(page, shop.today);
        const cell = rosterCell(page, shop.ayu_name, shop.today);
        await expect(cell).toHaveText('08:00–16:00');
        expect(arrange('roster.count', { outlet_id: shop.outlet_id, user_id: shop.ayu_id }).count).toBe(1);

        await cell.getByRole('button').click();
        await page.getByRole('dialog').getByRole('button', { name: 'Hapus', exact: true }).click();

        await expect(page.getByText('Jadwal kerja berhasil dihapus.')).toBeVisible();
        await expect(cell).toHaveText('-');
        expect(arrange('roster.count', { outlet_id: shop.outlet_id, user_id: shop.ayu_id }).count).toBe(0);
    });
});
