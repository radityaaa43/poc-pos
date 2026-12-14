import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

test.describe('101-menu-sold-out-report', () => {
    test('QR orders rejected as sold out are compared before and after the first mark', { tag: ['@BR-3'] }, async ({ page, arrange }) => {
        const data = arrange('soldoutmetric.setup');
        await signIn(page, data.rejected.email);
        await page.goto('/dashboard/reports/menu-sold-out');

        const block = page.getByTestId('sold-out-rejections');
        await expect(block.getByText(`Mulai menandai ${data.started_on}`, { exact: true })).toBeVisible();
        await expect(block.getByRole('columnheader')).toHaveText(['Sebelum', 'Sesudah']);
        const row = block.getByRole('row').filter({ has: page.getByRole('rowheader', { name: 'Pesanan QR ditolak karena habis', exact: true }) });
        // Before: "Stok habis" and "HABIS"; "meja penuh" does not count. After: "menu habis ya".
        await expect(row.getByRole('cell')).toHaveText(['2', '1']);
    });
});
