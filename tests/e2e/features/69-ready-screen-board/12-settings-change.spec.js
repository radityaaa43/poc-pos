import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order } from '../../support/ready-screen.js';

// REQ-012 AC-31: changing the settings mid-day renames no open number; turning the feature off hides, not forgets.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('an open number survives a prefix change and the feature going off and on', { tag: ['@REQ-012-AC-31'] }, async ({ page, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Tetap') });
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number]);

        arrange('queue.setting', { queue_prefix: 'B' });
        const renamed = order(arrange, { prefix: uniq('Sesudah') });
        expect(renamed.number).toMatch(/^B/);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number, renamed.number], { timeout: 12_000 });

        arrange('queue.setting', { queue_enabled: 0 });
        await expect(page.getByText('Layar pesanan siap dimatikan untuk outlet ini')).toBeVisible({ timeout: 12_000 });
        await expect(page.getByRole('listitem')).toHaveCount(0);
        const unnumbered = order(arrange, { prefix: uniq('Tanpa') });
        expect(unnumbered.number).toBeNull();

        arrange('queue.setting', { queue_enabled: 1 });
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number, renamed.number], { timeout: 12_000 });
    });
});
