import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order } from '../../support/ready-screen.js';

// REQ-012 AC-28: without answers the screen says its numbers may be old, and recovers by itself.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('a lost connection shows the banner and dims the columns until answers return', { tag: ['@REQ-012-AC-28'] }, async ({ page, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const before = order(arrange, { prefix: uniq('Sebelum') });
        await page.clock.install();
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([before.number]);
        await page.evaluate(() => (window.loadedOnce = true));
        const banner = page.getByRole('alert');
        await expect(banner).toHaveCount(0);

        await page.route('**/layar/*/state', (route) => route.abort());
        await page.clock.runFor(25_000);
        await expect(banner).toHaveText('Koneksi terputus, data mungkin tidak terbaru');
        for (const name of ['Sedang dibuat', 'Siap diambil']) {
            await expect(page.getByRole('region', { name, exact: true })).toHaveClass(/opacity-50/);
        }
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([before.number]);
        arrange('kitchen.set-item', { invoice: before.invoice, status: 'ready' });

        await page.unroute('**/layar/*/state');
        await page.clock.runFor(6_000);
        await expect(banner).toHaveCount(0, { timeout: 12_000 });
        await expect(numbers(page, 'Siap diambil')).toHaveText([before.number]);
        await expect(page.getByRole('region', { name: 'Siap diambil', exact: true })).not.toHaveClass(/opacity-50/);
        expect(await page.evaluate(() => window.loadedOnce)).toBe(true);
    });
});
