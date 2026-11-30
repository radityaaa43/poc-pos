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

// The cells of one row, after its row header: bills, base, service, tax, returned base/service/tax, net base/service/tax.
const cells = (page, label) =>
    page
        .getByRole('row')
        .filter({ has: page.getByRole('rowheader', { name: label, exact: true }) })
        .getByRole('cell');

test.describe('tax report: month and outlet', () => {
    test('the owner sees the base, service charge and tax per kind, less the return', { tag: ['@REQ-010-AC-11', '@TC-4'] }, async ({ asRole, arrange }) => {
        const { month } = arrange('reports.tax');
        const page = await asRole(manager);

        await openReport(page, month);

        await expect(page.getByRole('heading', { name: 'Laporan Pajak' }).first()).toBeVisible();
        // Three paid sales: the PPN one, the before-release one and the PB1 one.
        await expect(cells(page, 'Total').nth(0)).toHaveText('3');

        const ppn = cells(page, 'PPN');
        await expect(ppn.nth(0)).toHaveText('1');
        await expect(ppn.nth(1)).toHaveText(rp(1000000));
        await expect(ppn.nth(3)).toHaveText(rp(110000));
        await expect(ppn.nth(6)).toHaveText(rp(10000));
        await expect(ppn.nth(7)).toHaveText(rp(899000));
        await expect(ppn.nth(9)).toHaveText(rp(100000));

        const pb1 = cells(page, 'PB1');
        await expect(pb1.nth(1)).toHaveText(rp(500000));
        await expect(pb1.nth(2)).toHaveText(rp(50000));
        await expect(pb1.nth(3)).toHaveText(rp(50000));
        // No returns on the PB1 row: net equals base/tax (guards that a base/discount rule never touches PB1).
        await expect(pb1.nth(7)).toHaveText(rp(500000));
        await expect(pb1.nth(9)).toHaveText(rp(50000));

        const total = cells(page, 'Total');
        await expect(total.nth(1)).toHaveText(rp(1700000));
        await expect(total.nth(2)).toHaveText(rp(50000));
        await expect(total.nth(3)).toHaveText(rp(182000));
        await expect(total.nth(6)).toHaveText(rp(10000));
        await expect(total.nth(7)).toHaveText(rp(1599000));
        await expect(total.nth(9)).toHaveText(rp(172000));
    });

    test('the PPN base is the stored amount the tax was computed on, and old sales get their own row', { tag: ['@BR-2'] }, async ({ asRole, arrange }) => {
        const { month } = arrange('reports.tax');
        const page = await asRole(manager);

        await openReport(page, month);

        // Stored 1.000.000, not grand_total - tax (1.050.000 - 110.000 = 940.000).
        await expect(cells(page, 'PPN').nth(1)).toHaveText(rp(1000000));
        const before = cells(page, 'Sebelum rilis (dasar dihitung ulang)');
        await expect(before.nth(0)).toHaveText('1');
        await expect(before.nth(1)).toHaveText(rp(200000));
        await expect(before.nth(3)).toHaveText(rp(22000));
    });

    test('only paid sales count and the month follows the sale date in WIB', { tag: ['@TC-3'] }, async ({ asRole, arrange }) => {
        const { month } = arrange('reports.tax');
        const page = await asRole(manager);

        await openReport(page, month);

        await expect(
            page.getByText('Hanya penjualan lunas, menurut tanggal penjualan (Asia/Jakarta, WIB); retur mengurangi bulan saat diselesaikan.'),
        ).toBeVisible();
        // The unpaid 9.990.000 sale of the same month stays out.
        await expect(cells(page, 'Total').nth(0)).toHaveText('3');
        await expect(cells(page, 'PPN').nth(0)).toHaveText('1');
    });

    test('warns that inclusive-PPN returns are not netted yet, and only when there are any', { tag: ['@BR-3'] }, async ({ asRole, arrange }) => {
        const { month } = arrange('reports.tax', { inclusive: '1' });
        const page = await asRole(manager);

        await openReport(page, month);

        const note = page.getByRole('note');
        await expect(note).toBeVisible();
        await expect(note).toHaveText(
            'Ada retur barang dengan harga termasuk PPN di periode ini: PPN-nya belum dikurangi dari laporan ini.',
        );
        // Above the totals table.
        const noteBox = await note.boundingBox();
        const tableBox = await page.getByRole('table').boundingBox();
        expect(noteBox.y).toBeLessThan(tableBox.y);

        // A period with no inclusive-PPN return shows no note.
        const { month: plainMonth } = arrange('reports.tax');
        await openReport(page, plainMonth);
        await expect(page.getByRole('note')).toHaveCount(0);
    });
});
