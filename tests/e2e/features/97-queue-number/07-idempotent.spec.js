import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

test.describe('queue number: one per sale', () => {
    test.describe.configure({ timeout: 240_000 });

    // Every step starts and leaves the outlet with the queue never set up: other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    test('a double-clicked checkout makes one sale with one number, which stays when the sale is reopened or reloaded', { tag: ['@REQ-012-AC-08'] }, async ({ asRole, arrange, uniq }) => {
        const title = uniq('Nasi');
        arrange('kitchen.flag', { product_id: arrange('product', { title, stock: 10 }).product_id });
        arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3, last_seq: 0 });
        arrange('pos.open-shift', { cash: 100000 });
        const before = arrange('queue.state', {});
        const page = await asRole(cashier);
        const number = page.getByText('Nomor antrean', { exact: true }).locator('xpath=following-sibling::span');

        await openPos(page);
        await addToCart(page, title);
        await expect(total(page)).toHaveText(rupiah(10000));
        await page.getByRole('button', { name: 'Uang pas' }).click();
        await page.getByRole('button', { name: 'Selesaikan Transaksi' }).dblclick();
        await page.waitForURL(/\/dashboard\/transactions\/TRX-[A-Z0-9]+\/print$/);
        const receipt = page.url();
        await expect(number).toHaveText('A001');

        await openPos(page);
        await page.goto(receipt);
        await expect(number).toHaveText('A001');
        await page.reload();
        await expect(number).toHaveText('A001');

        const state = arrange('queue.state', {});
        expect(state).toMatchObject({ count: before.count + 1, last_seq: 1 });
        expect(state.numbered).toMatchObject([{ queue_number: 'A001', queue_seq: 1 }]);
        expect(receipt).toContain(state.numbered[0].invoice);
    });
});
