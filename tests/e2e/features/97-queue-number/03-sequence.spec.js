import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, finish, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-012 J2: counter and takeaway orders that need the kitchen are numbered in sequence.
test.describe('queue number at checkout', () => {
    test.describe.configure({ timeout: 240_000 });

    // Every step starts and leaves the outlet with the queue never set up: other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    test('dine-in and takeaway sales get A001, A002 and A003, shown on the sale page and in the history, where the number finds its sale', { tag: ['@REQ-012-AC-04', '@REQ-012-AC-06'] }, async ({ asRole, arrange, uniq }) => {
        const title = uniq('Nasi');
        arrange('kitchen.flag', { product_id: arrange('product', { title, stock: 10 }).product_id });
        arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3, last_seq: 0 });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);

        const sales = [];
        for (const [orderType, number] of [['Di Tempat', 'A001'], ['Bawa Pulang', 'A002'], ['Di Tempat', 'A003']]) {
            await openPos(page);
            await addToCart(page, title);
            await expect(total(page)).toHaveText(rupiah(10000));
            await page.getByRole('button', { name: orderType, exact: true }).click();
            await page.getByRole('button', { name: 'Uang pas' }).click();
            sales.push({ invoice: await finish(page), number });
            await expect(page.getByText('Nomor antrean', { exact: true }).locator('xpath=following-sibling::span')).toHaveText(number);
        }
        expect(arrange('queue.state', {}).last_seq).toBe(3);

        // Each sale is looked up by its invoice: other steps seed sales dated years ahead for this cashier,
        // so today's sales can be off the first page of the newest-first list.
        const rows = page.getByRole('row').filter({ hasText: 'TRX-' });
        for (const { invoice, number } of sales) {
            await page.goto(`/dashboard/transactions/history?invoice=${invoice}`);
            await expect(rows.filter({ hasText: invoice })).toContainText(`Nomor antrean ${number}`);
        }

        await page.goto('/dashboard/transactions/history');
        await page.getByRole('button', { name: 'Filter', exact: true }).click();
        const search = page.getByPlaceholder('TRX-...');
        await search.fill('A002');
        await page.locator('form').filter({ has: search }).getByRole('button', { name: 'Cari', exact: true }).click();
        await page.waitForURL(/invoice=A002/);
        // A retried run leaves its own A002 sale in the database, so more than one row may match.
        await expect(rows.filter({ hasText: sales[1].invoice })).toContainText('Nomor antrean A002');
        await expect(rows.filter({ hasNotText: 'Nomor antrean A002' })).toHaveCount(0);
    });
});
