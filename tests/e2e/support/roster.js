import { expect } from './fixtures.js';

// Helpers of the work schedule steps (REQ-015, folder 103-work-schedule).

// Monday-based column (0 to 6) of a Y-m-d date.
const column = (date) => (new Date(`${date}T00:00:00Z`).getUTCDay() + 6) % 7;

export const rosterRow = (page, name) => page.getByRole('row').filter({ has: page.getByRole('rowheader', { name }) });

// The cell of a staff member on a date, in a week the page already shows.
export const rosterCell = (page, name, date) => rosterRow(page, name).getByRole('cell').nth(column(date));

// The week containing a date: the page takes any date of it.
export const openWeek = (page, date) => page.goto(`/dashboard/attendance/roster?week=${date}`);

// Fills the open cell form and presses Simpan (or Save).
export async function fillCell(page, { start, end }, labels = { start: 'Jam mulai', end: 'Jam selesai', save: 'Simpan' }) {
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel(labels.start, { exact: true }).fill(start);
    await dialog.getByLabel(labels.end, { exact: true }).fill(end);
    await dialog.getByRole('button', { name: labels.save, exact: true }).click();

    return dialog;
}

// A direct request with the page's session, as a script or a stale tab would send it. Redirects stay unfollowed:
// a saved cell answers 302 and a refusal answers 422 with its message, or 403.
export async function sendRoster(page, method, data) {
    const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN').value);
    const response = await page.request.fetch('/dashboard/attendance/roster', {
        method,
        data,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
        maxRedirects: 0,
    });

    return { status: response.status(), body: await response.json().catch(() => null) };
}

export const expectNoControl = async (cell) => {
    await expect(cell.getByRole('button')).toHaveCount(0);
};
