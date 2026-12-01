import { productCard } from './pos.js';

// REQ-014 "Menu habis hari ini". The outlets, menus and cashiers of a step come from `arrange('soldout.setup')`.

// The image button of a menu card: a press adds the menu to the cart.
export const addButton = (page, title) => productCard(page, title).locator('button').first();

// The card of a menu on the guest's QR page.
export const qrCard = (page, title) => page.locator('div.rounded-xl', { has: page.getByRole('heading', { name: title, exact: true }) });

export const actionsButton = (page, title, label = `Opsi untuk ${title}`) => productCard(page, title).getByRole('button', { name: label, exact: true });

// Opens the menu card's options and picks `action`.
export async function chooseAction(page, title, action, label) {
    await actionsButton(page, title, label).click();
    await page.getByRole('menuitem', { name: action, exact: true }).click();
}
