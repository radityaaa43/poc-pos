import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { applyFilters, expectCard, rp } from '../../support/reports.js';

const PER_DAY = 'Nominal bulanan dibagi per hari';

test.describe('99-fixed-costs', () => {
    test('a new amount runs from the chosen month, and from the start month it replaces the row', { tag: ['@REQ-013-AC-13'] }, async ({ page, arrange }) => {
        const seed = arrange('fixed-costs.seed');
        await login(page, seed.email);
        await expect(page).toHaveURL(/\/dashboard/);
        const rows = page.locator('main').getByRole('listitem').filter({ hasText: 'Sewa' });
        const dialog = page.getByRole('dialog');
        const change = async (row, amount) => {
            await row.getByRole('button', { name: 'Ubah nominal' }).click();
            await dialog.getByLabel('Nominal baru per bulan').fill(String(amount));
            await dialog.getByLabel('Mulai bulan').fill(seed.current_month);
            await dialog.getByRole('button', { name: 'Simpan' }).click();
            await expect(dialog).toBeHidden();
        };
        const report = async (start, end, amount) => {
            await applyFilters(page, { start, end });
            await expectCard(page, 'Biaya tetap', rp(amount), PER_DAY);
        };

        await page.goto('/dashboard/fixed-costs');
        await change(rows, 1234000);
        await expect(page.getByText('Nominal biaya tetap berhasil diubah.')).toBeVisible();
        await expect(rows).toHaveCount(2);
        await expect(rows.filter({ hasText: rp(seed.amount) })).toContainText('Berakhir');
        await expect(rows.filter({ hasText: rp(1234000) })).toContainText('Aktif');

        // Last month keeps the old amount; this month has the new one.
        await page.goto('/dashboard/reports/profits');
        await report(seed.month_start, seed.month_end, seed.amount);
        await report(seed.current_start, seed.current_end, 1234000);

        // The new row starts this month, so changing it from this month replaces it.
        await page.goto('/dashboard/fixed-costs');
        await change(rows.filter({ hasText: rp(1234000) }), 2345000);
        await expect(rows).toHaveCount(3);
        const replaced = rows.filter({ hasText: rp(1234000) });
        await expect(replaced).toContainText('Dibatalkan');
        await expect(replaced).toContainText('Alasan: diganti');
        await expect(rows.filter({ hasText: rp(2345000) })).toContainText('Aktif');
        await expect(rows.filter({ hasText: 'Aktif' })).toHaveCount(1);

        await page.goto('/dashboard/reports/profits');
        await report(seed.current_start, seed.current_end, 2345000);
        await report(seed.month_start, seed.month_end, seed.amount);
    });
});
