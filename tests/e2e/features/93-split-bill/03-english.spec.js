import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-009 AC-22: the table bill page, its equal-split preview and the split labels read in English too.
test.describe('93-split-bill', () => {
    test('the table bill page and the split labels read in English', { tag: ['@REQ-009-AC-22'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const { table_id, table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const product = arrange('product', { title: uniq('Bakso'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        arrange('dine.order', { token, product_id: product.product_id, qty: 1, accept: 1 });

        const page = await asRole(cashier);
        // Only the browser's language: changing the shared user's saved language would affect other steps.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto(`/dashboard/dine/tables/${table_id}/bill`);

        await expect(page.getByRole('heading', { name: `Table bill · Table ${table_name}` })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Unpaid bills' })).toBeVisible();
        await expect(page.getByRole('columnheader', { name: 'Amount owed' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Pay in full' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Split evenly' })).toBeVisible();
        await expect(page.getByText('Number of parts')).toBeVisible();
        await expect(page.getByText('Split preview', { exact: true })).toBeVisible();
        await expect(page.getByText('Part 1', { exact: true })).toBeVisible();
        await expect(page.getByText('Part 2', { exact: true })).toBeVisible();

        await page.getByTestId('create-split').click();
        await expect(page.getByRole('heading', { name: 'Split · 2 Parts' })).toBeVisible();
        await expect(page.getByTestId('cancel-split')).toHaveText('Cancel split');
        const part = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Split · 2 Parts' }) }).getByRole('listitem').first();
        await expect(part).toContainText('Part 1');
        await expect(part).toContainText('Unpaid');
    });
});
