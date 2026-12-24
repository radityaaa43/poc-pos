import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const expect = baseExpect.configure({ timeout: 45_000 });

const manager = roles.find((role) => role.key === 'manager');

test.describe('51-suppliers', () => {
    test.describe.configure({ timeout: 240_000 }); // a loaded runner needs more than the default 30 s
    test.use({ actionTimeout: 45_000 });

    test('flash-toasts: saving a supplier and a refused delete both tell the user', async ({ asRole, arrange, uniq }) => {
        const name = uniq('Toko Toast');
        const page = await asRole(manager);
        await page.goto('/dashboard/suppliers');

        await page.getByRole('button', { name: 'Tambah Supplier' }).click();
        await page.getByRole('dialog').getByLabel('Nama').fill(name);
        await page.getByRole('dialog').getByRole('button', { name: 'Simpan' }).click();
        await expect(page.getByText('Supplier berhasil ditambahkan.')).toBeVisible();

        const { material_id } = arrange('purchasing.material', { purchased_by: 'outlet' });
        const { supplier } = arrange('purchasing.po', { material_id, receive: 1 });
        await page.reload();
        await page.locator('div.p-4').filter({ hasText: supplier }).getByRole('button').last().click();
        await page.getByRole('dialog').getByRole('button', { name: 'Hapus', exact: true }).click();
        await expect(page.getByText('Supplier memiliki hutang, tidak dapat dihapus.')).toBeVisible();
    });
});
