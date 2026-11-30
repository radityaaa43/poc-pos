import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { openPos } from '../../support/pos.js';
import { readQueue } from '../../support/offline-pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

// Adds a menu with a required Size and Gula group to the server cart while online, so the cart line already
// carries its options and note when the browser drops the connection.
async function addMenu({ asRole, arrange, uniq }, options, note) {
    const title = uniq('Kopi');
    const { product_id } = arrange('modifier-menu', { title });
    arrange('pos.open-shift', { cash: 100000 });
    const page = await asRole(cashier);
    await openPos(page);
    await page.getByRole('button', { name: new RegExp(`^${title}`) }).click();
    const panel = page.getByRole('dialog', { name: title });
    for (const name of options) await panel.getByLabel(new RegExp(`^${name}`)).check();
    if (note) await panel.getByRole('textbox').fill(note);
    await panel.getByRole('button', { name: /^(Tambah|Add)$/ }).click();
    await expect(panel).toBeHidden();

    return { page, title, product_id };
}

test.describe('48-modifiers: an offline sale with options and a note', () => {
    test.describe.configure({ timeout: 120_000 });

    test('queues the options and note, then the server stores them on sync', { tag: ['@REQ-008-AC-12'] }, async ({ asRole, arrange, uniq }) => {
        const { page, title, product_id } = await addMenu({ asRole, arrange, uniq }, ['Large', 'Less'], 'es sedikit');

        await page.context().setOffline(true);
        await page.getByRole('button', { name: 'Uang pas' }).click();
        await page.getByRole('button', { name: 'Selesaikan Transaksi' }).click();
        await expect.poll(() => readQueue(page)).toHaveLength(1);
        const [queued] = await readQueue(page);

        expect(queued.data.items[0].modifier_option_ids).toHaveLength(2);
        expect(queued.data.items[0].note).toBe('es sedikit');
        expect(queued.data.items[0].line_key).toMatch(/^[0-9a-f]{40}$/);

        await page.context().setOffline(false);
        await expect.poll(async () => (await arrange('offline.sync-state', { uuid: queued.data.client_uuid })).count).toBe(1);
        await expect.poll(() => readQueue(page)).toHaveLength(0);

        const state = arrange('offline.sync-state', { uuid: queued.data.client_uuid, product_id });
        expect(state.product_stock).toBe(19);

        await page.goto(`/dashboard/transactions/${state.invoice}/print`);
        await expect(page.getByText('+ Large 5.000').first()).toBeVisible();
        await expect(page.getByText('Catatan: es sedikit').first()).toBeVisible();
        await expect(page.getByText(title).first()).toBeVisible();
    });
});
