import { expect } from '@playwright/test';

// The guest opens the table menu, picks the given option, the required Gula option and a note, adds it and opens the
// cart. Returns the cart dialog (a native <dialog>), ready for the spec to press a submit button.
export async function addMenuWithOptions(page, { token, title, option, note }) {
    await page.goto(`/dine/${token}`);
    const card = page.locator('div.rounded-xl', { has: page.getByRole('heading', { name: title, exact: true }) });
    await card.getByRole('button', { name: '+ Tambah' }).click();

    const panel = page.getByRole('dialog', { name: title });
    // Defaults, price and the blocks a guest cannot pass: Regular is pre-picked, the Gula default is sold out
    // (Habis) but not pickable, and the required Gula group keeps Add disabled until a free option is chosen.
    await expect(panel.getByLabel(/^Regular/)).toBeChecked();
    await expect(panel.getByText('Harga porsi').locator('xpath=..')).toContainText('20.000');
    await expect(panel.getByLabel(/^Normal/)).toBeDisabled();
    await expect(panel.locator('label').filter({ hasText: 'Normal' })).toContainText('Habis');
    await expect(panel.getByRole('button', { name: 'Tambah ke pesanan' })).toBeDisabled();
    if (option) await panel.getByLabel(new RegExp(`^${option}`)).check();
    // The seed's Gula default (Normal) sells out, so the required group must pick the free Less.
    await panel.getByLabel(/^Less/).check();
    if (note) await panel.getByRole('textbox').fill(note);
    await panel.getByRole('button', { name: 'Tambah ke pesanan' }).click();
    await expect(panel).toBeHidden();

    await page.getByRole('button', { name: /1 item/ }).click();

    return page.locator('#cart-modal');
}
