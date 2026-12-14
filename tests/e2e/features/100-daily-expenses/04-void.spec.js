import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

test.describe('100-daily-expenses', () => {
    test('a voided expense shows who and why, leaves Total bulan and cannot be voided again', { tag: ['@REQ-013-AC-04'] }, async ({ page, arrange }) => {
        const data = arrange('expenses.setup');
        const record = arrange('expenses.record', { email: data.email, amount: '150000' });
        await signIn(page, data.email);
        await page.goto('/dashboard/expenses');

        const total = page.locator('dl', { hasText: 'Total bulan' }).locator('dd');
        await expect(total).toHaveText(/^Rp\s?150\.000$/);
        const row = page.getByRole('listitem').filter({ hasText: record.note });
        await row.getByRole('button', { name: 'Batalkan', exact: true }).click();

        // Without a reason nothing can be saved.
        const dialog = page.getByRole('dialog');
        await expect(dialog.getByText('Batalkan biaya harian', { exact: true })).toBeVisible();
        const save = dialog.getByRole('button', { name: 'Simpan', exact: true });
        await expect(save).toBeDisabled();
        await dialog.getByLabel('Alasan').fill('Salah input');
        await save.click();

        await expect(page.getByText('Biaya harian dibatalkan.').first()).toBeVisible();
        await expect(row.getByText('Dibatalkan', { exact: true })).toBeVisible();
        await expect(row).toContainText(`oleh ${record.name}: Salah input`);
        await expect(row.getByRole('button', { name: 'Batalkan', exact: true })).toHaveCount(0);
        await expect(total).toHaveText(/^Rp\s?0$/);
    });
});
