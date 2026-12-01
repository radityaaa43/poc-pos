import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

const TITLE = 'Selisih kas sebelum dan sesudah pembulatan';

// The start date as the page writes it, from the arranged `Y-m-d`.
const longDate = (value) =>
    new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(value));

// #691 BR-1..BR-4: the shift list compares the counted cash difference 30 days before and since rounding was switched on.
test.describe('25-cashier-shifts: cash difference before and after rounding', () => {
    test.describe.configure({ timeout: 120_000 });

    test('a manager reads both periods from the switch-on date, and uncounted shifts change nothing', { tag: ['@691-BR-1', '@691-BR-2', '@691-BR-3', '@691-BR-4', '@BR-1', '@BR-2', '@BR-3', '@BR-4'] }, async ({ arrange, page }) => {
        const metric = arrange('roundingmetric.on', {});
        await signIn(page, metric.email);
        await page.goto('/dashboard/cashier-shifts');

        const section = page.getByRole('region', { name: TITLE });
        // BR-1: the 0 → 500 date ten days ago, not the later 100 → 500 save.
        await expect(section.getByText(`Pembulatan dimulai ${longDate(metric.started_on)}`)).toBeVisible();
        await expect(section.getByRole('columnheader')).toHaveText(['Sebelum', 'Sesudah']);
        const cells = (name) => section.getByRole('row', { name }).getByRole('cell');
        // BR-2: the 45-day-old shift and the force close without counted cash are in neither column.
        await expect(cells(/^Shift dihitung/)).toHaveText(['2', '2']);
        await expect(cells(/^Rata-rata selisih kas \(mutlak\)/)).toHaveText([/Rp\s*2\.000/, /Rp\s*250/]);
        await expect(cells(/^Shift dengan selisih/)).toHaveText(['2', '1']);
        await expect(section.getByText('Periode sesudah baru 11 hari.')).toBeVisible();
    });
});
