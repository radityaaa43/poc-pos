import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// A past day each run, in a year no other step uses, so the days around it stay empty.
const pastDay = () => `2022-${String(1 + Math.floor(Math.random() * 12)).padStart(2, '0')}-${String(1 + Math.floor(Math.random() * 28)).padStart(2, '0')}`;

async function openReport(page, start, end = start) {
    await page.goto('/dashboard/reports/kitchen-unprinted');
    await page.getByLabel('Tanggal Mulai').fill(start);
    await page.getByLabel('Tanggal Akhir').fill(end);
    await page.getByRole('button', { name: 'Terapkan' }).click();
}

const onTimeCard = (page) => page.getByRole('region', { name: 'Tiket tercetak dalam 10 detik' });

test.describe('kitchen unprinted report: printed within 10 seconds', () => {
    test('the share counts only the tickets printed within 10 seconds, and never-printed tickets count against it', { tag: ['@REQ-004-AC-01'] }, async ({ asRole, arrange }) => {
        const date = pastDay();
        // Three printed 5 s after the item reached the kitchen, one 40 s later, one never: 3 of 5.
        arrange('kitchen.unprinted-items', { date, count: 3, printed_after: 5 });
        arrange('kitchen.unprinted-items', { date, count: 1, printed_after: 40 });
        arrange('kitchen.unprinted-items', { date, count: 1 });
        const page = await asRole(manager);

        await openReport(page, date);

        const card = onTimeCard(page);
        await expect(card).toContainText('60,0%');
        await expect(card).toContainText('3 dari 5 tiket');
        await expect(card).toContainText('Di bawah target 95%');
        await expect(card).toContainText('Diukur saat server menerima kabar cetak, bisa hingga 5 detik setelah kertas keluar.');

        // The per-day row carries the same figures: due, within 10 s, never, share.
        const row = page.getByRole('table', { name: 'Tiket tepat waktu per hari' }).getByRole('row').filter({ hasText: date });
        await expect(row).toBeVisible();
        await expect(row).toContainText('60,0%');
    });

    test('a day with every ticket printed in time shows its share and no mark', { tag: ['@REQ-004-AC-01'] }, async ({ asRole, arrange }) => {
        const date = pastDay();
        arrange('kitchen.unprinted-items', { date, count: 2, printed_after: 3 });
        const page = await asRole(manager);

        await openReport(page, date);

        const card = onTimeCard(page);
        await expect(card).toContainText('100,0%');
        await expect(card).toContainText('2 dari 2 tiket');
        await expect(card).not.toContainText('Di bawah target 95%');
    });
});
