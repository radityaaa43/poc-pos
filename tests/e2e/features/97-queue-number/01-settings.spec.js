import { test, expect as baseExpect } from '../../support/fixtures.js';
import { confirmPassword, signIn } from '../../support/platform.js';

// Pages here are slow to answer on a shared machine: wait longer than the 15 s default.
const expect = baseExpect.configure({ timeout: 45_000 });
test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

// REQ-012 J1: the owner switches the queue number on for an outlet and sets its format.
test.describe('queue number settings', () => {
    test.setTimeout(240_000);

    // Every step starts and leaves the outlet as "never saved": other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    // Signs in a new super-admin and returns the Layar Pesanan Siap controls of the E2E outlet.
    const openOutlets = async (page, arrange) => {
        const admin = arrange('platform.user', { role: 'super-admin' });
        await signIn(page, admin.email);
        await confirmPassword(page);
        await page.goto('/dashboard/settings/outlets');
        const row = page.locator('div.p-4').filter({ has: page.getByRole('heading', { name: 'Outlet E2E', level: 2 }) });
        const save = page.getByRole('button', { name: 'Simpan Perubahan' });

        return {
            admin,
            edit: async () => {
                await row.getByRole('button').first().click();
                await expect(page.getByRole('heading', { name: 'Layar Pesanan Siap', level: 3 })).toBeVisible();
            },
            save,
            // The form closes once the server has accepted it.
            saveAndClose: async () => {
                await save.click();
                await expect(save).toBeHidden();
            },
            enabled: page.getByRole('checkbox', { name: 'Beri nomor antrean untuk pesanan di kasir' }),
            prefix: page.getByLabel('Awalan', { exact: true }),
            digits: page.getByRole('combobox', { name: 'Jumlah digit' }),
            reset: page.getByLabel('Jam reset harian'),
            minutes: page.getByRole('spinbutton', { name: 'Batas waktu Siap diambil (menit)' }),
            chime: page.getByRole('checkbox', { name: 'Bunyi saat pesanan siap' }),
        };
    };

    test('an outlet starts off with the defaults; the owner saves a format, sees it again and the change is audited', { tag: ['@REQ-012-AC-01', '@REQ-012-AC-31'] }, async ({ page, arrange }) => {
        const before = arrange('queue.settings-state', {});
        expect(before.rows).toBe(0);
        const form = await openOutlets(page, arrange);

        await form.edit();
        await expect(form.enabled).not.toBeChecked();
        await expect(form.prefix).toHaveValue('');
        await expect(form.digits).toHaveValue('3');
        await expect(form.reset).toHaveValue('00:00');
        await expect(form.minutes).toHaveValue('15');
        await expect(form.chime).toBeChecked();
        await expect(page.getByText('Contoh nomor: 001', { exact: true })).toBeVisible();

        await form.enabled.check();
        await form.prefix.fill('a');
        await expect(page.getByText('Contoh nomor: A001', { exact: true })).toBeVisible();
        await form.reset.fill('04:30');
        await form.minutes.fill('20');
        await form.chime.uncheck();
        await form.saveAndClose();
        await expect(page.getByText('Outlet berhasil diperbarui.')).toBeVisible();

        await page.reload();
        await form.edit();
        await expect(form.enabled).toBeChecked();
        await expect(form.prefix).toHaveValue('A');
        await expect(form.reset).toHaveValue('04:30');
        await expect(form.minutes).toHaveValue('20');
        await expect(form.chime).not.toBeChecked();

        expect(arrange('queue.settings-state', {}).audits).toBe(before.audits + 1);

        // Who, and the old and new values, on the audit log pages.
        await page.goto('/dashboard/audit-logs');
        const search = page.getByPlaceholder('Cari target atau deskripsi');
        await search.fill('Outlet queue number settings changed');
        await search.press('Enter');
        const entry = page.getByRole('table').getByRole('row').filter({ hasText: form.admin.email });
        await expect(entry).toHaveCount(1);
        await expect(entry).toContainText('Outlet queue number settings changed');
        await entry.getByRole('link', { name: 'Detail' }).click();
        const value = (side, key) => page.getByRole('heading', { name: side }).locator('xpath=..').getByRole('row').filter({ hasText: key }).getByRole('cell').nth(1);
        await expect(value('Before', 'queue_enabled')).toHaveText('false');
        await expect(value('After', 'queue_enabled')).toHaveText('true');
        await expect(value('Before', 'queue_prefix')).toHaveText('-');
        await expect(value('After', 'queue_prefix')).toHaveText('A');
        await expect(value('After', 'queue_reset_time')).toHaveText('04:30');
    });

    test('a prefix that is not letters is refused with its message and nothing is saved', { tag: ['@REQ-012-AC-01'] }, async ({ page, arrange }) => {
        const before = arrange('queue.settings-state', {});
        const form = await openOutlets(page, arrange);

        await form.edit();
        await form.enabled.check();
        // The input holds two characters at most, so the refused value is a letter and a digit.
        await form.prefix.fill('A1');
        await form.save.click();

        await expect(page.getByText('Awalan nomor antrean harus 0 sampai 2 huruf.')).toBeVisible();
        const after = arrange('queue.settings-state', {});
        expect(after.rows).toBe(0);
        expect(after.audits).toBe(before.audits);
    });
});
