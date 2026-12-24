import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

async function openDraft(page, arrange, uniq, options) {
    const arranged = arrange('opname-template.draft', { email: `${uniq('tpl')}@e2e.test`, ...options });
    await signIn(page, arranged.email);
    await page.goto(`/dashboard/stock-opnames/${arranged.opname_id}`);

    return arranged;
}

test.describe('45-stock-opname: counting sheet access', () => {
    test('without the create permission the buttons are hidden and the server answers 403', { tag: ['@REQ-016-AC-15'] }, async ({ page, arrange, uniq }) => {
        const arranged = await openDraft(page, arrange, uniq, { access: 'view' });

        await expect(page.getByText('Draft', { exact: true })).toBeVisible();
        await expect(page.getByRole('region', { name: 'Hitung lewat Excel' })).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Unduh template' })).toHaveCount(0);
        await expect(page.getByLabel('Unggah hasil hitung')).toHaveCount(0);

        const refused = await page.request.get(`/dashboard/stock-opnames/${arranged.opname_id}/template`, { maxRedirects: 0 });
        expect(refused.status()).toBe(403);
    });

    test('a finalized session hides both buttons and refuses the download', { tag: ['@REQ-016-AC-14'] }, async ({ page, arrange, uniq }) => {
        const arranged = await openDraft(page, arrange, uniq, { state: 'finalized' });

        await expect(page.getByText('Difinalisasi', { exact: true })).toBeVisible();
        await expect(page.getByRole('region', { name: 'Hitung lewat Excel' })).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Unduh template' })).toHaveCount(0);

        // No file comes back: the server sends the user back to the session instead.
        const refused = await page.request.get(`/dashboard/stock-opnames/${arranged.opname_id}/template`, { maxRedirects: 0 });
        expect(refused.status()).toBe(302);
        expect(refused.headers()['content-type'] ?? '').not.toContain('spreadsheet');
    });
});
