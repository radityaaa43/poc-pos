import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const expect = baseExpect.configure({ timeout: 45_000 });

const byKey = (key) => roles.find((role) => role.key === key);

// The value cell of a "Preview Dampak" row.
const preview = (page, label) => page.getByText(label, { exact: true }).locator('xpath=following-sibling::span');

// The profit cell of the invoice's row on the profit report.
const profitCell = async (page, invoice) => {
    await page.goto(`/dashboard/reports/profits?invoice=${encodeURIComponent(invoice)}`);

    return page.getByRole('row', { name: new RegExp(invoice) }).getByRole('cell').last();
};

test.describe('92-inclusive-ppn-return', () => {
    test.describe.configure({ timeout: 180_000 });
    test.use({ actionTimeout: 30_000 });

    // The super-admin's open shift would lock the outlet switcher for later steps.
    test.afterEach(({ arrange }) => {
        arrange('reports.no-open-shift');
    });

    // BR-1: 2 x 55.500 inclusive at 11 % (111.000 with 11.000 PPN inside). One unit comes back for its price,
    // 55.500, never that plus PPN again.
    test('returning a tax-inclusive item refunds its price, not more', { tag: ['@BR-1', '@TC-5', '@TC-6'] }, async ({ asRole, arrange, uniq }) => {
        const { shift_id } = arrange('open-shift', { cashier: 'manager@e2e.test', cash: 0 });
        const sale = arrange('posops.sale', {
            cashier: 'manager@e2e.test', qty: 2, left: 8, unit_price: 55500, inclusive: 11,
            customer: uniq('Budi'), title: uniq('Kopi'),
        });
        const manager = await asRole(byKey('manager'));

        await manager.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        await manager.getByRole('link', { name: 'Retur', exact: true }).click();
        await expect(manager.getByText(`Invoice ${sale.invoice}`)).toBeVisible();

        await manager.getByRole('spinbutton').fill('1');
        await manager.getByPlaceholder('Alasan retur').fill('Kemasan rusak');

        await expect(preview(manager, 'Refund')).toHaveText(/Rp\s*55\.500/);
        await expect(preview(manager, 'Nominal retur')).toHaveText(/Rp\s*55\.500/);

        await manager.getByRole('button', { name: 'Buat Draft' }).click();
        await manager.getByRole('button', { name: 'Selesaikan Retur' }).click();
        await expect(manager.getByText('Completed', { exact: true })).toBeVisible({ timeout: 30_000 });

        // The shift counted the price it paid, not a PPN on top of it.
        await manager.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(manager.getByText('Refund Tunai', { exact: true }).locator('xpath=../..')).toContainText(/Rp\s*55\.500/);
    });

    // BR-5: the sale recorded 111.000 - 11.000 included PPN - 10.000 cost = 90.000; a full restocked return
    // gives the PPN back too, so the sale's profit reads 0.
    test('a full return of an inclusive sale leaves no profit', { tag: ['@BR-5', '@TC-8'] }, async ({ asRole, arrange, uniq }) => {
        arrange('open-shift', { cashier: 'superadmin@e2e.test', cash: 0 });
        const sale = arrange('posops.sale', {
            cashier: 'superadmin@e2e.test', qty: 2, left: 8, unit_price: 55500, inclusive: 11,
            customer: uniq('Sari'), title: uniq('Soto'),
        });
        const owner = await asRole(byKey('super-admin'));

        await expect(await profitCell(owner, sale.invoice)).toHaveText(/Rp\s*90\.000/);

        await owner.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        await owner.getByRole('link', { name: 'Retur', exact: true }).click();
        await expect(owner.getByText(`Invoice ${sale.invoice}`)).toBeVisible();
        await owner.getByRole('spinbutton').fill('2');
        await owner.getByPlaceholder('Alasan retur').fill('Kemasan rusak');
        await expect(owner.getByRole('checkbox')).toBeChecked();
        await owner.getByRole('button', { name: 'Buat Draft' }).click();
        await owner.getByRole('button', { name: 'Selesaikan Retur' }).click();
        await expect(owner.getByText('Completed', { exact: true })).toBeVisible({ timeout: 30_000 });

        await expect(await profitCell(owner, sale.invoice)).toHaveText(/Rp\s*0/);
    });
});
