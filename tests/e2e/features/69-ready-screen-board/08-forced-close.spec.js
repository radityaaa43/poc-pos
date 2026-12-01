import { confirmPassword, signIn } from '../../support/platform.js';
import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order } from '../../support/ready-screen.js';

// REQ-012 AC-20: food marked Tidak diambil by a forced shift close leaves the screen.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('a forced shift close takes the number off the screen', { tag: ['@REQ-012-AC-20'] }, async ({ page, browser, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Tutup') });
        arrange('kitchen.set-item', { invoice: sale.invoice, status: 'ready' });
        const { shift_id } = arrange('shiftclose.state', { invoice: sale.invoice });
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number]);

        // A fresh login, so the password confirmation never leaks into the manager's shared saved session.
        const staff = await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' });
        const manager = await staff.newPage();
        await signIn(manager, 'manager@e2e.test');
        await confirmPassword(manager);
        await manager.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await manager.getByRole('spinbutton').fill('100000');
        await manager.getByLabel('Catatan tutup paksa').fill('Tamu sudah pulang');
        await manager.getByRole('button', { name: 'Tutup paksa' }).click();
        await expect(manager.getByText('Force Closed', { exact: true })).toBeVisible({ timeout: 30_000 });
        await staff.close();

        expect(arrange('kitchen.items', { invoice: sale.invoice }).statuses).toEqual(['not_collected']);
        await expect(numbers(page, 'Siap diambil')).toHaveCount(0, { timeout: 12_000 });
        await expect(numbers(page, 'Sedang dibuat')).toHaveCount(0);
    });
});
