import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { closeBoard, numbers, openBoard, order, polled } from '../../support/ready-screen.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

// REQ-012 AC-22 (within 10 seconds) and AC-29 (every screen agrees; of two Serahkan taps only the first counts).
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('a Siap tap reaches the screen within 10 seconds', { tag: ['@REQ-012-AC-22'] }, async ({ page, asRole, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Cepat') });
        arrange('kitchen.set-item', { invoice: sale.invoice, status: 'preparing' });
        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number]);
        const kitchen = await asRole(cashier);
        await kitchen.goto('/dashboard/kitchen');

        await kitchen.locator('article', { hasText: sale.invoice }).getByRole('button', { name: 'Siap', exact: true }).click();

        await expect(numbers(page, 'Siap diambil')).toHaveText([sale.number], { timeout: 10_000 });
    });

    test('two screens agree, and two Serahkan taps are recorded once', { tag: ['@REQ-012-AC-29'] }, async ({ page, browser, asRole, arrange, uniq }) => {
        const tokens = openBoard(arrange, 2);
        const sale = order(arrange, { prefix: uniq('Dua') });
        const other = order(arrange, { prefix: uniq('Lain') });
        arrange('kitchen.set-item', { invoice: sale.invoice, status: 'ready' });
        const context = await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' });
        const screens = [page, await context.newPage()];
        for (const [index, screen] of screens.entries()) {
            await screen.goto(`/layar/${tokens[index]}`);
            await expect(numbers(screen, 'Siap diambil')).toHaveText([sale.number]);
            await expect(numbers(screen, 'Sedang dibuat')).toHaveText([other.number]);
        }

        const first = await asRole(manager);
        const second = await asRole(cashier);
        let polling = false;
        // Keep the second kitchen screen stale: its 5 s poll would otherwise redraw the item before the tap.
        await second.route('**/dashboard/kitchen', (route) => (route.request().headers()['x-inertia-partial-data'] && !polling ? route.abort() : route.continue()));
        const handOver = (kitchen) => kitchen.locator('article', { hasText: sale.invoice }).getByRole('button', { name: 'Serahkan', exact: true });
        await first.goto('/dashboard/kitchen');
        await second.goto('/dashboard/kitchen');
        await expect(handOver(second)).toBeVisible();
        await handOver(first).click();
        await expect(first.locator('article', { hasText: sale.invoice })).toHaveCount(0);
        polling = true;
        await handOver(second).click();
        await expect(second.getByText('Sudah diproses oleh E2E Manager')).toBeVisible();

        for (const screen of screens) {
            await expect(numbers(screen, 'Siap diambil')).toHaveCount(0, { timeout: 12_000 });
            await expect(numbers(screen, 'Sedang dibuat')).toHaveText([other.number]);
        }
        await context.close();
    });
});
