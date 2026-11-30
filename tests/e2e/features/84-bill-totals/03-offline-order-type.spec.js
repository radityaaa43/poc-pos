import { test, expect } from '../../support/fixtures.js';
import { rupiah, total } from '../../support/pos.js';
import { openBill, orderType, resetBillRules } from './bill.js';

test.describe('bill totals: offline order type', () => {
    test.describe.configure({ timeout: 240_000 });
    resetBillRules();

    // REQ-010 BR-3: offline the total is recomputed from the cached outlet settings and the last bill_basis.
    test('offline at an outlet with a service charge, the order type still changes and the total follows it', { tag: ['@BR-3', '@TC-10'] }, async ({ arrange, asRole, uniq }) => {
        const page = await openBill({ arrange, asRole, uniq }, { service_charge_rate: 5 });
        await expect(total(page)).toHaveText(rupiah(21000));

        await page.context().setOffline(true);
        const takeaway = page.getByRole('button', { name: 'Bawa Pulang', exact: true });
        await expect(takeaway).toBeEnabled();
        await orderType(page, 'Bawa Pulang');
        await expect(total(page)).toHaveText(rupiah(20000));
        await expect(page.getByText('Service charge', { exact: true })).toBeHidden();

        await orderType(page, 'Di Tempat');
        await expect(total(page)).toHaveText(rupiah(21000));

        await page.context().setOffline(false);
        await expect(takeaway).toBeEnabled();
    });
});
