import { test, expect } from '../../support/fixtures.js';
import { role } from '../../support/inventory.js';
import { wasteRow } from '../../support/waste.js';

test.describe('82-stock-waste', () => {
    // Another approver works a pending row, rejects another with a reason, and cancels a recorded one (AC-06/08/09).
    test('a manager approves one, rejects one with a reason and cancels a recorded one', { tag: ['@REQ-011-AC-06', '@REQ-011-AC-08', '@REQ-011-AC-09'] }, async ({ asRole, arrange, uniq }) => {
        const page = await asRole(role('manager'));
        const { bean_id } = arrange('inventory.recipe', { prefix: uniq('Wst'), beans: 1000 });
        const noteA = uniq('setuju');
        const noteB = uniq('tolak');
        const noteC = uniq('batal');
        arrange('waste.seed', { product_id: bean_id, qty: 10, note_a: noteA, note_b: noteB, note_c: noteC });
        // The pending rows took nothing; the recorded one took its 10 already.
        expect(arrange('waste.stock', { ids: bean_id }), 'only the recorded row has moved stock').toEqual([[990, 990]]);

        await page.goto('/dashboard/stock-waste');
        const openRow = async (note) => {
            const row = wasteRow(page, note);
            await row.locator('summary').click();
            return row;
        };

        // Approve a pending row and confirm in the dialog; the list shows Tercatat.
        await (await openRow(noteA)).getByRole('button', { name: 'Setujui' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Setujui', exact: true }).click();
        await expect(wasteRow(page, noteA).getByText('Tercatat', { exact: true })).toBeVisible();
        // Approving takes the stock now, and a recorded row offers no edit or delete control.
        expect(arrange('waste.stock', { ids: bean_id }), 'the approval takes 10').toEqual([[980, 980]]);
        await expect(wasteRow(page, noteA).getByRole('button', { name: /Ubah|Hapus|Edit|Delete/ })).toHaveCount(0);

        // Reject another with a reason; an empty reason cannot be saved (AC-08 failure path).
        await (await openRow(noteB)).getByRole('button', { name: 'Tolak' }).click();
        await expect(page.getByRole('button', { name: 'Simpan' })).toBeDisabled();
        await page.getByLabel('Alasan').fill('Salah input');
        await page.getByRole('button', { name: 'Simpan' }).click();
        await expect(wasteRow(page, noteB).getByText('Ditolak', { exact: true })).toBeVisible();

        // Cancel the recorded one with a reason; an empty reason cannot be saved (AC-09 failure path).
        await (await openRow(noteC)).getByRole('button', { name: 'Batalkan waste' }).click();
        await expect(page.getByRole('button', { name: 'Simpan' })).toBeDisabled();
        await page.getByLabel('Alasan').fill('Salah catat');
        await page.getByRole('button', { name: 'Simpan' }).click();
        await expect(wasteRow(page, noteC).getByText('Dibatalkan', { exact: true })).toBeVisible();
        // Cancelling gives the 10 back that its record had taken.
        expect(arrange('waste.stock', { ids: bean_id }), 'the cancel restores the stock').toEqual([[990, 990]]);
    });
});
