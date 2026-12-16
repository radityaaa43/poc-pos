import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { openPos, rupiah } from '../../support/pos.js';
import { openTables, tableButton } from '../../support/table-order.js';

const cashier = roles.find((role) => role.key === 'cashier');

// REQ-008 AC-12, AC-17 through REQ-009 AC-02 (#728): a table order sent from the POS keeps the chosen options and the
// note as a QR order does: on the bill, in the kitchen, and the option's recipe leaves stock.
test.describe('83-dine-table-orders', () => {
    test('a table order keeps its options and note on the bill and in the kitchen, and takes the option recipe from stock', { tag: ['@REQ-008-AC-12', '@REQ-008-AC-17'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const title = uniq('Kopi');
        const note = uniq('es sedikit');
        const { milk_id: milk } = arrange('modifier-menu', { title, needs_prep: 1 });
        const { table_name } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        arrange('paylater.setting', { enabled: 1 });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);

        await openPos(page);
        const panel = page.getByRole('dialog', { name: title });
        await page.getByRole('button', { name: new RegExp(`^${title}`) }).click();
        await panel.getByLabel(/^Large/).check();
        await panel.getByLabel(/^Less/).check();
        await panel.getByRole('textbox').fill(note);
        await panel.getByRole('button', { name: /^Tambah$/ }).click();
        await expect(panel).toBeHidden();

        const dialog = await openTables(page);
        await tableButton(dialog, table_name).click();
        await dialog.getByRole('radio', { name: 'Bayar Belakangan' }).check();
        await dialog.getByRole('button', { name: 'Kirim pesanan' }).click();
        await expect(page.getByText(`Pesanan terkirim ke ${table_name}`)).toBeVisible();

        // The bill carries the menu and the Large surcharge; Large takes 2 of the 10 milk.
        await page.getByTestId('open-bills').getByRole('button', { name: /Belum Lunas/ }).click();
        await expect(page.getByTestId('open-bills').getByRole('listitem').filter({ hasText: table_name })).toContainText(rupiah(25000));
        expect(arrange('modifier-stock', { product: milk }).stock).toBe(8);

        await page.goto('/dashboard/kitchen');
        const card = page.locator('article', { hasText: table_name });
        await expect(card).toContainText(`1 × ${title}`);
        await expect(card.getByText('+ Large')).toBeVisible();
        // The free option shows too, with no price.
        await expect(card.getByText('+ Less')).toBeVisible();
        await expect(card.getByText(note)).toBeVisible();
    });
});
