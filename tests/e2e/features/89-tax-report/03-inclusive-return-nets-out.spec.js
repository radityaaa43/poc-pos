import { test, expect } from '../../support/fixtures.js';
import { rp } from '../../support/reports.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// One outlet-month per step, arranged by the scenario, so a rerun on the shared database cannot add up.
async function openReport(page, month) {
    await page.goto('/dashboard/reports/tax');
    await page.getByLabel('Bulan').fill(month);
    await page.getByRole('button', { name: 'Terapkan' }).click();
}

// The cells of one row: bills, base, service, tax, returned base/service/tax, net base/service/tax.
const cells = (page, label) =>
    page
        .getByRole('row')
        .filter({ has: page.getByRole('rowheader', { name: label, exact: true }) })
        .getByRole('cell');

// #613/REQ-010: a return recorded after #611 carries the PPN it gives back (tax_included_refunded), so the tax report
// nets it out and no longer warns; only an older inclusive return (no such column) still warns and stays un-netted.
test.describe('tax report: an inclusive return nets out', () => {
    test('a return recorded with the included PPN nets to 0 and shows no warning', { tag: ['@BR-1', '@TC-1'] }, async ({ asRole, arrange }) => {
        const { month } = arrange('reports.tax', { inclusive: 'netted' });
        const page = await asRole(manager);

        await openReport(page, month);

        // The netted pair (an inclusive sale + its full return) cancels: the PPN row's net base and net tax stay where
        // they are without it (base return only): net base 899.000, net tax 100.000.
        await expect(cells(page, 'PPN').nth(7)).toHaveText(rp(899000));
        await expect(cells(page, 'PPN').nth(9)).toHaveText(rp(100000));
        await expect(page.getByRole('note')).toHaveCount(0);
    });

    test('an older inclusive return still warns and its PPN is not deducted', { tag: ['@BR-2', '@TC-2'] }, async ({ asRole, arrange }) => {
        const { month } = arrange('reports.tax', { inclusive: '1' });
        const page = await asRole(manager);

        await openReport(page, month);

        await expect(page.getByRole('note')).toHaveText(
            'Ada retur barang dengan harga termasuk PPN di periode ini: PPN-nya belum dikurangi dari laporan ini.',
        );
        // The 11.000 included PPN is still in the net: net tax 110.000 + 11.000 (netted it would read 100.000).
        await expect(cells(page, 'PPN').nth(9)).toHaveText(rp(111000));
    });
});
