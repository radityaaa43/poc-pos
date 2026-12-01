import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order } from '../../support/ready-screen.js';

// REQ-012 AC-24: very large numbers, columns told apart by title and icon, a new number marked by more than colour.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test.use({ viewport: { width: 1920, height: 1080 } });

    test('numbers are large, a new one is marked, and reduced motion stops only the pulse', { tag: ['@REQ-012-AC-24'] }, async ({ page, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const [first, second] = ['Besar', 'Tenang'].map((name) => order(arrange, { prefix: uniq(name) }));
        const item = (sale) => numbers(page, 'Siap diambil').filter({ hasText: sale.number });
        const motion = (sale) => item(sale).evaluate((element) => getComputedStyle(element).animationName);
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveCount(2);
        const size = await numbers(page, 'Sedang dibuat').first().evaluate((element) => parseFloat(getComputedStyle(element).fontSize));
        expect(size).toBeGreaterThanOrEqual(96);
        for (const name of ['Sedang dibuat', 'Siap diambil']) {
            await expect(page.getByRole('heading', { name, exact: true }).locator('svg')).toBeVisible();
        }

        arrange('kitchen.set-item', { invoice: first.invoice, status: 'ready' });
        await expect(item(first)).toHaveAttribute('data-new', 'true', { timeout: 12_000 });
        await expect(item(first).locator('svg')).toBeVisible();
        expect(await motion(first)).toBe('pulse');

        await page.emulateMedia({ reducedMotion: 'reduce' });
        arrange('kitchen.set-item', { invoice: second.invoice, status: 'ready' });
        await expect(item(second)).toHaveAttribute('data-new', 'true', { timeout: 12_000 });
        expect(await motion(second)).toBe('none');
        await expect(item(second).locator('svg')).toBeVisible();
    });
});
