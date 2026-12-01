import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

// #691 BR-1: without rounding, or without a recorded switch-on, only one sentence shows and no figures.
test.describe('25-cashier-shifts: rounding metric without figures', () => {
    test.describe.configure({ timeout: 120_000 });

    for (const [state, sentence] of [
        ['off', 'Pembulatan tunai tidak aktif di outlet ini.'],
        ['unknown', 'Tanggal mulai pembulatan tidak diketahui.'],
    ]) {
        test(`an outlet with state ${state} shows only its sentence`, { tag: ['@691-BR-1', '@BR-1'] }, async ({ arrange, page }) => {
            const metric = arrange('roundingmetric.on', { state });
            await signIn(page, metric.email);
            await page.goto('/dashboard/cashier-shifts');

            await expect(page.getByText(sentence)).toBeVisible();
            await expect(page.getByText('Selisih kas sebelum dan sesudah pembulatan')).toHaveCount(0);
            await expect(page.getByText('Shift dihitung')).toHaveCount(0);
        });
    }
});
