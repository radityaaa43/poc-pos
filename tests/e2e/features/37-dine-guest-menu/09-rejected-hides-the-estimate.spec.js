import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// REQ-010 AC-05 / TC-4 failure path: a rejected order hides the estimate, not just the banner.
test.describe('37-dine-guest-menu', () => {
    test('a rejected order hides the estimate instead of leaving it under Ditolak', { tag: ['@REQ-010-AC-05', '@TC-4'] }, async ({ asRole, page: guest, arrange, uniq }) => {
        const { table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const { product_id } = arrange('product', { title: uniq('Paket'), stock: 5, sell_price: 111000, tax_rate: 11, tax_type: 'inclusive' });
        const { access_token } = arrange('dine.order', { token, product_id, qty: 1 });

        await guest.goto(`/dine-order/${access_token}`);
        await expect(guest.getByText(/Perkiraan/)).toBeVisible();

        const staff = await asRole(manager);
        await staff.goto('/dashboard/dine-orders');
        const card = staff.locator('div.rounded-2xl', { hasText: table_name });
        await card.getByRole('button', { name: 'Tolak' }).click();
        await staff.getByRole('dialog').getByRole('button', { name: 'Tolak Pesanan', exact: true }).click();

        await guest.reload();
        await expect(guest.getByTestId('dine-status')).toHaveText('Ditolak');
        await expect(guest.getByText(/Perkiraan/)).toHaveCount(0);
        await expect(guest.getByText('Service charge')).toHaveCount(0);
        await expect(guest.getByText(/Termasuk PPN/)).toHaveCount(0);
    });
});
