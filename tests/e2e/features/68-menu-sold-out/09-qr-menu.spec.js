import { test, expect } from '../../support/fixtures.js';
import { qrCard } from '../../support/sold-out.js';

test.describe('68-menu-sold-out', () => {
    test('the QR menu shows a marked menu as Habis at its outlet only', { tag: ['@REQ-014-AC-11', '@BR-1'] }, async ({ page, arrange }) => {
        test.setTimeout(180_000);
        const shop = arrange('soldout.setup');
        arrange('soldout.mark', { outlet_id: shop.a.outlet_id, product_id: shop.nasi_id });

        await page.goto(`/dine/${shop.a.table_token}`);
        const card = qrCard(page, shop.nasi);

        await expect(card.getByRole('button', { name: 'Habis', exact: true })).toBeDisabled();
        await expect(card.getByRole('button', { name: '+ Tambah' })).toHaveCount(0);
        await expect(qrCard(page, shop.teh).getByRole('button', { name: '+ Tambah' })).toBeEnabled();

        await page.goto(`/dine/${shop.b.table_token}`);
        await expect(qrCard(page, shop.nasi).getByRole('button', { name: '+ Tambah' })).toBeEnabled();
        await expect(qrCard(page, shop.nasi).getByText('Habis', { exact: true })).toHaveCount(0);
    });
});
