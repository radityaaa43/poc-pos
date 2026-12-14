import { test, expect } from '../../support/fixtures.js';
import { closeBoard, countTones, numbers, openBoard, order, tones } from '../../support/ready-screen.js';

// REQ-012 AC-23: one chime and a mark when numbers turn ready, sound only after Nyalakan suara and while the outlet allows it.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('one chime per answer after the tap, only a mark without it or with sound off', { tag: ['@REQ-012-AC-23', '@BR-2'] }, async ({ page, arrange, uniq }) => {
        await countTones(page);
        const [token] = openBoard(arrange);
        const sales = ['Satu', 'Dua', 'Tiga', 'Empat'].map((name) => order(arrange, { prefix: uniq(name) }));
        const ready = (sale) => arrange('kitchen.set-item', { invoice: sale.invoice, status: 'ready' });
        const item = (sale) => numbers(page, 'Siap diambil').filter({ hasText: sale.number });
        const sound = page.getByRole('button', { name: 'Nyalakan suara', exact: true });
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveCount(4);
        await expect(sound).toBeVisible();

        // No tap yet: the mark only.
        ready(sales[0]);
        await expect(item(sales[0])).toHaveAttribute('data-new', 'true', { timeout: 12_000 });
        expect(await tones(page)).toBe(0);

        await sound.click();
        await expect(sound).toHaveCount(0);
        // Both held back so that one answer brings them together.
        await page.route('**/layar/*/state', (route) => route.abort());
        ready(sales[1]);
        ready(sales[2]);
        await page.unroute('**/layar/*/state');
        for (const sale of [sales[1], sales[2]]) {
            await expect(item(sale)).toHaveAttribute('data-new', 'true', { timeout: 12_000 });
        }
        await expect.poll(() => tones(page)).toBe(2);
        await expect(page.locator('li[data-new]')).toHaveCount(0, { timeout: 12_000 });

        arrange('queue.setting', { queue_chime: 0 });
        ready(sales[3]);
        await expect(item(sales[3])).toHaveAttribute('data-new', 'true', { timeout: 12_000 });
        expect(await tones(page)).toBe(2);
        await page.reload();
        await expect(item(sales[3])).toBeVisible();
        await expect(sound).toHaveCount(0);
    });
});
