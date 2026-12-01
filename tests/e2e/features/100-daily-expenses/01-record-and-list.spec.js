import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

test.describe('100-daily-expenses', () => {
    test('a recorded expense shows in the month list and in Total bulan, for the own outlet only', { tag: ['@REQ-013-AC-01', '@REQ-013-AC-06'] }, async ({ page, arrange, uniq }) => {
        const data = arrange('expenses.setup');
        await signIn(page, data.email);
        await page.goto('/dashboard/expenses');

        const form = page.locator('form', { has: page.getByRole('button', { name: 'Catat biaya', exact: true }) });
        const total = page.locator('dl', { hasText: 'Total bulan' }).locator('dd');
        const record = async (amount, category, note) => {
            await form.getByLabel('Jumlah (Rp)').fill(amount);
            await form.getByLabel('Kategori').selectOption({ label: category });
            await form.getByLabel('Catatan (opsional)').fill(note);
            await form.getByRole('button', { name: 'Catat biaya', exact: true }).click();
        };

        // Only the user's own outlet can be picked, and the other outlet's record is not listed or counted.
        await expect(page.locator('#outlet_id option')).toHaveText([data.outlet]);
        await expect(page.getByText(data.other_note)).toHaveCount(0);
        await expect(total).toHaveText(/^Rp\s?0$/);
        await expect(page.getByText('Belum ada biaya harian bulan ini.')).toBeVisible();

        await expect(page.getByText('Biaya ini tidak mengubah kas laci kasir.')).toBeVisible();
        await expect(form.getByLabel('Tanggal')).toHaveValue(data.today);
        await expect(form.getByLabel('Tanggal')).toHaveAttribute('min', data.min_date);
        await expect(form.getByLabel('Tanggal')).toHaveAttribute('max', data.today);

        const gas = uniq('gas');
        await record('150000', 'Gas dan bahan bakar', gas);

        await expect(page.getByText('Biaya harian dicatat.').first()).toBeVisible();
        const row = page.getByRole('listitem').filter({ hasText: gas });
        await expect(row).toContainText('Gas dan bahan bakar');
        await expect(row).toContainText(/Rp\s?150\.000/);
        await expect(row.getByText('Tercatat', { exact: true })).toBeVisible();
        await expect(total).toHaveText(/^Rp\s?150\.000$/);

        const second = uniq('gas');
        await record('50000', 'Gas dan bahan bakar', second);

        await expect(page.getByRole('listitem').filter({ hasText: second })).toContainText(/Rp\s?50\.000/);
        await expect(total).toHaveText(/^Rp\s?200\.000$/);

        // The filter narrows the list; Total bulan still counts the whole month.
        await page.locator('#category').selectOption({ label: 'Listrik dan air' });

        await expect(page.getByText('Belum ada biaya harian bulan ini.')).toBeVisible();
        await expect(page.getByRole('listitem').filter({ hasText: gas })).toHaveCount(0);
        await expect(total).toHaveText(/^Rp\s?200\.000$/);
    });
});
