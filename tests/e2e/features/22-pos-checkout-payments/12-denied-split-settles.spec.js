import { test, expect } from '../../support/fixtures.js';
import { artisan } from '../../support/cli.js';
import { login } from '../../support/login.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// #509 BR-4: a denied split keeps its cash part and its pending transfer. The transfer is confirmed in full (its
// ask), the sale stays Belum Lunas with the unpaid cash part, and Bayar selisih collects exactly the rest.
test.describe('POS checkout: a denied split settles', () => {
    test.describe.configure({ timeout: 240_000 });

    test('#509 BR-4: the denied split confirms its transfer, then collects the rest', { tag: ['@BR-5'] }, async ({ arrange, browser }) => {
        const sale = arrange('posops.pending-discount', { cashier: 'manager@e2e.test', total: 25000, discount: 5000 });
        // What the denied discount leaves: a split with part of the cash in, and the transfer still waiting at its ask.
        artisan(['tinker', '--execute', `
            $t = App\\Models\\Transaction::where('invoice', '${sale.invoice}')->firstOrFail();
            $t->update(['payment_method' => 'split', 'payment_status' => 'unpaid', 'discount_approval_status' => 'denied']);
            $t->tenders()->create(['method' => 'cash', 'amount' => 5000, 'cash_received' => 5000, 'payment_status' => 'paid']);
            $bank = App\\Models\\BankAccount::create(['bank_name' => 'BCA', 'account_number' => '1234567890',
                'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);
            $t->tenders()->create(['method' => 'bank_transfer', 'amount' => 10000, 'payment_status' => 'pending',
                'bank_account_id' => $bank->id]);
            echo $t->payment_status;
        `]);

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        await expect(boss).toHaveURL(/\/dashboard/);
        await boss.goto(`/dashboard/transactions/${sale.invoice}/print`);

        // Confirm the transfer at its full ask (Jumlah diterima is prefilled with it). Confirm is behind the password
        // step-up, and that page answers by GET (a redirect to the referer), so the dialog is gone afterwards: confirm
        // the password, reopen the receipt and submit again (as 01-bank-transfer.spec.js does).
        const confirm = async () => {
            await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();
            await expect(boss.getByLabel('Jumlah diterima')).toHaveValue(/10000/);
            await boss.getByRole('button', { name: 'Konfirmasi Lunas' }).click();
        };
        const url = boss.url();
        await confirm();
        const stepUp = boss.getByRole('heading', { name: 'Konfirmasi Password' });
        await expect(stepUp.or(boss.getByText('Belum Lunas'))).toBeVisible();
        if (await stepUp.isVisible()) {
            await boss.getByPlaceholder('Masukkan password Anda').fill('password');
            await boss.getByRole('button', { name: 'Lanjutkan' }).click();
            await expect(stepUp).toHaveCount(0);
            await boss.goto(url);
            await confirm();
        }

        // The cash part is still unpaid: the sale stays Belum Lunas.
        await expect(boss.getByText('Belum Lunas')).toBeVisible();

        // Bayar selisih: short of what is owed is refused with the cash_amount rule's message, the exact rest settles it.
        await boss.getByRole('combobox', { name: 'Metode pembayaran' }).selectOption('cash');
        await boss.getByLabel('Uang diterima').fill('500');
        await boss.getByRole('button', { name: 'Bayar', exact: true }).click();
        await expect(boss.getByRole('alert')).toContainText('cash amount field must be at least 5000');
        await expect(boss.getByText('Belum Lunas')).toBeVisible();

        await boss.getByLabel('Uang diterima').fill('5000');
        await boss.getByRole('button', { name: 'Bayar', exact: true }).click();
        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();

        // Money in once: cash 5.000 + rest 5.000, the transfer 10.000.
        expect(artisan(['tinker', '--execute', `$t=App\\Models\\Transaction::where('invoice', '${sale.invoice}')->firstOrFail(); echo $t->payment_status.'|'.(int) $t->tenders()->where('payment_status','paid')->sum('amount');`]).trim()).toBe('paid|20000');
    });
});
