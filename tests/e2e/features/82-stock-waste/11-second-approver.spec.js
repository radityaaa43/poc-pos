import { test, expect } from '../../support/fixtures.js';
import { role } from '../../support/inventory.js';
import { roles } from '../../support/roles.js';
import { wasteRow } from '../../support/waste.js';

test.describe('82-stock-waste', () => {
    // Two approvers on the same row: the owner's approval counts, the second is told who handled it (BR-1, BR-2).
    test('a second approver is told the record was already handled and nothing moves', { tag: ['@BR-1', '@BR-2'] }, async ({ asRole, arrange, uniq }) => {
        const { bean_id } = arrange('inventory.recipe', { prefix: uniq('Wst'), beans: 1000 });
        const note = uniq('dua');
        arrange('waste.seed', { product_id: bean_id, qty: 10, note_a: note });

        const first = await asRole(roles.find((entry) => entry.key === 'super-admin'));
        const second = await asRole(role('manager'));
        for (const page of [first, second]) {
            await page.goto('/dashboard/stock-waste');
            await wasteRow(page, note).locator('summary').click();
        }

        await wasteRow(first, note).getByRole('button', { name: 'Setujui' }).click();
        await first.getByRole('dialog').getByRole('button', { name: 'Setujui', exact: true }).click();
        await expect(wasteRow(first, note).getByText('Tercatat', { exact: true })).toBeVisible();

        await wasteRow(second, note).getByRole('button', { name: 'Setujui' }).click();
        await second.getByRole('dialog').getByRole('button', { name: 'Setujui', exact: true }).click();
        await expect(second.getByText(/Sudah diproses oleh .*; tidak ada yang berubah\./)).toBeVisible();
        // Only the first approval moved stock: 10 taken once, nothing on the second attempt.
        expect(arrange('waste.stock', { ids: bean_id }), 'the second approval moves no stock').toEqual([[980, 980]]);
    });
});
