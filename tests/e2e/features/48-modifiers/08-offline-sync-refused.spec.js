import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { openPos } from '../../support/pos.js';
import { readQueue } from '../../support/offline-pos.js';

const cashier = roles.find((role) => role.key === 'cashier');

test.describe('48-modifiers: an option switched off while offline', () => {
    test.describe.configure({ timeout: 120_000 });

    test('sync is refused with a reason that names the menu and the option', { tag: ['@REQ-008-AC-13'] }, async ({ asRole, arrange, uniq }) => {
        const title = uniq('Kopi');
        const { product_id } = arrange('modifier-menu', { title });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);
        await openPos(page);

        await page.getByRole('button', { name: new RegExp(`^${title}`) }).click();
        const panel = page.getByRole('dialog', { name: title });
        await panel.getByLabel(/^Large/).check();
        await panel.getByLabel(/^Less/).check();
        await panel.getByRole('textbox').fill('es sedikit');
        await panel.getByRole('button', { name: /^(Tambah|Add)$/ }).click();
        await expect(panel).toBeHidden();

        // Offline: queue the sale, then switch the chosen option off at the E2E outlet before the flush can run.
        await page.context().setOffline(true);
        arrange('modifier-change', { product: product_id, option: 'Large' });
        await page.getByRole('button', { name: 'Uang pas' }).click();
        await page.getByRole('button', { name: 'Selesaikan Transaksi' }).click();
        await expect.poll(() => readQueue(page)).toHaveLength(1);
        const [queued] = await readQueue(page);

        await page.context().setOffline(false);
        await expect.poll(async () => (await readQueue(page))[0]?.status).toBe('failed');
        const [refused] = await readQueue(page);

        expect(refused.last_error).toContain('Large');
        expect(refused.last_error).toContain(title);
        expect((await arrange('offline.sync-state', { uuid: queued.data.client_uuid })).count).toBe(0);
    });
});
