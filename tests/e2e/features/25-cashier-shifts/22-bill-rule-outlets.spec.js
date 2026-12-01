import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

// #691 BR-5, BR-6: how many of the user's active outlets use a service charge or PB1, only for an outlet editor.
test.describe('25-cashier-shifts: outlets with bill rules', () => {
    test.describe.configure({ timeout: 120_000 });

    test('an outlet editor sees how many active outlets have a service charge or PB1', { tag: ['@691-BR-5', '@691-BR-6', '@BR-5', '@BR-6'] }, async ({ arrange, page }) => {
        const owner = arrange('roundingmetric.rules', {});
        await signIn(page, owner.email);
        await page.goto('/dashboard/cashier-shifts');

        // Of three attached outlets the inactive PB1 one is not counted.
        await expect(page.getByText('Outlet dengan service charge atau PB1 aktif: 1 dari 2')).toBeVisible();
    });

    test('a manager who cannot edit outlets does not see the line', { tag: ['@691-BR-5', '@691-BR-6', '@BR-5', '@BR-6'] }, async ({ arrange, page }) => {
        const metric = arrange('roundingmetric.on', {});
        await signIn(page, metric.email);
        await page.goto('/dashboard/cashier-shifts');

        await expect(page.getByRole('region', { name: 'Selisih kas sebelum dan sesudah pembulatan' })).toBeVisible();
        await expect(page.getByText('Outlet dengan service charge atau PB1 aktif')).toHaveCount(0);
    });
});
