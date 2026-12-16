import { test, expect } from '../../support/fixtures.js';
import { role } from '../../support/inventory.js';
import { wasteRow } from '../../support/waste.js';

test.describe('82-stock-waste', () => {
    // The approval list speaks English too (AC-14): the same row reads Pending approval, Approve and Reject.
    test('the approve list is also in English', { tag: ['@REQ-011-AC-14'] }, async ({ setLocale, asRole, arrange, uniq }) => {
        const { bean_id } = arrange('inventory.recipe', { prefix: uniq('Wst'), beans: 1000 });
        const note = uniq('english');
        arrange('waste.seed', { product_id: bean_id, qty: 10, note_a: note });

        const page = await asRole(role('manager'));
        setLocale(role('manager'), 'en');
        await page.goto('/dashboard/stock-waste');

        const row = wasteRow(page, note);
        await expect(row.getByText('Pending approval', { exact: true })).toBeVisible();
        await row.locator('summary').click();
        await expect(row.getByRole('button', { name: 'Approve' })).toBeVisible();
        await expect(row.getByRole('button', { name: 'Reject' })).toBeVisible();
    });
});
