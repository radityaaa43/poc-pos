import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { roleOf } from '../../support/crm.js';
import { chooseCustomer, openPos } from '../../support/pos.js';
import { field } from '../../support/inventory.js';

// #543: the read-only "Pengecualian kredit" report (REQ-007 exception metric). Approved exceptions only.
test.describe('Reports: credit exceptions', () => {
    test.describe.configure({ timeout: 300_000 });

    test('lists the approved exception with its columns and count, and leaves the denied one out', { tag: ['@BR-1', '@BR-2'] }, async ({ asRole, arrange, uniq }) => {
        const { product_id } = arrange('product', { title: uniq('kecuali'), stock: 60 });
        const approved = arrange('pos.customer', { name: uniq('Disetujui') });
        const denied = arrange('pos.customer', { name: uniq('Ditolak') });
        arrange('paylater.setting', { enabled: 1 });
        arrange('paylater.credit', { customer_id: approved.customer_id, limit: 100000 });
        arrange('paylater.credit', { customer_id: denied.customer_id, limit: 100000 });
        arrange('pos.open-shift', { cash: 200000 });
        arrange('pos.cart', { product_id, qty: 30 });

        // Other folders may have approved exceptions this month, so the count is checked as a difference.
        const manager = await asRole(roleOf(roles, 'manager'));
        const before = await approvedCount(manager);

        const cashier = await asRole(roleOf(roles, 'cashier'));
        await askException(cashier, approved.name);

        await decide(manager, approved.name, 'Setujui', 'Pelanggan lama, bayar minggu depan');

        // A second request that is denied: denied requests are in neither the list nor the count (BR-2).
        arrange('pos.cart', { product_id, qty: 30 });
        await askException(cashier, denied.name);
        await decide(manager, denied.name, 'Tolak', 'Tidak disetujui');

        expect(await approvedCount(manager)).toBe(before + 1);

        const row = manager.getByRole('row', { name: new RegExp(approved.name) });
        await expect(row).toContainText(/Rp\s*300\.000/);
        await expect(row).toContainText(/Rp\s*100\.000/);
        await expect(row).toContainText(/Melebihi Rp\s*200\.000/);
        await expect(row).toContainText('E2E Manager');
        await expect(row).toContainText('E2E Cashier');
        await expect(row).toContainText('Pelanggan lama, bayar minggu depan');

        await expect(manager.getByRole('row', { name: new RegExp(denied.name) })).toHaveCount(0);
    });
});

async function approvedCount(page) {
    await page.goto('/dashboard/credit-exceptions');
    // The layout's banner carries the same title, so scope to the page's own heading.
    await expect(page.getByRole('main').getByRole('heading', { name: 'Pengecualian kredit' })).toBeVisible();
    const text = await page.getByText(/\d+ pengecualian disetujui/).textContent();

    return Number(text.match(/\d+/)[0]);
}

async function askException(page, customerName) {
    await openPos(page);
    await chooseCustomer(page, customerName);
    await page.getByText('Bayar Belakangan', { exact: true }).click();
    await expect(page.getByRole('checkbox')).toBeChecked();
    await field(page, 'Tanggal Jatuh Tempo').fill(new Date(Date.now() + 14 * 86_400_000).toISOString().slice(0, 10));
    await page.getByRole('button', { name: 'Selesaikan Transaksi' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Minta pengecualian' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
}

async function decide(page, customerName, action, reason) {
    await page.goto('/dashboard/discount-approvals');
    const card = page.getByRole('listitem').filter({ hasText: customerName });
    await expect(card).toContainText(/Rp\s*300\.000/);
    await card.getByLabel('Alasan').fill(reason);
    await card.getByRole('button', { name: action }).click();
    await expect(card).toHaveCount(0);
}
