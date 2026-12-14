import { test, expect } from '../../support/fixtures.js';
import { closeBoard, countTones, numbers, openBoard, order, tones } from '../../support/ready-screen.js';

// REQ-012 AC-23: a screen back after more than a minute loads what is there without a chime.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('after more than a minute away the new numbers appear silently', { tag: ['@REQ-012-AC-23'] }, async ({ page, arrange, uniq }) => {
        await countTones(page);
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Senyap') });
        await page.clock.install();
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number]);
        await page.getByRole('button', { name: 'Nyalakan suara', exact: true }).click();

        await page.route('**/layar/*/state', (route) => route.abort());
        await page.clock.runFor(61_000);
        arrange('kitchen.set-item', { invoice: sale.invoice, status: 'ready' });
        await page.unroute('**/layar/*/state');
        await page.clock.runFor(6_000);

        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number], { timeout: 12_000 });
        await expect(page.locator('li[data-new]')).toHaveCount(0);
        expect(await tones(page)).toBe(0);
    });
});
