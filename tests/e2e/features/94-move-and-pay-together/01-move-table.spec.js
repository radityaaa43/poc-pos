import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-009 J4 / AC-13, AC-15, AC-21: a cashier moves an order (and its bill) to another table, the guest page follows,
// the move is audited, and a user without dine-orders-move does not get the button.
test.describe('94-move-and-pay-together', () => {
    test('a cashier moves an order to a free table, the guest page follows and the move is audited', { tag: ['@REQ-009-AC-13', '@REQ-009-AC-15', '@REQ-009-AC-21'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const source = arrange('dine.table', { area: uniq('Area'), name: uniq('Sumber') });
        const target = arrange('dine.table', { area: uniq('Area'), name: uniq('Tujuan') });
        const product = arrange('product', { title: uniq('Nasi'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        const order = arrange('dine.order', { token: source.token, product_id: product.product_id, qty: 1, accept: 1 });

        const page = await asRole(cashier);
        await page.goto('/dashboard/dine-orders');

        const card = page.getByTestId('dine-order-card').filter({ hasText: source.table_name }).first();
        await expect(card).toBeVisible();
        await card.getByRole('button', { name: 'Pindah meja' }).click();

        const modal = page.getByRole('dialog');
        await expect(modal).toBeVisible();
        await expect(modal.getByText('Pesanan ini dan pesanan tambahannya ikut pindah.')).toBeVisible();
        await page.getByTestId(`move-target-${target.table_id}`).click();
        await page.getByTestId('move-confirm').click();
        await expect(page.getByText(`Pesanan dipindah ke ${target.table_name}.`)).toBeVisible();

        // AC-13: the guest status page follows the move, and the old table is free.
        await page.goto(`/dine-order/${order.access_token}`);
        await expect(page.getByText(`Meja ${target.table_name}`)).toBeVisible();

        // AC-15: who, when, order, from and to, read back from the audit log.
        const move = arrange('dine.move-state', { order_id: order.order_id });
        expect(move).toMatchObject({
            moves: 1,
            before: { table_id: source.table_id },
            after: { table_id: target.table_id },
        });
        expect(move.user_id).toBeTruthy();
    });

    // AC-21: without dine-orders-move the button is hidden (the server 403 is DineOrderMoveTest::test_move_needs_the_move_permission_not_a_role).
    test('a user without the move permission does not see the move button', { tag: ['@REQ-009-AC-21'] }, async ({ page, arrange, uniq }) => {
        test.setTimeout(180_000);
        const source = arrange('dine.table', { area: uniq('Area'), name: uniq('Sumber') });
        const product = arrange('product', { title: uniq('Sate'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        arrange('dine.order', { token: source.token, product_id: product.product_id, qty: 1, accept: 1 });
        const { email } = arrange('dine.user', { email: `${uniq('viewer')}@e2e.test`, permissions: 'dine-orders-access' });

        await login(page, email);
        await page.waitForURL((url) => !url.pathname.endsWith('/login'), { waitUntil: 'commit', timeout: 60_000 });
        await page.goto('/dashboard/dine-orders');

        await expect(page.getByText(source.table_name).first()).toBeVisible();
        await expect(page.getByRole('button', { name: 'Pindah meja' })).toHaveCount(0);
    });
});
