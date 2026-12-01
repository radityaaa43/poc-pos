import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

// AC-07 (A8): the cashier opens the table's bill through the Bayar action on this table's orders-queue card.
const tableBill = async (page, tableName) => {
    await page.goto('/dashboard/dine-orders');
    await page.getByTestId('dine-order-card').filter({ hasText: tableName }).first().getByRole('button', { name: 'Bayar' }).click();
    await page.waitForURL(/\/dine\/tables\/\d+\/bill$/);
};

// Two accepted, unpaid orders on one table: Rujak (2 units) and Air (1), each with its own bill.
const twoOrders = (arrange, uniq) => {
    const { table_id, table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
    const rujak = arrange('product', { title: uniq('Rujak'), stock: 10 });
    const air = arrange('product', { title: uniq('Air'), stock: 10 });
    arrange('pos.open-shift', { cash: 100000 });
    arrange('dine.order', { token, product_id: rujak.product_id, qty: 2, accept: 1 });
    arrange('dine.order', { token, product_id: air.product_id, qty: 1, accept: 1 });

    return { table_id, table_name };
};

test.describe('93-split-bill', () => {
    // REQ-009 AC-07: the cashier assigns each owed unit to a part; a unit left unassigned blocks the split,
    // and once created, the cash part's receipt lists the items it holds instead of "Porsi".
    test('a table splits per item and the cash part receipt lists its items', { tag: ['@REQ-009-AC-07'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const { table_name } = twoOrders(arrange, uniq);

        const page = await asRole(cashier);
        await tableBill(page, table_name);

        await page.getByTestId('open-item-split').click();
        const panel = page.getByTestId('item-split-panel');
        await expect(panel).toBeVisible();
        const line = (name) => panel.locator('[data-testid^="line-"]').filter({ hasText: name });

        // Part 1 takes Rujak 1 and Air; Rujak's second unit is still unassigned, so Buat split stays blocked.
        await line('Rujak').getByRole('button', { name: '+ Rujak' }).click();
        await line('Air').getByRole('button', { name: '+ Air' }).click();
        await expect(panel.getByTestId('create-item-split')).toBeDisabled();
        await expect(panel.getByText('Masih ada item yang belum ditetapkan.')).toBeVisible();

        // Part 2 takes the last Rujak unit; the server's preview shows both parts.
        await panel.getByTestId('part-chip-2').click();
        await line('Rujak').getByRole('button', { name: '+ Rujak' }).click();
        await expect(panel.getByTestId('create-item-split')).toBeEnabled();
        // Each part card carries its items, subtotal and total, all from the server.
        const part1 = panel.getByTestId('part-card-1');
        const part2 = panel.getByTestId('part-card-2');
        await expect(part1).toContainText('1 × Rujak');
        await expect(part1).toContainText('1 × Air');
        await expect(part1).toContainText('Subtotal');
        // Both products cost 10.000: part 1 holds two units, and with no charge its total equals the subtotal.
        await expect(part1).toContainText(/Rp\s*20\.000/);
        await expect(part1).toContainText(/Rp\s*20\.000/);
        await expect(part2).toContainText('1 × Rujak');
        await expect(part2).toContainText(/Rp\s*10\.000/);

        await panel.getByTestId('create-item-split').click();

        // Part 1 is paid in cash and its receipt names its items, not the equal split's "Porsi".
        const splitSection = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Split · 2 Bagian' }) });
        await expect(splitSection).toBeVisible();
        await page.getByTestId('pay-part-open-1').click();
        await page.locator('#cash-1').fill('100000');
        await page.getByTestId('pay-part-submit-1').click();
        const receipt = page.getByTestId('part-receipt');
        await expect(receipt).toBeVisible();
        await expect(receipt).toContainText('Bagian 1 dari 2');
        await expect(receipt).toContainText('Rujak');
        await expect(receipt).toContainText('Air');
        await expect(receipt).not.toContainText('Porsi');

        // Part 2 in cash as well; then both sales the split covered are settled and the split is complete.
        await page.getByTestId('pay-part-open-2').click();
        await page.locator('#cash-2').fill('100000');
        await page.getByTestId('pay-part-submit-2').click();
        await expect(page.getByTestId('part-receipt')).toContainText('Bagian 2 dari 2');

        const state = arrange('dine.split-state', { name: table_name });
        expect(state).toMatchObject({ splits: 1, open_splits: 0, parts: 2, paid_parts: 2 });
    });

    // REQ-009 AC-22: the per-item panel reads in English too.
    test('the per-item panel reads in English', { tag: ['@REQ-009-AC-22'] }, async ({ asRole, arrange, uniq }) => {
        test.setTimeout(180_000);
        const { table_id, table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const product = arrange('product', { title: uniq('Bakso'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        arrange('dine.order', { token, product_id: product.product_id, qty: 1, accept: 1 });

        const page = await asRole(cashier);
        // Only the browser's language: changing the shared user's saved language would affect other steps.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto(`/dashboard/dine/tables/${table_id}/bill`);

        await page.getByTestId('open-item-split').click();
        const panel = page.getByTestId('item-split-panel');
        await expect(panel.getByRole('heading', { name: 'Split per item' })).toBeVisible();
        await expect(panel.getByText('QR', { exact: true })).toBeVisible();
        await expect(panel.getByText('Unassigned: 1')).toBeVisible();
        await expect(panel.getByText('Rest to this part')).toBeVisible();
        await expect(panel.getByTestId('create-item-split')).toBeDisabled();
        await expect(panel.getByTestId('create-item-split')).toHaveText('Create split');
        await expect(panel.getByText('Some items are still unassigned.')).toBeVisible();
        // The page's own labels stay English as well.
        await expect(page.getByRole('heading', { name: 'Split evenly' })).toBeVisible();
        await expect(page.getByRole('heading', { name: `Table bill · Table ${table_name}` })).toBeVisible();
    });
});
