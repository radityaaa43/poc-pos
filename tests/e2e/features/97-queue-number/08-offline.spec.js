import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { fillCart, readQueue } from '../../support/offline-pos.js';
import { addToCart, finish, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

test.describe('queue number: offline sale', () => {
    test.describe.configure({ timeout: 240_000 });

    // Every step starts and leaves the outlet with the queue never set up: other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    test('a sale made offline syncs without a number, while the online sale before it keeps its own', { tag: ['@REQ-012-AC-11'] }, async ({ asRole, arrange, uniq }) => {
        const title = uniq('Nasi');
        const customer = uniq('Budi');
        arrange('kitchen.flag', { product_id: arrange('product', { title, stock: 10 }).product_id });
        arrange('offline.customer', { name: customer });
        arrange('offline.clear-cart');
        arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3, last_seq: 0 });
        arrange('open-shift', { cash: 100000 });
        const page = await asRole(cashier);
        const number = page.getByText('Nomor antrean', { exact: true }).locator('xpath=following-sibling::span');

        await openPos(page);
        await addToCart(page, title);
        await expect(total(page)).toHaveText(rupiah(10000));
        await page.getByRole('button', { name: 'Uang pas' }).click();
        const online = await finish(page);
        await expect(number).toHaveText('A001');

        await fillCart(page, { title, customer });
        await page.context().setOffline(true);
        await page.getByRole('button', { name: 'Selesaikan Transaksi' }).click();
        await expect.poll(() => readQueue(page)).toHaveLength(1);
        const [queued] = await readQueue(page);
        expect(queued.data).toMatchObject({ order_type: 'in_store' });
        await page.context().setOffline(false);
        await expect(page.getByText('1 transaksi offline tersinkronisasi. Page akan dimuat ulang.')).toBeVisible();
        await expect.poll(() => readQueue(page)).toHaveLength(0);

        const { invoice } = arrange('offline.sync-state', { uuid: queued.client_uuid });
        const state = arrange('queue.state', { invoice });
        expect(state.sale).toMatchObject({ queue_number: null, queue_seq: null, payment_status: 'paid' });
        expect(state.last_seq).toBe(1);
        expect(state.numbered).toMatchObject([{ invoice: online, queue_number: 'A001' }]);

        await page.goto(`/dashboard/transactions/${invoice}/print`);
        await expect(page.getByText('Lunas', { exact: true })).toBeVisible();
        await expect(page.getByText(title, { exact: true })).toBeVisible();
        await expect(page.getByText('Nomor antrean')).toHaveCount(0);
        await page.goto(`/dashboard/transactions/${online}/print`);
        await expect(number).toHaveText('A001');
    });

    test('offline, the kitchen notice says a dine-in order has no queue number, and a delivery order gets only the kitchen sentence', { tag: ['@REQ-012-AC-11'] }, async ({ asRole, arrange, uniq }) => {
        const title = uniq('Nasi');
        const customer = uniq('Budi');
        const KITCHEN = 'Dapur belum menerima pesanan ini. Sampaikan langsung ke dapur.';
        const NO_NUMBER = 'Pesanan ini tidak memiliki nomor antrean.';
        arrange('kitchen.flag', { product_id: arrange('product', { title, stock: 10 }).product_id });
        arrange('offline.customer', { name: customer });
        arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3 });
        arrange('open-shift', { cash: 100000 });
        const page = await asRole(cashier);
        const notice = page.getByRole('alert').filter({ hasText: KITCHEN });

        for (const [orderType, unnumbered] of [['Di Tempat', true], ['Diantar', false]]) {
            arrange('offline.clear-cart');
            await fillCart(page, { title, customer }); // loads the POS afresh, so no earlier notice is left
            await page.getByRole('button', { name: orderType, exact: true }).click();
            await page.context().setOffline(true);
            await page.getByRole('button', { name: 'Selesaikan Transaksi' }).click();

            await expect(notice).toContainText(KITCHEN);
            if (unnumbered) await expect(notice).toContainText(NO_NUMBER);
            else await expect(notice).not.toContainText(NO_NUMBER);

            await page.context().setOffline(false);
            await expect.poll(() => readQueue(page)).toHaveLength(0);
        }
    });
});
