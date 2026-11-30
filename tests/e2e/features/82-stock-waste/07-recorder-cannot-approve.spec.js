import { test, expect } from '../../support/fixtures.js';
import { role } from '../../support/inventory.js';
import { fillWaste, wasteRow } from '../../support/waste.js';

test.describe('82-stock-waste', () => {
    // The recorder still holds stock-waste-approve, but never approves their own record (AC-07, BR-1).
    test('the recorder sees that another approver must act, with no approve button', { tag: ['@REQ-011-AC-07'] }, async ({ asRole, arrange, uniq }) => {
        const page = await asRole(role('manager'));
        const { bean } = arrange('inventory.recipe', { prefix: uniq('Wst'), beans: 1000 });
        arrange('waste.limit', { value: 0 });
        const note = uniq('sendiri');
        await fillWaste(page, { item: bean, qty: 10, note });
        await page.getByRole('button', { name: 'Simpan waste' }).click();
        await expect(page.getByText('Waste menunggu persetujuan. Stok belum berubah.')).toBeVisible();

        const row = wasteRow(page, note);
        await row.locator('summary').click();
        await expect(row.getByText('Menunggu persetujuan orang lain')).toBeVisible();
        await expect(row.getByRole('button', { name: 'Setujui' })).toHaveCount(0);
    });
});
