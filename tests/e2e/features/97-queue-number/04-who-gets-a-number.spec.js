import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, finish, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

// One paid cash sale of `title` through the POS, then its page without any queue number.
async function sellWithoutNumber(page, title, orderType) {
    await openPos(page);
    await addToCart(page, title);
    await expect(total(page)).toHaveText(rupiah(10000));
    await page.getByRole('button', { name: orderType, exact: true }).click();
    await page.getByRole('button', { name: 'Uang pas' }).click();
    const invoice = await finish(page);
    // The page has rendered before its number is looked for.
    await expect(page.getByText('Lunas', { exact: true })).toBeVisible();
    await expect(page.getByText(title, { exact: true })).toBeVisible();
    await expect(page.getByText('Nomor antrean')).toHaveCount(0);

    return invoice;
}

test.describe('queue number: who gets one', () => {
    test.describe.configure({ timeout: 240_000 });

    // Every step starts and leaves the outlet with the queue never set up: other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    test('a delivery sale and a sale with nothing for the kitchen get no number', { tag: ['@REQ-012-AC-05'] }, async ({ asRole, arrange, uniq }) => {
        const cooked = uniq('Nasi');
        const packed = uniq('Kerupuk');
        arrange('kitchen.flag', { product_id: arrange('product', { title: cooked, stock: 10 }).product_id });
        arrange('product', { title: packed, stock: 10 });
        arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3 });
        arrange('pos.open-shift', { cash: 100000 });
        const before = arrange('queue.state', {});
        const page = await asRole(cashier);

        const delivery = await sellWithoutNumber(page, cooked, 'Diantar');
        const noKitchen = await sellWithoutNumber(page, packed, 'Di Tempat');

        for (const invoice of [delivery, noKitchen]) {
            expect(arrange('queue.state', { invoice }).sale).toMatchObject({ queue_number: null, queue_seq: null, payment_status: 'paid' });
        }
        expect(arrange('queue.state', {})).toMatchObject({ count: before.count + 2, last_seq: null, numbered: [] });
    });

    test('with the queue number off a kitchen sale gets no number', { tag: ['@REQ-012-AC-05'] }, async ({ asRole, arrange, uniq }) => {
        const title = uniq('Nasi');
        arrange('kitchen.flag', { product_id: arrange('product', { title, stock: 10 }).product_id });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);

        const invoice = await sellWithoutNumber(page, title, 'Di Tempat');

        expect(arrange('queue.state', { invoice })).toMatchObject({
            sale: { queue_number: null, queue_seq: null },
            last_seq: null,
            numbered: [],
        });
    });
});
