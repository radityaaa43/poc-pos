import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order } from '../../support/ready-screen.js';

// REQ-012 AC-24, BR-3: a column shows what fits and says beside its title how many numbers are not on screen.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));
    // Small enough that seven numbers never all fit, tall enough that one row always does.
    test.use({ viewport: { width: 800, height: 450 } });

    test('numbers that do not fit are counted beside the title', { tag: ['@REQ-012-AC-24', '@BR-3'] }, async ({ page, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        for (let count = 0; count < 7; count++) order(arrange, { prefix: uniq('Banyak') });
        await page.goto(`/layar/${token}`);
        const column = page.getByRole('region', { name: 'Sedang dibuat', exact: true });
        const marker = column.getByText(/^\+\d+ lagi$/);
        const shown = numbers(page, 'Sedang dibuat');

        await expect(marker).toBeInViewport();
        const visible = await shown.count();
        expect(visible).toBeGreaterThan(0);
        expect(visible).toBeLessThan(7);
        await expect(marker).toHaveText(`+${7 - visible} lagi`);
        for (const item of await shown.all()) {
            await expect(item).toBeInViewport({ ratio: 1 });
        }

        await page.setViewportSize({ width: 1920, height: 1080 });
        await expect(shown).toHaveCount(7);
        await expect(marker).toHaveCount(0);
    });
});
