import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-009 AC-22: the move button, its modal and its success message read in English too.
test.describe('94-move-and-pay-together', () => {
    test('the move button and modal read in English', { tag: ['@REQ-009-AC-22'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const source = arrange('dine.table', { area: uniq('Area'), name: uniq('Sumber') });
        const target = arrange('dine.table', { area: uniq('Area'), name: uniq('Tujuan') });
        const product = arrange('product', { title: uniq('Nasi'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        arrange('dine.order', { token: source.token, product_id: product.product_id, qty: 1, accept: 1 });

        const page = await asRole(cashier);
        // Only the browser's language: changing the shared user's saved language would affect other steps.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto('/dashboard/dine-orders');

        const card = page.getByTestId('dine-order-card').filter({ hasText: source.table_name }).first();
        await card.getByRole('button', { name: 'Move table' }).click();
        const modal = page.getByRole('dialog');
        await expect(modal).toBeVisible();
        await expect(modal.getByRole('heading', { name: 'Move order to another table' })).toBeVisible();
        await expect(modal.getByText('This order and its add-ons move together.')).toBeVisible();

        await page.getByTestId(`move-target-${target.table_id}`).click();
        await expect(page.getByTestId('move-confirm')).toHaveText('Move');
        await page.getByTestId('move-confirm').click();
        await expect(page.getByText(`Order moved to ${target.table_name}.`)).toBeVisible();
    });
});
