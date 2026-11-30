import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { addToCart, openPos } from '../../support/pos.js';
import { openTables, tableButton } from '../../support/table-order.js';

const role = (key) => roles.find((item) => item.key === key);

// REQ-009 AC-17 (TC-1, TC-2, BR-1): a booked table shows Dipesan with the guest's name; using it for another order
// shows the warning and is still allowed (BR-1's own-outlet wording). The other-outlet wording and the QR-accept
// confirm are PHPUnit (DineTableStatusTest, DineReservationTest) and Vitest (TableOrderModal, DineIn Orders).
test.describe('83-dine-table-orders', () => {
    test('a reserved table reads Dipesan with the guest, and using it warns but is allowed', { tag: ['@REQ-009-AC-17', '@TC-1', '@TC-2', '@BR-1'] }, async ({ asRole, arrange, uniq }) => {
        const { table_id, table_name } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const name = uniq('Budi');
        // A booked reservation at or before now+30 is Dipesan; a past day keeps the fixture free of clock races.
        arrange('dine.reservation', { table_id, name, days: -1, time: '12:00' });
        const product = arrange('product', { title: uniq('Kerupuk'), stock: 10 });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(role('cashier'));

        await openPos(page);
        await addToCart(page, product.title);
        const dialog = await openTables(page);
        await expect(tableButton(dialog, table_name)).toContainText('Dipesan');
        await expect(tableButton(dialog, table_name)).toContainText(`atas nama ${name} pada 12:00`);

        await tableButton(dialog, table_name).click();
        await expect(dialog.getByRole('alert')).toContainText(
            `Meja ini direservasi atas nama ${name} pada 12:00. Pastikan meja kosong sebelum tamu reservasi datang.`,
        );

        // Allowed: the warning names the reservation but does not block the order.
        await dialog.getByRole('button', { name: 'Kirim pesanan' }).click();
        await expect(page.getByText(`Pesanan terkirim ke ${table_name}`)).toBeVisible();
        await expect(dialog).toBeHidden();
    });
});
