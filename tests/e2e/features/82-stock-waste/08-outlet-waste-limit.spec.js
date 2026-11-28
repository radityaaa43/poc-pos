import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');

test.describe('82-stock-waste', () => {
    // The owner sets the outlet's approval limit in the outlet settings (AC-12); the seed leaves the default.
    test('the owner edits the outlet waste approval limit', { tag: ['@REQ-011-AC-12'] }, async ({ asRole }) => {
        const page = await asRole(superAdmin);
        await page.goto('/dashboard/settings/outlets');
        // The row of the outlet itself (the page's outlet filter above it also names E2E).
        const row = page.getByRole('heading', { name: 'Outlet E2E', exact: true })
            .locator('xpath=ancestor::div[contains(@class,"border-b")]');
        await row.getByRole('button').first().click();

        const limit = page.getByLabel('Batas persetujuan waste (Rp)');
        await expect(limit).toHaveValue('100000');
        await limit.fill('150000');
        await page.getByRole('button', { name: 'Simpan Perubahan' }).click();
        await expect(page.getByRole('button', { name: 'Simpan Perubahan' })).toHaveCount(0);

        await row.getByRole('button').first().click();
        await expect(page.getByLabel('Batas persetujuan waste (Rp)')).toHaveValue('150000');
    });
});
