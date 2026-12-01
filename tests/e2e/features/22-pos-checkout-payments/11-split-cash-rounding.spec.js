import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, chooseCustomer, finish, openPos, rupiah, total } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

// The split panel and its tender rows ("Split Pembayaran" is the panel's title).
const splitPanel = (page) => page.getByText('Split Pembayaran', { exact: true }).locator('xpath=ancestor::div[contains(@class,"space-y-3")][1]');
const tenderRow = (page, index) => splitPanel(page).locator(':scope > div.space-y-2').nth(index);

// REQ-010 AC-09: in a split, each cash tender is rounded on its own amount; the tender amounts never move.
test.describe('POS checkout: split cash rounding', () => {
    test.describe.configure({ timeout: 300_000 });

    test.beforeEach(({ arrange }) => arrange('billsettings.reset', {}));
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    test('a split with two cash tenders rounds each on its own amount', { tag: ['@REQ-010-AC-09'] }, async ({ asRole, arrange, uniq }) => {
        arrange('billsettings.set', { cash_rounding_unit: '100' });
        const product = arrange('product', { title: uniq('split-rounding'), stock: 10, sell_price: '47250' });
        const customer = arrange('pos.customer', { name: uniq('Sari') });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);

        await openPos(page);
        await addToCart(page, product.title);
        await chooseCustomer(page, customer.name);
        await expect(total(page)).toHaveText(rupiah(47250));
        await page.getByRole('button', { name: 'Split Pembayaran (2 metode)' }).click();
        await expect(splitPanel(page)).toBeVisible();

        // 25.130 + 22.120 = 47.250: the amounts still add up to the sale.
        await tenderRow(page, 0).getByPlaceholder('Nominal').fill('25130');
        await tenderRow(page, 1).locator('select').first().selectOption('cash');
        await tenderRow(page, 1).getByPlaceholder('Nominal').fill('22120');
        await expect(splitPanel(page)).toContainText('Lengkap');

        await finish(page);

        // Each cash tender carries its own rounding on the receipt (25.130 -> -30, 22.120 -> -20).
        await expect(page.getByText(/Rp\s*25\.130\s*\(?[-−]Rp\s*30\)?/)).toBeVisible();
        await expect(page.getByText(/Rp\s*22\.120\s*\(?[-−]Rp\s*20\)?/)).toBeVisible();
    });
});
