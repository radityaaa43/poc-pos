import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-010 AC-08 for a split part (#649): its receipt shows the cash due and Pembulatan.
test.describe('93-split-bill: part receipt rounding', () => {
    test.describe.configure({ timeout: 180_000 });

    // The suite shares one database: leave the outlet unrounded for the steps that expect no rounding.
    test.beforeEach(({ arrange }) => arrange('billsettings.reset', {}));
    test.afterEach(({ arrange }) => arrange('billsettings.reset', {}));

    test('a rounded cash part prints Total tunai and Pembulatan', { tag: ['@REQ-010-AC-08'] }, async ({ asRole, arrange, uniq }) => {
        arrange('billsettings.set', { cash_rounding_unit: '100' });
        const { table_id, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const product = arrange('product', { title: uniq('Nasi'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        arrange('dine.order', { token, product_id: product.product_id, qty: 2, accept: 1 }); // 20.000

        const page = await asRole(cashier);
        await page.goto(`/dashboard/dine/tables/${table_id}/bill`);
        await page.locator('#split-parts').fill('3');
        await page.getByTestId('create-split').click();

        // Part 1 is 6.666: 6.700 in cash at a 100 outlet.
        await page.getByTestId('pay-part-open-1').click();
        await page.locator('#cash-1').fill('6700');
        await page.getByTestId('pay-part-submit-1').click();

        const receipt = page.getByTestId('part-receipt');
        await expect(receipt).toContainText(/Total tunai\s+6\.700/);
        await expect(receipt).toContainText(/Pembulatan\s+\+34/);
    });
});
