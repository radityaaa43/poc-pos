import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const expect = baseExpect.configure({ timeout: 45_000 });

const manager = roles.find((role) => role.key === 'manager');

test.describe('55-payables', () => {
    test.describe.configure({ timeout: 240_000 }); // a loaded runner needs more than the default 30 s
    test.use({ actionTimeout: 45_000 });

    test('manager-cannot-pay: a manager reads a supplier debt but has no payment action', async ({ asRole, arrange, uniq }) => {
        const { material_id } = arrange('purchasing.material', { title: uniq('Merica'), purchased_by: 'outlet' });
        const order = arrange('purchasing.po', { material_id, qty: 2, receive: 2 });
        const page = await asRole(manager);

        await page.goto(`/dashboard/payables/${order.payable_id}`);

        // The debt shows, still owed in full, but there is nothing to pay it with.
        await expect(page.getByText('Sisa', { exact: true }).locator('xpath=following-sibling::p[1]')).toHaveText(/Rp\s*500\.000/);
        await expect(page.getByText('Riwayat Pembayaran')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Tambah Pembayaran' })).toHaveCount(0);
    });
});
