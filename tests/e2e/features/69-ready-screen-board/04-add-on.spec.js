import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order } from '../../support/ready-screen.js';

// REQ-012 AC-16: more food for a ready order sends its number back until that is ready too.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('an add-on returns a ready number to the making column', { tag: ['@REQ-012-AC-16'] }, async ({ page, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Awal') });
        arrange('kitchen.set-item', { invoice: sale.invoice, status: 'ready' });
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number]);

        const addOn = arrange('kitchen-sale', { prefix: uniq('Tambah'), add_on_to: sale.invoice });
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number], { timeout: 12_000 });
        await expect(numbers(page, 'Siap diambil')).toHaveCount(0);

        arrange('kitchen.set-item', { invoice: addOn.invoice, status: 'ready' });
        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number], { timeout: 12_000 });
        await expect(numbers(page, 'Sedang dibuat')).toHaveCount(0);
    });
});
