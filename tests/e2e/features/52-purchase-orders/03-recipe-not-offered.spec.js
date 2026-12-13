import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const expect = baseExpect.configure({ timeout: 45_000 });

test.describe('52-purchase-orders', () => {
    test.describe.configure({ timeout: 240_000 }); // a loaded runner needs more than the default 30 s
    test.use({ actionTimeout: 45_000 });

    test('recipe-not-offered: a material is offered on Buat PO, the recipe made from it is not', async ({ asRole, arrange, uniq }) => {
        const title = uniq('Kopi');
        const { recipe_title: recipe } = arrange('purchasing.material', { title, purchased_by: 'outlet', recipe: 1 });
        const page = await asRole(roles.find((role) => role.key === 'manager'));

        await page.goto('/dashboard/purchase-orders/create');
        const search = page.getByPlaceholder('Cari produk untuk ditambahkan...');

        // The material's name also matches the recipe "Resep <material>": only the material is offered.
        await search.fill(title);
        await expect(page.getByRole('button', { name: new RegExp(title) })).toHaveCount(1);
        await expect(page.getByRole('button', { name: new RegExp(recipe) })).toHaveCount(0);

        // The recipe's own name finds nothing at all.
        await search.fill(recipe);
        await expect(page.getByRole('button', { name: new RegExp(recipe) })).toHaveCount(0);
    });
});
