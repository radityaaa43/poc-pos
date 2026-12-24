import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, cashInput, change, chooseCustomer, finish, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-010 AC-08: a cash sale at a rounding outlet asks the rounded due; a non-cash sale is never rounded.
test.describe('POS checkout: cash rounding', () => {
    test.describe.configure({ timeout: 240_000 });

    // The suite shares one database: leave the outlet unrounded for the steps that expect no rounding.
    test.beforeEach(({ arrange }) => arrange('billsettings.reset', {}));
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    test('a 500 outlet asks 47.500 for a 47.250 sale and prints Pembulatan', { tag: ['@REQ-010-AC-08'] }, async ({ asRole, arrange, uniq }) => {
        arrange('billsettings.set', { cash_rounding_unit: '500' });
        const product = arrange('product', { title: uniq('rounding'), stock: 10, sell_price: '47250' });
        const customer = arrange('pos.customer', { name: uniq('Rina') });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);

        await openPos(page);
        await addToCart(page, product.title);
        await chooseCustomer(page, customer.name);

        // The sale value is 47.250; the cash panel shows the rounding and the cash due.
        await expect(total(page)).toHaveText(rupiah(47250));
        await expect(page.getByText('Pembulatan', { exact: true }).locator('xpath=..')).toContainText('+Rp 250');
        await expect(page.getByText('Total tunai', { exact: true }).locator('xpath=..')).toContainText(rupiah(47500));

        // The exact total is short of the due; the due pays it.
        await cashInput(page).fill('47250');
        await expect(page.getByRole('button', { name: /^Kurang Rp/ })).toBeDisabled();
        await cashInput(page).fill('47500');
        await expect(change(page)).toHaveText(rupiah(0));
        await finish(page);

        // The receipt keeps the sale at 47.250 and shows the rounding apart.
        await expect(page.getByText('Total', { exact: true }).locator('xpath=..')).toContainText(rupiah(47250));
        await expect(page.getByText('Pembulatan', { exact: true }).locator('xpath=..')).toContainText('+Rp 250');
        await expect(page.getByText('Total tunai', { exact: true }).locator('xpath=..')).toContainText(rupiah(47500));
    });

    test('a bank-transfer sale is never rounded', { tag: ['@REQ-010-AC-08'] }, async ({ asRole, arrange, uniq }) => {
        arrange('billsettings.set', { cash_rounding_unit: '500' });
        const product = arrange('product', { title: uniq('rounding-transfer'), stock: 10, sell_price: '47250' });
        const customer = arrange('pos.customer', { name: uniq('Dewi') });
        const bank = arrange('pos.bank-account', { bank: uniq('BCA') });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);

        await openPos(page);
        await addToCart(page, product.title);
        await chooseCustomer(page, customer.name);
        await page.getByRole('button', { name: 'Transfer Bank' }).click();
        await page.getByRole('button', { name: new RegExp(bank.bank) }).click();
        await finish(page);

        await expect(page.getByText('Pembulatan', { exact: true })).toHaveCount(0);
        await expect(page.getByText('Total', { exact: true }).locator('xpath=..')).toContainText(rupiah(47250));
    });
});
