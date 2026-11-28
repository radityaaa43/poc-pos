import { test, expect } from '../../support/fixtures.js';
import { artisan } from '../../support/cli.js';
import { login } from '../../support/login.js';
import { roles } from '../../support/roles.js';
import { addToCart, finish, openPos } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

// #507: a transfer is confirmed with Jumlah diterima (what the bank shows), and an unpaid sale a denied discount
// left with a pending transfer can be confirmed from the same dialog.
test.describe('POS checkout: confirm a transfer with the amount received', () => {
    test.describe.configure({ timeout: 240_000 });

    test('the dialog records the amount received, and a short receipt leaves the sale owing', { tag: ['@BR-4'] }, async ({ asRole, arrange, uniq, browser }) => {
        const product = arrange('product', { title: uniq('transfer'), stock: 10 });
        const bank = arrange('pos.bank-account', { bank: uniq('BCA') });
        arrange('pos.open-shift', { cash: 100000 });
        const page = await asRole(cashier);

        await openPos(page);
        await addToCart(page, product.title);
        await page.getByRole('button', { name: 'Transfer Bank' }).click();
        await page.getByRole('button', { name: new RegExp(bank.bank) }).click();
        const invoice = await finish(page);

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();

        // The dialog asks what the bank shows, prefilled with what the sale still owes, in both languages.
        const received = boss.getByLabel('Jumlah diterima');
        await expect(received).toBeVisible();
        await expect(received).toHaveValue(/10000/);

        // Failure path: the server refuses a negative amount and nothing is recorded.
        await received.fill('-5');
        await boss.getByRole('button', { name: 'Konfirmasi Lunas' }).click();
        await expect(boss.getByRole('button', { name: 'Konfirmasi Bayar' })).toBeVisible();
        expect(artisan(['tinker', '--execute', `$t=App\Models\Transaction::where('invoice', '${invoice}')->firstOrFail(); echo $t->payment_status.'|'.($t->transfer_received_amount ?? 'null');`]).trim()).toBe('pending|null');

        // Pay part of it: the sale stays owing the difference, it is not Lunas.
        await received.fill('4000');
        await boss.getByRole('button', { name: 'Konfirmasi Lunas' }).click();
        const stepUp = boss.getByRole('heading', { name: 'Konfirmasi Password' });
        await expect(stepUp.or(boss.getByText('Belum Lunas'))).toBeVisible();
        if (await stepUp.isVisible()) {
            await boss.getByPlaceholder('Masukkan password Anda').fill('password');
            await boss.getByRole('button', { name: 'Lanjutkan' }).click();
        }
        // A short receipt is not a payment of the bill: it stays Belum Lunas, and the amount is recorded.
        await expect(boss.getByText('Belum Lunas')).toBeVisible();
        expect(artisan(['tinker', '--execute', `$t=App\Models\Transaction::where('invoice', '${invoice}')->firstOrFail(); echo $t->payment_status.'|'.$t->transfer_received_amount;`]).trim()).toBe('unpaid|4000');
    });

    test('a pending transfer on a denied-discount unpaid sale is confirmed with Jumlah diterima', { tag: ['@BR-5'] }, async ({ arrange, uniq, browser }) => {
        const sale = arrange('posops.pending-discount', { cashier: 'manager@e2e.test', total: 20000, discount: 5000 });
        // What the denied discount leaves: the sale unpaid with its transfer still waiting for the bank.
        artisan(['tinker', '--execute', `
            $t = App\\Models\\Transaction::where('invoice', '${sale.invoice}')->firstOrFail();
            $t->update(['payment_method' => 'bank_transfer', 'payment_status' => 'unpaid', 'discount_approval_status' => 'denied']);
            $t->tenders()->create(['method' => 'bank_transfer', 'amount' => 15000, 'payment_status' => 'pending',
                'bank_account_id' => App\\Models\\BankAccount::query()->value('id')]);
            echo $t->payment_status;
        `]);

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        await boss.goto(`/dashboard/transactions/${sale.invoice}/print`);

        // The button shows for an unpaid sale too: the tender is what is confirmed, not the sale's status.
        await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();
        const received = boss.getByLabel('Jumlah diterima');
        await expect(received).toHaveValue(/15000/);
        await boss.getByRole('button', { name: 'Konfirmasi Lunas' }).click();
        if (await boss.getByRole('heading', { name: 'Konfirmasi Password' }).isVisible()) {
            await boss.getByPlaceholder('Masukkan password Anda').fill('password');
            await boss.getByRole('button', { name: 'Lanjutkan' }).click();
        }

        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();
        expect(artisan(['tinker', '--execute', `$t=App\Models\Transaction::where('invoice', '${sale.invoice}')->firstOrFail(); echo $t->payment_status.'|'.$t->transfer_received_amount;`]).trim()).toBe('paid|15000');
    });
});
