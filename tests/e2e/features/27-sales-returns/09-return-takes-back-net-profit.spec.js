import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const expect = baseExpect.configure({ timeout: 45_000 });

const byKey = (key) => roles.find((role) => role.key === key);

// The profit cell of the invoice's row on the profit report.
const profitCell = async (page, invoice) => {
    await page.goto(`/dashboard/reports/profits?invoice=${encodeURIComponent(invoice)}`);

    return page.getByRole('row', { name: new RegExp(invoice) }).getByRole('cell').last();
};

test.describe('27-sales-returns: profit', () => {
    test.describe.configure({ timeout: 180_000 });
    test.use({ actionTimeout: 30_000 });

    // The owner's open shift would lock the outlet switcher for later steps.
    test.afterEach(({ arrange }) => {
        arrange('reports.no-open-shift');
    });

    test('a return takes back the net profit, not the gross margin', { tag: ['@BR-1', '@BR-2'] }, async ({ asRole, arrange, uniq }) => {
        arrange('open-shift', { cashier: 'superadmin@e2e.test', cash: 0 });
        // 2 x 10.000 with a 2.000 manual discount: the sale recorded 20.000 - 2.000 - 10.000 cost = 8.000.
        const sale = arrange('posops.sale', {
            cashier: 'superadmin@e2e.test', qty: 2, left: 8, discount: 2000, customer: uniq('Budi'), title: uniq('Kopi'),
        });
        const owner = await asRole(byKey('super-admin'));

        await expect(await profitCell(owner, sale.invoice)).toHaveText(/Rp\s*8\.000/);

        // Full return, restocked: the 8.000 the sale made comes back, so the sale's profit reads 0.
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

        // A second sale returned without restock keeps its cost: 5.000 profit - 10.000 revenue = -5.000.
        const unstocked = arrange('posops.sale', {
            cashier: 'superadmin@e2e.test', qty: 1, left: 9, customer: uniq('Sari'), title: uniq('Soto'),
        });
        await owner.goto(`/dashboard/transactions/history?invoice=${unstocked.invoice}`);
        await owner.getByRole('link', { name: 'Retur', exact: true }).click();
        await owner.getByRole('spinbutton').fill('1');
        await owner.getByPlaceholder('Alasan retur').fill('Sudah dimasak');
        await owner.getByRole('checkbox').uncheck();
        await owner.getByRole('button', { name: 'Buat Draft' }).click();
        await owner.getByRole('button', { name: 'Selesaikan Retur' }).click();
        await expect(owner.getByText('Completed', { exact: true })).toBeVisible({ timeout: 30_000 });

        await expect(await profitCell(owner, unstocked.invoice)).toHaveText(/-Rp\s*5\.000/);
    });
});
