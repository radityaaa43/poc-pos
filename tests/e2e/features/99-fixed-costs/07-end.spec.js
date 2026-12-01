import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { applyFilters, expectCard, rp } from '../../support/reports.js';

const PER_DAY = 'Nominal bulanan dibagi per hari';

test.describe('99-fixed-costs', () => {
    test('an ended cost shows Berakhir and stops after its end month', { tag: ['@REQ-013-AC-14'] }, async ({ page, arrange }) => {
        const seed = arrange('fixed-costs.seed');
        await login(page, seed.email);
        await expect(page).toHaveURL(/\/dashboard/);
        await page.goto('/dashboard/fixed-costs');
        const row = page.locator('main').getByRole('listitem').filter({ hasText: 'Sewa' });

        await row.getByRole('button', { name: 'Akhiri' }).click();
        const dialog = page.getByRole('dialog');
        const until = dialog.getByLabel('Sampai bulan');
        // A past month cannot be picked.
        await expect(until).toHaveAttribute('min', seed.current_month);
        await until.fill(seed.current_month);
        await dialog.getByRole('button', { name: 'Simpan' }).click();

        await expect(page.getByText('Biaya tetap berhasil diakhiri.')).toBeVisible();
        await expect(dialog).toBeHidden();
        await expect(row).toContainText('Berakhir');
        await expect(row.getByRole('button')).toHaveCount(0);

        await page.goto('/dashboard/reports/profits');
        await applyFilters(page, { start: seed.current_start, end: seed.current_end });
        await expectCard(page, 'Biaya tetap', rp(seed.amount), PER_DAY);
        await applyFilters(page, { start: seed.next_start, end: seed.next_end });
        await expectCard(page, 'Biaya tetap', rp(0), PER_DAY);
    });
});
