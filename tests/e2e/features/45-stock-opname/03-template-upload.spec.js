import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

async function openDraft(page, arrange, uniq) {
    const arranged = arrange('opname-template.draft', { email: `${uniq('tpl')}@e2e.test` });
    await signIn(page, arranged.email);
    await page.goto(`/dashboard/stock-opnames/${arranged.opname_id}`);

    return arranged;
}

const row = (page, title) => page.getByRole('row').filter({ hasText: title });

test.describe('45-stock-opname: counting sheet upload', () => {
    test('a counted sheet fills the draft, shows the summary and highlights what needs a reason', { tag: ['@REQ-016-AC-06', '@REQ-016-AC-08', '@REQ-016-AC-09'] }, async ({ page, arrange, uniq }) => {
        const arranged = await openDraft(page, arrange, uniq);
        const summary = page.getByRole('status');

        await page.getByLabel('Unggah hasil hitung').setInputFiles(arranged.good_file);

        await expect(summary).toHaveText('2 item diisi, 2 item baru ditambahkan, 1 item selisih belum punya alasan');
        // Beras: counted 8 against 10 with no note, so it is flagged; Susu matches; Garam was not counted.
        await expect(row(page, arranged.beras)).toContainText('-2');
        await expect(row(page, arranged.beras).getByRole('textbox')).toHaveAttribute('aria-invalid', 'true');
        await expect(row(page, arranged.susu).getByRole('textbox')).toHaveAttribute('aria-invalid', 'false');
        await expect(row(page, arranged.garam)).toHaveCount(0);
        await expect(page.getByText('Draft', { exact: true })).toBeVisible();

        // The same file again changes nothing and adds nothing.
        await page.getByLabel('Unggah hasil hitung').setInputFiles(arranged.good_file);
        await expect(summary).toHaveText('2 item diisi, 0 item baru ditambahkan, 1 item selisih belum punya alasan');
        await expect(row(page, arranged.beras)).toContainText('-2');
    });

    test('a sheet with a bad row is refused whole, with the row number and cause, and the draft stays empty', { tag: ['@REQ-016-AC-10'] }, async ({ page, arrange, uniq }) => {
        const arranged = await openDraft(page, arrange, uniq);

        await page.getByLabel('Unggah hasil hitung').setInputFiles(arranged.bad_file);

        const errors = page.getByRole('alert');
        await expect(errors).toContainText('Unggahan ditolak. Draft tidak berubah.');
        await expect(errors.getByRole('listitem')).toHaveText([
            'Baris 3: ID produk tidak dikenal',
            'Baris 4: Stok fisik harus bilangan bulat 0 atau lebih',
        ]);
        await expect(page.getByText('Belum ada produk pada sesi ini.')).toBeVisible();
        await expect(page.getByRole('status')).toHaveCount(0);
    });

    test('a file that is not an .xlsx is refused with its cause', { tag: ['@REQ-016-AC-11'] }, async ({ page, arrange, uniq }) => {
        await openDraft(page, arrange, uniq);

        await page.getByLabel('Unggah hasil hitung').setInputFiles({ name: 'hitung.csv', mimeType: 'text/csv', buffer: Buffer.from('ID,Stok fisik\n1,2\n') });

        await expect(page.getByRole('alert')).toContainText('File harus berformat .xlsx.');
        await expect(page.getByText('Belum ada produk pada sesi ini.')).toBeVisible();
    });
});
