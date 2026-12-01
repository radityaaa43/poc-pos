import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, finish, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

test.describe('queue number: add-on order', () => {
    test.describe.configure({ timeout: 240_000 });

    // Every step starts and leaves the outlet with the queue never set up: other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    test('Tambah pesanan on an open order keeps its number and takes no new one', { tag: ['@REQ-012-AC-09'] }, async ({ asRole, arrange, uniq }) => {
        const title = uniq('Susulan');
        arrange('kitchen.flag', { product_id: arrange('product', { title, stock: 10 }).product_id });
        arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3 });
        const original = arrange('queue.hold', { seq: 5 }); // leaves the cashier's shift open
        expect(original.queue_number).toBe('A005');
        const page = await asRole(cashier);
        const number = page.getByText('Nomor antrean', { exact: true }).locator('xpath=following-sibling::span');

        await page.goto(`/dashboard/transactions/${original.invoice}/print`);
        await expect(number).toHaveText('A005');
        await page.getByRole('button', { name: 'Tambah pesanan' }).click();
        const banner = page.getByText(`Pesanan tambahan untuk ${original.invoice}`);
        await expect(banner).toBeVisible({ timeout: 45_000 });
        await page.waitForLoadState('networkidle');
        await addToCart(page, title);
        await expect(total(page)).toHaveText(rupiah(10000));
        await expect(banner).toBeVisible();
        await page.getByRole('button', { name: 'Uang pas' }).click();
        const invoice = await finish(page);

        await expect(page.getByText(`Tambahan untuk ${original.invoice}`)).toBeVisible();
        await expect(number).toHaveText('A005');
        const state = arrange('queue.state', {});
        expect(state.last_seq).toBe(5);
        expect(state.numbered).toMatchObject([
            { invoice: original.invoice, queue_number: 'A005', queue_seq: 5, parent_invoice: null },
            { invoice, queue_number: 'A005', queue_seq: null, parent_invoice: original.invoice },
        ]);
    });
});
