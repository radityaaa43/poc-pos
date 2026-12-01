import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('87-payment-fees: save a rate', () => {
    test('a saved rate shows its example, and a later one keeps the earlier in the history', { tag: ['@REQ-013-AC-18'] }, async ({ asRole, arrange }) => {
        const outlet = arrange('paymentfees.outlet');
        const page = await asRole(superAdmin);
        await page.goto('/dashboard/payment-fees');
        await expect(page.getByRole('main').getByRole('heading', { name: 'Biaya pembayaran' })).toBeVisible();
        await expect(page.getByRole('main')).toContainText('Tarif yang berlaku hari ini juga dipakai untuk pembayaran hari ini yang sudah masuk');
        await page.getByRole('main').getByLabel('Outlet', { exact: true }).selectOption(String(outlet.id));
        await expect(page).toHaveURL(new RegExp(`outlet_id=${outlet.id}`));

        const qris = page.getByRole('region', { name: 'QRIS' });
        await expect(qris.getByTestId('current-rate')).toHaveText('Belum diatur');
        await qris.getByLabel('Persen').fill('0,7');
        await qris.getByLabel('Biaya tetap per pembayaran (Rp)').fill('0');
        await expect(qris.getByLabel('Berlaku mulai')).toHaveValue(outlet.today);
        await expect(qris.getByText(/→ biaya/)).toHaveText(/^Rp\s100\.000 → biaya Rp\s700$/);
        await qris.getByRole('button', { name: 'Simpan' }).click();

        await expect(page.getByText('Tarif biaya pembayaran disimpan.')).toBeVisible();
        await expect(qris.getByTestId('current-rate')).toHaveText(/^0,7 % \+ Rp\s0$/);
        // The header row and the saved rate.
        await expect(qris.getByRole('row')).toHaveCount(2);

        await qris.getByLabel('Persen').fill('1,5');
        await qris.getByLabel('Biaya tetap per pembayaran (Rp)').fill('500');
        await qris.getByLabel('Berlaku mulai').fill(outlet.tomorrow);
        await qris.getByRole('button', { name: 'Simpan' }).click();

        // Newest first; the earlier row is unchanged and still the one in force today.
        await expect(qris.getByRole('row')).toHaveCount(3);
        await expect(qris.getByRole('row').nth(1)).toContainText(/1,5 % \+ Rp\s500/);
        await expect(qris.getByRole('row').nth(2)).toContainText(/0,7 % \+ Rp\s0/);
        await expect(qris.getByTestId('current-rate')).toHaveText(/^0,7 % \+ Rp\s0$/);
        await expect(page.getByRole('region', { name: 'Tunai' }).getByTestId('current-rate')).toHaveText('Belum diatur');
    });

    test('the page, its menu entry and its example read in English', { tag: ['@REQ-013-AC-32'] }, async ({ asRole, arrange }) => {
        const outlet = arrange('paymentfees.outlet');
        const page = await asRole(superAdmin);
        // Only the browser's language, so the shared account keeps its own.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto(`/dashboard/payment-fees?outlet_id=${outlet.id}`);

        await expect(page.getByRole('main').getByRole('heading', { name: 'Payment fees' })).toBeVisible();
        await expect(page.getByRole('main')).toContainText("A rate effective today also applies to today's earlier payments.");
        await expect(page.locator('nav.dashboard-scrollbar').getByRole('link', { name: 'Payment fees', exact: true })).toBeVisible();
        const qris = page.getByRole('region', { name: 'QRIS' });
        await expect(qris.getByTestId('current-rate')).toHaveText('Not set');
        await qris.getByLabel('Percent').fill('0.7');
        await qris.getByLabel('Fixed fee per payment (Rp)').fill('0');
        await expect(qris.getByLabel('Effective from')).toHaveValue(outlet.today);
        await expect(qris.getByText(/→ fee/)).toHaveText(/^Rp\s100\.000 → fee Rp\s700$/);
        await expect(qris.getByRole('button', { name: 'Save' })).toBeVisible();
        await expect(page.getByRole('region', { name: 'Bank transfer' })).toBeVisible();
        await expect(page.getByRole('region', { name: 'Cash' })).toBeVisible();
    });
});
