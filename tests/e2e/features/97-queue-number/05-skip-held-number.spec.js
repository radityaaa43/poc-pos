import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, finish, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

test.describe('queue number: held numbers', () => {
    test.describe.configure({ timeout: 240_000 });

    // Every step starts and leaves the outlet with the queue never set up: other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    test('a number an open order still holds is skipped', { tag: ['@REQ-012-AC-07'] }, async ({ asRole, arrange, uniq }) => {
        const title = uniq('Nasi');
        arrange('kitchen.flag', { product_id: arrange('product', { title, stock: 10 }).product_id });
        const format = { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3 };
        arrange('queue.setting', format);
        // Yesterday's A002 is still in the kitchen and today's counter stands at 1: 2 would be next.
        const held = arrange('queue.hold', { seq: 2, yesterday: 1 });
        expect(held.queue_number).toBe('A002');
        arrange('queue.setting', { ...format, last_seq: 1 });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);

        await openPos(page);
        await addToCart(page, title);
        await expect(total(page)).toHaveText(rupiah(10000));
        await page.getByRole('button', { name: 'Uang pas' }).click();
        const invoice = await finish(page);

        await expect(page.getByText('Nomor antrean', { exact: true }).locator('xpath=following-sibling::span')).toHaveText('A003');
        await expect(page.getByText('A002', { exact: true })).toHaveCount(0);
        const state = arrange('queue.state', {});
        expect(state.last_seq).toBe(3);
        expect(state.numbered).toMatchObject([
            { invoice: held.invoice, queue_number: 'A002', queue_seq: 2 },
            { invoice, queue_number: 'A003', queue_seq: 3 },
        ]);
    });
});
