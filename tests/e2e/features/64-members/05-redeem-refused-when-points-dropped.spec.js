import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addProduct, cartTotal, openPos, pickCustomer, roleOf, rupiah } from '../../support/crm.js';

// BR-2's wording exactly, with the balance left under the checkout's lock.
const refused = 'Poin pelanggan tidak cukup lagi (tersisa 10). Ulangi tanpa penukaran poin atau dengan poin lebih sedikit.';

test.describe('members: a redemption refused when the balance dropped', () => {
    test('the cashier sees the exact message, and nothing is recorded', { tag: ['@BR-1', '@BR-2', '@TC-1', '@TC-3', '@TC-5', '@BR-5'] }, async ({ asRole, arrange, uniq }) => {
        const [title, name] = [uniq('race-produk'), uniq('Member')];
        arrange('crm.pos-ready');
        arrange('crm.product', { title, price: 30000 });
        const { customer_id } = arrange('crm.customer', { name, member: 1, points: 50 });

        const cashier = await asRole(roleOf(roles, 'cashier'));
        await openPos(cashier);
        await pickCustomer(cashier, name);
        await addProduct(cashier, title);

        // 30 points at Rp 100 each take Rp 3.000 off, so the cashier sees Rp 27.000 before confirming.
        await cashier.getByPlaceholder('Maks 50 poin').fill('30');
        await expect(cartTotal(cashier)).toHaveText(rupiah(27000));

        // Another sale spends 40 of the 50 before this till submits, so the previewed 30 is no longer covered.
        arrange('crm.points-spend', { customer_id, points: 40 });

        await cashier.getByRole('button', { name: 'Uang pas' }).click();
        await cashier.getByRole('button', { name: 'Selesaikan Transaksi' }).click();

        // BR-2: the server's wording word for word; the total and the cart the cashier already saw stay.
        await expect(cashier.getByText(refused)).toBeVisible();
        await expect(cartTotal(cashier)).toHaveText(rupiah(27000));

        // Nothing was written by this till: the balance stays 10, no sale here, and the other sale's redeem is the one row.
        expect(arrange('crm.points-state', { customer_id })).toEqual({ points: 10, sales: 0, redeems: 1 });
    });
});
