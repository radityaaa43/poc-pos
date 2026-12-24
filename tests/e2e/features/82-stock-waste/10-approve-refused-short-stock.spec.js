import { test, expect } from '../../support/fixtures.js';
import { role } from '../../support/inventory.js';
import { wasteRow } from '../../support/waste.js';

test.describe('82-stock-waste', () => {
    // An approval whose stock ran out is refused, naming the item and what is left, and the record stays pending (AC-03).
    test('approving after the stock ran out is refused and names the item', { tag: ['@REQ-011-AC-03'] }, async ({ asRole, arrange, uniq }) => {
        const page = await asRole(role('manager'));
        const { bean, bean_id } = arrange('inventory.recipe', { prefix: uniq('Wst'), beans: 1000 });
        const note = uniq('habis');
        arrange('waste.seed', { product_id: bean_id, qty: 10, note_a: note });
        // Drain the raw material after the record was made, before anyone approves it.
        arrange('dine.set-stock', { product_id: bean_id, stock: 0 });

        await page.goto('/dashboard/stock-waste');
        const row = wasteRow(page, note);
        await row.locator('summary').click();
        await row.getByRole('button', { name: 'Setujui' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Setujui', exact: true }).click();

        await expect(page.getByText(`Stok ${bean} tidak mencukupi. Tersedia: 0.`)).toBeVisible();
        await expect(wasteRow(page, note).getByText('Menunggu persetujuan', { exact: true })).toBeVisible();
    });
});
