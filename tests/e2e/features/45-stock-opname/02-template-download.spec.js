import { readFile } from 'node:fs/promises';
import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';
import { xlsxText } from '../../support/xlsx.js';

// One arrange per test: its own warehouse, user and draft, so no other spec sees its products.
async function openDraft(page, arrange, uniq, options = {}) {
    const arranged = arrange('opname-template.draft', { email: `${uniq('tpl')}@e2e.test`, ...options });
    await signIn(page, arranged.email);
    // The login page is Indonesian; the app reloads itself once the user's saved English arrives (#761).
    // Wait for that reload: the next navigation would race it (ERR_ABORTED).
    if (options.locale) {
        await expect(page.locator('html')).toHaveAttribute('lang', options.locale);
    }
    await page.goto(`/dashboard/stock-opnames/${arranged.opname_id}`);

    return arranged;
}

// Clicks the download link and returns the file name and the text inside the workbook.
async function downloadTemplate(page, linkName) {
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: linkName }).click()]);

    return { name: download.suggestedFilename(), text: xlsxText(await readFile(await download.path())) };
}

test.describe('45-stock-opname: counting sheet download', () => {
    test('the draft offers the warehouse products as a locked sheet without the system stock', { tag: ['@REQ-016-AC-01', '@REQ-016-AC-04', '@REQ-016-AC-05'] }, async ({ page, arrange, uniq }) => {
        const arranged = await openDraft(page, arrange, uniq);

        await expect(page.getByRole('region', { name: 'Hitung lewat Excel' })).toBeVisible();
        const { name, text } = await downloadTemplate(page, 'Unduh template');

        expect(name).toContain(arranged.code);
        expect(name).toContain(arranged.warehouse.toLowerCase().replaceAll(' ', '-'));
        for (const heading of ['ID', 'SKU', 'Nama', 'Kategori', 'Satuan', 'Stok fisik', 'Catatan']) {
            expect(text).toContain(`>${heading}<`);
        }
        expect(text).not.toMatch(/Stok sistem/i);
        for (const title of [arranged.beras, arranged.susu]) {
            expect(text).toContain(title);
        }
        // The identity columns are locked by sheet protection; Stok fisik and Catatan are not.
        expect(text).toContain('<sheetProtection');
        expect(text).toContain('locked="false"');
        // A title that starts with "=" is kept as text: there is no formula in the sheet.
        expect(text).toContain(arranged.garam);
        expect(text).not.toContain('<f>');
    });

    test('one category gives only its products', { tag: ['@REQ-016-AC-02'] }, async ({ page, arrange, uniq }) => {
        const arranged = await openDraft(page, arrange, uniq);

        await page.getByRole('region', { name: 'Hitung lewat Excel' }).getByLabel('Kategori').selectOption({ label: arranged.category_b });
        const { text } = await downloadTemplate(page, 'Unduh template');

        expect(text).toContain(arranged.susu);
        expect(text).not.toContain(arranged.beras);
        expect(text).not.toContain(arranged.garam);
    });

    test('an English user gets English buttons and column headings', { tag: ['@REQ-016-AC-19', '@REQ-016-AC-04'] }, async ({ page, arrange, uniq }) => {
        await openDraft(page, arrange, uniq, { locale: 'en' });

        await expect(page.getByRole('region', { name: 'Count with Excel' })).toBeVisible();
        await expect(page.getByLabel('Upload count')).toBeAttached();
        await expect(page.getByLabel('Category')).toContainText('All categories');
        const { text } = await downloadTemplate(page, 'Download template');

        for (const heading of ['Name', 'Category', 'Unit', 'Physical stock', 'Note']) {
            expect(text).toContain(`>${heading}<`);
        }
        expect(text).not.toContain('>Stok fisik<');
    });
});
