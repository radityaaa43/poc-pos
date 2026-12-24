import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const expect = baseExpect.configure({ timeout: 45_000 });

const manager = roles.find((role) => role.key === 'manager');

// One supplier on the page: the card holding its name.
const card = (page, name) => page.locator('div.p-4').filter({ hasText: name });

test.describe('51-suppliers', () => {
    test.describe.configure({ timeout: 240_000 }); // a loaded runner needs more than the default 30 s
    test.use({ actionTimeout: 45_000 });

    test('manage-suppliers: create, edit and delete a supplier', async ({ asRole, uniq }) => {
        const name = uniq('Toko Kopi');
        const page = await asRole(manager);
        await page.goto('/dashboard/suppliers');

        await page.getByRole('button', { name: 'Tambah Supplier' }).click();
        const form = page.getByRole('dialog');
        await form.getByLabel('Nama').fill(name);
        await form.getByLabel('Telepon').fill('08123456789');
        await form.getByLabel('Email').fill('toko@e2e.test');
        await form.getByLabel('Alamat').fill('Jl. Kopi 1');
        await form.getByRole('button', { name: 'Simpan' }).click();
        await expect(form).toHaveCount(0);

        await expect(card(page, name)).toContainText('08123456789 • toko@e2e.test');
        await expect(card(page, name)).toContainText('Jl. Kopi 1');

        // Edit: the pencil opens the supplier in the dialog.
        await card(page, name).getByRole('button').first().click();
        await expect(form.getByLabel('Nama')).toHaveValue(name);
        await form.getByLabel('Telepon').fill('0211234567');
        await form.getByRole('button', { name: 'Simpan' }).click();
        await expect(form).toHaveCount(0);

        await expect(card(page, name)).toContainText('0211234567 • toko@e2e.test');

        // Delete: a supplier without payables goes away after the confirmation.
        await card(page, name).getByRole('button').last().click();
        await page.getByRole('dialog').getByRole('button', { name: 'Hapus', exact: true }).click();

        await expect(card(page, name)).toHaveCount(0);
    });

    test('manage-suppliers: a supplier with a payable cannot be deleted', async ({ asRole, arrange }) => {
        const { material_id } = arrange('purchasing.material', { purchased_by: 'outlet' });
        const { supplier } = arrange('purchasing.po', { material_id, receive: 1 });
        const page = await asRole(manager);
        await page.goto('/dashboard/suppliers');

        const deleted = page.waitForResponse((response) => response.request().method() === 'DELETE');
        await card(page, supplier).getByRole('button').last().click();
        await page.getByRole('dialog').getByRole('button', { name: 'Hapus', exact: true }).click();
        await deleted;

        // Still listed after the server answered (its message is checked in 03-flash-toasts).
        await page.reload();
        await expect(card(page, supplier)).toBeVisible();
    });

    test('manage-suppliers: an email without @ is refused by the form', async ({ asRole, uniq }) => {
        const name = uniq('Toko Salah');
        const page = await asRole(manager);
        await page.goto('/dashboard/suppliers');

        await page.getByRole('button', { name: 'Tambah Supplier' }).click();
        const form = page.getByRole('dialog');
        await form.getByLabel('Nama').fill(name);
        await form.getByLabel('Email').fill('bukan-email');
        await form.getByRole('button', { name: 'Simpan' }).click();

        expect(await form.getByLabel('Email').evaluate((input) => input.validity.typeMismatch)).toBe(true);
        await expect(card(page, name)).toHaveCount(0);
    });
});
