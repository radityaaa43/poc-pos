import { expect } from '@playwright/test';
import { login } from './login.js';
import { addToCart, finish, openPos } from './pos.js';

// #646: a 10.000 POS sale paid by one bank transfer, still waiting for its confirmation.
export async function transferSale(arrange, uniq, page) {
    const product = arrange('product', { title: uniq('short'), stock: 10 });
    const bank = arrange('pos.bank-account', { bank: uniq('BCA') });
    const { shift_id } = arrange('pos.open-shift', { cash: 100000 });
    await openPos(page);
    await addToCart(page, product.title);
    await page.getByRole('button', { name: 'Transfer Bank' }).click();
    await page.getByRole('button', { name: new RegExp(bank.bank) }).click();

    return { invoice: await finish(page), shift_id };
}

// A fresh login, so the password confirmation never leaks into a shared saved session.
export async function signedIn(browser, email) {
    const page = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
    await login(page, email);
    await expect(page).toHaveURL(/\/dashboard/);

    return page;
}

export const nonCash = (page) => page.getByText('Penjualan Non Tunai', { exact: true }).locator('xpath=following-sibling::p');
export const cashSales = (page) => page.getByText('Penjualan Tunai', { exact: true }).locator('xpath=../following-sibling::p');
