import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { applyFilters, expectCard, rp } from '../../support/reports.js';

const PER_DAY = 'Nominal bulanan dibagi per hari';

test.describe('99-fixed-costs', () => {
    test('a cost that started last month is cancelled with a reason; an older one offers no Batalkan', { tag: ['@REQ-013-AC-15'] }, async ({ page, arrange }) => {
        const seed = arrange('fixed-costs.seed', { older: 1 });
        await login(page, seed.email);
        await expect(page).toHaveURL(/\/dashboard/);
        await page.goto('/dashboard/fixed-costs');
        const rows = page.locator('main').getByRole('listitem');
        const backdated = rows.filter({ hasText: 'Sewa' });
        const older = rows.filter({ hasText: 'Listrik' });

        await expect(older.getByRole('button', { name: 'Akhiri' })).toBeVisible();
        await expect(older.getByRole('button', { name: 'Batalkan' })).toHaveCount(0);

        await backdated.getByRole('button', { name: 'Batalkan' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Alasan pembatalan').fill('salah ketik');
        await dialog.getByRole('button', { name: 'Simpan' }).click();

        await expect(page.getByText('Biaya tetap berhasil dibatalkan.')).toBeVisible();
        await expect(dialog).toBeHidden();
        await expect(backdated).toContainText('Dibatalkan');
        await expect(backdated).toContainText('Alasan: salah ketik');
        await expect(backdated.getByRole('button')).toHaveCount(0);

        // Only the older cost is left in last month's report.
        await page.goto('/dashboard/reports/profits');
        await applyFilters(page, { start: seed.month_start, end: seed.month_end });
        await expectCard(page, 'Biaya tetap', rp(275000), PER_DAY);
    });
});
