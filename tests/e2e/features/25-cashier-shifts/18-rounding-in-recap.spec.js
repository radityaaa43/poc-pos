import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, cashInput, chooseCustomer, finish, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-010 AC-12: the shift recap shows the rounding and expected cash includes the cash actually handed over.
test.describe('25-cashier-shifts: rounding in the recap', () => {
    test.describe.configure({ timeout: 240_000 });

    test.beforeEach(({ arrange }) => arrange('billsettings.reset', {}));
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    test('the shift page shows the rounding, expected cash includes it, and the closed snapshot keeps it', { tag: ['@REQ-010-AC-12'] }, async ({ asRole, arrange, uniq }) => {
        arrange('billsettings.set', { cash_rounding_unit: '500' });
        const { shift_id } = arrange('pos.open-shift', { cash: 100000 });
        const product = arrange('product', { title: uniq('recap-rounding'), stock: 10, sell_price: '47250' });
        const customer = arrange('pos.customer', { name: uniq('Budi') });
        const page = await asRole(cashier);

        // One 47.250 cash sale that asks 47.500: +250 of rounding in the drawer.
        await openPos(page);
        await addToCart(page, product.title);
        await chooseCustomer(page, customer.name);
        await expect(total(page)).toHaveText(rupiah(47250));
        await cashInput(page).fill('47500');
        await finish(page);

        await page.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(page.getByText('Pembulatan tunai').first()).toBeVisible();
        await expect(page.getByText(/\+Rp\s*250/).first()).toBeVisible();
        await expect(page.getByText(/Rp\s*47\.250/).first()).toBeVisible();
        // Opening 100.000 + sale 47.250 + rounding 250 = 147.500.
        await expect(page.getByText('Expected Cash', { exact: true }).last().locator('xpath=following-sibling::span')).toHaveText(/Rp\s*147\.500/);

        // Closing keeps the stored snapshot the page (and the Z report) read.
        await page.getByRole('spinbutton').fill('147500');
        await page.getByRole('button', { name: 'Finalisasi Closing' }).click();
        await expect(page.getByText('Shift Closed', { exact: true })).toBeVisible();
        await expect(page.getByText('Pembulatan tunai').first()).toBeVisible();
        await expect(page.getByText('Expected Cash', { exact: true }).last().locator('xpath=following-sibling::span')).toHaveText(/Rp\s*147\.500/);
    });
});
