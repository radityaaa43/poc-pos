import { test, expect } from '../../support/fixtures.js';
import { roles, PASSWORD } from '../../support/roles.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('82-stock-waste', () => {
    // The owner sets the outlet's approval limit in the outlet settings (AC-12); the seed leaves the default.
    test('the owner edits the outlet waste approval limit', { tag: ['@REQ-011-AC-12'] }, async ({ asRole, arrange }) => {
        // The shared database: an earlier step of this folder leaves the limit at 0, so start from the default.
        arrange('waste.limit', { value: 100000 });
        const page = await asRole(superAdmin);
        await page.goto('/dashboard/settings/outlets');
        // The row of the outlet itself (the page's outlet filter above it also names E2E).
        const row = page.locator('div.border-b', { has: page.getByRole('heading', { name: 'Outlet E2E', exact: true }) });
        await row.getByRole('button').first().click();

        const limit = page.getByLabel('Batas persetujuan waste (Rp)');
        await expect(limit).toHaveValue('100000');
        // Capture what the form really sends, so a UI that drops the field fails with a clear message.
        let sent = null;
        page.on('request', (request) => {
            if (request.method() === 'PUT' && request.url().includes('/settings/outlets/')) {
                sent = request.postDataJSON();
            }
        });
        await limit.fill('150000');
        await page.getByRole('button', { name: 'Simpan Perubahan' }).click();
        // Saving outlet settings is a step-up action: the first attempt only asks for the password again.
        await expect(page).toHaveURL(/confirm-password/);
        await page.getByPlaceholder('Masukkan password Anda').fill(PASSWORD);
        await page.getByRole('button', { name: 'Lanjutkan' }).click();
        await expect(page).toHaveURL(/settings\/outlets$/);
        // The confirmed session saves it on the second attempt. The flash, not the closed form, proves the save: a step-up redirect closes it too.
        await row.getByRole('button').first().click();
        await page.getByLabel('Batas persetujuan waste (Rp)').fill('150000');
        await page.getByRole('button', { name: 'Simpan Perubahan' }).click();
        await expect(page.getByText('Outlet berhasil diperbarui.')).toBeVisible();

        expect(sent?.waste_approval_limit, 'the form payload carries the field').toBe('150000');
        // Persistence is read back from the app, not by re-opening the form: the list re-renders after save.
        expect(arrange('waste.limit-value', {}).limit).toBe(150000);
        // The change is audited with both values (AC-12).
        const audit = arrange('waste.limit-audit', {});
        expect(audit.event, 'the limit change is audited').toBe('outlet.waste_limit_updated');
        expect([audit.before, audit.after]).toEqual([100000, 150000]);

        // Leave the shared outlet at the default for the steps that follow.
        arrange('waste.limit', { value: 100000 });
    });
});
