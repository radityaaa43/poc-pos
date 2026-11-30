import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { card } from '../../support/reports.js';

const manager = roles.find((role) => role.key === 'manager');

// Applies the period filter and waits for the Inertia reload it triggers.
async function openReport(page, start, end) {
    await page.goto('/dashboard/reports/double-ppn');
    await page.getByLabel('Tanggal Mulai').fill(start);
    await page.getByLabel('Tanggal Akhir').fill(end);
    const reload = page.waitForResponse(
        (response) => response.request().method() === 'GET' && response.url().includes('/reports/double-ppn'),
    );
    await page.getByRole('button', { name: 'Terapkan' }).click();
    await reload;
    await page.waitForLoadState('networkidle');
}

test.describe('double PPN report: list and totals (BR-1, BR-2, BR-5)', () => {
    test('lists the sales charged twice with their overcharge, per month, and the totals', { tag: ['@BR-1', '@BR-2', '@BR-5'] }, async ({ asRole, arrange }) => {
        const data = arrange('doublePpn.report');
        const page = await asRole(manager);

        await openReport(page, data.start, data.end);

        await expect(page.getByRole('heading', { name: 'Laporan PPN Ganda' }).first()).toBeVisible();
        // BR-5: the detection limit is stated in one line.
        await expect(page.getByTestId('double-ppn-limit')).toHaveText(
            "Dihitung dengan pengaturan pajak produk saat ini; baris 'Perlu dicek' tidak punya jumlah pasti.",
        );

        // Two confirmed sales, 33,000 overcharged, one needing a check.
        await expect(card(page, 'Penjualan terdampak')).toContainText('2');
        await expect(card(page, 'Total kelebihan tagihan')).toContainText(/Rp\s33\.000/);
        await expect(card(page, 'Perlu dicek')).toContainText('1');

        // A confirmed row: 122,000 charged, 111,000 should have been, 11,000 over.
        const salesTable = page.getByRole('table', { name: 'Penjualan terdampak' });
        const cells = salesTable.getByRole('row').filter({ hasText: data.invoice_a }).getByRole('cell');
        // BR-2: the customer shows when the sale has one.
        await expect(cells.nth(2)).toHaveText(data.customer_a);
        await expect(cells.nth(3)).toHaveText(/Rp\s122\.000/);
        await expect(cells.nth(4)).toHaveText(/Rp\s111\.000/);
        await expect(cells.nth(5)).toHaveText(/Rp\s11\.000/);

        // The first month's summary row: one sale, 11,000 over.
        const summaryTable = page.getByRole('table', { name: 'Per outlet dan bulan' });
        await expect(
            summaryTable.getByRole('row').filter({ hasText: data.month_a }),
        ).toContainText(/Rp\s11\.000/);

        // A needs-checking row: badge, charged amount kept, no exact should-have-been/overcharge.
        const checkRow = salesTable.getByRole('row').filter({ hasText: data.invoice_changed });
        const checkCells = checkRow.getByRole('cell');
        await expect(checkRow).toContainText('Perlu dicek');
        // BR-2: a sale without a customer shows "-".
        await expect(checkCells.nth(2)).toHaveText('-');
        await expect(checkCells.nth(4)).toHaveText('-');
        await expect(checkCells.nth(5)).toHaveText('-');

        // Not listed: an exclusive-only sale, the fixed-code sale and the other outlet's sale.
        await expect(page.getByText(data.invoice_exclusive)).toHaveCount(0);
        await expect(page.getByText(data.invoice_fixed)).toHaveCount(0);
        await expect(page.getByText(data.invoice_other)).toHaveCount(0);
    });
});
