import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { wasteRow } from '../../support/waste.js';

const recorder = roles.find((role) => role.key === 'waste-recorder');

test.describe('82-stock-waste', () => {
    // A user who may record waste but holds no stock-waste-approve sees no action buttons (AC-13).
    test('a recorder without the approve permission sees no approve, reject or cancel actions', { tag: ['@REQ-011-AC-13'] }, async ({ asRole, arrange, uniq }) => {
        const { bean_id } = arrange('inventory.recipe', { prefix: uniq('Wst'), beans: 1000 });
        const noteA = uniq('setuju');
        const noteC = uniq('batal');
        arrange('waste.seed', { product_id: bean_id, qty: 10, note_a: noteA, note_c: noteC });

        const page = await asRole(recorder);
        await page.goto('/dashboard/stock-waste');
        const row = wasteRow(page, noteA);
        await row.locator('summary').click();

        await expect(row.getByRole('button', { name: 'Setujui' })).toHaveCount(0);
        await expect(row.getByRole('button', { name: 'Tolak' })).toHaveCount(0);
        // The recorded row would offer Batalkan waste to an approver.
        const recorded = wasteRow(page, noteC);
        await recorded.locator('summary').click();
        await expect(recorded.getByRole('button', { name: 'Batalkan waste' })).toHaveCount(0);
    });
});
