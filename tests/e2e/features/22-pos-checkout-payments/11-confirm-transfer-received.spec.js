import { test, expect } from '../../support/fixtures.js';
import { artisan } from '../../support/cli.js';
import { login } from '../../support/login.js';
import { roles } from '../../support/roles.js';
import { addToCart, finish, openPos } from '../../support/pos.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

// Confirm a transfer from the receipt. The action is behind the password step-up: that page answers by GET (a
// redirect to the referer), so the dialog is gone afterwards — confirm the password, reopen the receipt and submit
// again, as 01-bank-transfer.spec.js does.
async function confirmWith(boss, amount, expectedPrefill) {
    const submit = async () => {
        await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();
        const received = boss.getByLabel('Jumlah diterima');
        await expect(received).toBeVisible();
        // The prefill is read before the click: the dialog closes once the confirm lands.
        if (expectedPrefill) await expect(received).toHaveValue(expectedPrefill);
        if (amount !== undefined) await received.fill(String(amount));
        await boss.getByRole('button', { name: 'Konfirmasi Lunas' }).click();

        return received;
    };

    const url = boss.url();
    let received = await submit();

    const stepUp = boss.getByRole('heading', { name: 'Konfirmasi Password' });
    await expect(stepUp.or(boss.getByRole('alert')).or(boss.getByText('Lunas', { exact: true }))).toBeVisible();
    if (await stepUp.isVisible()) {
        await boss.getByPlaceholder('Masukkan password Anda').fill('password');
        await boss.getByRole('button', { name: 'Lanjutkan' }).click();
        await expect(stepUp).toHaveCount(0);
        await boss.goto(url);
        received = await submit();
    }

    return received;
}

async function transferSale(arrange, uniq, page) {
    const product = arrange('product', { title: uniq('transfer'), stock: 10 });
    const bank = arrange('pos.bank-account', { bank: uniq('BCA') });
    arrange('pos.open-shift', { cash: 100000 });
    await openPos(page);
    await addToCart(page, product.title);
    await page.getByRole('button', { name: 'Transfer Bank' }).click();
    await page.getByRole('button', { name: new RegExp(bank.bank) }).click();

    return finish(page);
}

test.describe('POS checkout: confirm a transfer with the amount received', () => {
    test.describe.configure({ timeout: 240_000 });

    test('the dialog asks what the bank shows, prefilled with the transfer amount', { tag: ['@BR-4'] }, async ({ arrange, uniq, browser, asRole }) => {
        const cashierPage = await asRole(cashier);
        const invoice = await transferSale(arrange, uniq, cashierPage);

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        // 01's flow: the login must land before the receipt opens, or the goto races the POST and the page has no session.
        await expect(boss).toHaveURL(/\/dashboard/);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        // The receipt must be the pending transfer before the confirm is offered (01's flow).
        await expect(boss.getByText('Menunggu', { exact: true })).toBeVisible();

        await confirmWith(boss, undefined, /10000/);
        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();

        expect(artisan(['tinker', '--execute', `$t=App\\Models\\Transaction::where('invoice', '${invoice}')->firstOrFail(); echo $t->payment_status.'|'.$t->transfer_received_amount;`]).trim()).toBe('paid|10000');
    });

    test('a receipt below the transfer ask is refused with BR-6 wording', { tag: ['@BR-6'] }, async ({ arrange, uniq, browser, asRole }) => {
        const cashierPage = await asRole(cashier);
        const invoice = await transferSale(arrange, uniq, cashierPage);

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        // 01's flow: the login must land before the receipt opens, or the goto races the POST and the page has no session.
        await expect(boss).toHaveURL(/\/dashboard/);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        await expect(boss.getByText('Menunggu', { exact: true })).toBeVisible();

        await confirmWith(boss, 4000);

        // The wording business fixed, word for word, under the field; nothing is recorded.
        await expect(boss.getByRole('alert')).toContainText('Jumlah diterima kurang dari tagihan transfer (Rp 10.000). Biarkan menunggu sampai kekurangannya masuk.');
        expect(artisan(['tinker', '--execute', `$t=App\\Models\\Transaction::where('invoice', '${invoice}')->firstOrFail(); echo $t->payment_status.'|'.($t->transfer_received_amount ?? 'null').'|'.$t->tenders()->where('method','bank_transfer')->value('payment_status');`]).trim()).toBe('pending|null|pending');
    });
});
