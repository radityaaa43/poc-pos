import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { setUpPrintDevice } from '../../support/kitchen.js';
import { fakePrinter, sentToPrinter, asText } from '../../support/webusb.js';

const cashier = roles.find((role) => role.key === 'cashier');

// A print device on its own page/context, serving one station (or every station when no label is given).
async function device(asRole, uniq, name, stationLabel) {
    const page = await asRole(cashier);
    await fakePrinter(page);
    const panel = await setUpPrintDevice(page, uniq(name));

    if (stationLabel) {
        await panel.getByRole('checkbox', { name: stationLabel }).check();
        await expect(panel.getByRole('checkbox', { name: stationLabel })).toBeChecked();
    }

    return page;
}

const isTicketsPoll = (response) => response.request().method() === 'GET' && /\/kitchen\/print-devices\/\d+\/tickets$/.test(response.url());
// The TAMBAHAN tickets of one order that reached the fake printer, as text.
const addOnTickets = async (page, invoice) => (await sentToPrinter(page)).map(asText).filter((text) => text.includes(`${invoice}\nTAMBAHAN\n`));
// The DIBATALKAN tickets of one order that reached the fake printer, as text.
const cancelTickets = async (page, invoice) => (await sentToPrinter(page)).map(asText).filter((text) => text.includes('DIBATALKAN') && text.includes(invoice));
// Waits for two ticket polls that started after this call (the poll interval is 5 s): a negative check needs a whole cycle.
const waitOutPolls = async (page) => {
    await page.waitForResponse(isTicketsPoll, { timeout: 15_000 });

    return page.waitForResponse(isTicketsPoll, { timeout: 15_000 });
};

// The one ticket this device sent that carries the sale's number, as text.
async function ticket(page, invoice) {
    await expect
        .poll(async () => (await sentToPrinter(page)).map(asText).find((text) => text.includes(invoice)), { timeout: 15_000 })
        .toBeTruthy();

    return (await sentToPrinter(page)).map(asText).find((text) => text.includes(invoice));
}

// REQ-006 AC-07: a device prints only the items of the stations it serves, under a station-name title.
test.describe('33-kitchen-printer: station tickets', () => {
    test.describe.configure({ timeout: 240_000 });

    test('a two-station order prints one titled ticket per device, only its station', { tag: ['@REQ-006-AC-07', '@BR-2', '@BR-3'] }, async ({ asRole, arrange, uniq }) => {
        arrange('open-shift', { cash: 100000 });
        const bar = uniq('Bar');
        arrange('kitchen.station', { name: bar });

        // Each device serves one station; a device with no station set would get the whole order.
        const barDevice = await device(asRole, uniq, 'BarDev', bar);
        const dapurDevice = await device(asRole, uniq, 'DapurDev', 'Dapur');

        const sale = arrange('kitchen-sale', { prefix: uniq('Pisah'), flagged: 2, station: bar });
        const [dapurItem, barItem] = sale.flagged; // the last flagged product is the Bar one

        const barTicket = await ticket(barDevice, sale.invoice);
        expect(barTicket).toContain(`\n${bar.toUpperCase()}\n`); // the station name as the ticket title, in capitals
        expect(barTicket).toContain(barItem);
        expect(barTicket).not.toContain(dapurItem);
        expect(barTicket).not.toContain('DAPUR');

        const dapurTicket = await ticket(dapurDevice, sale.invoice);
        expect(dapurTicket).toContain('DAPUR');
        expect(dapurTicket).toContain(dapurItem);
        expect(dapurTicket).not.toContain(barItem);
    });

    // BR-4: an add-on and a cancellation follow the station rule too — they print on the device of that
    // station, under its title, and never on the device of another station.
    test('an add-on and a cancellation follow the station rule', { tag: ['@BR-4'] }, async ({ asRole, arrange, uniq }) => {
        arrange('open-shift', { cash: 100000 });
        const bar = uniq('Bar');
        arrange('kitchen.station', { name: bar });

        const barDevice = await device(asRole, uniq, 'BarDev', bar);
        const dapurDevice = await device(asRole, uniq, 'DapurDev', 'Dapur');

        const sale = arrange('kitchen-sale', { prefix: uniq('Pisah'), flagged: 2, station: bar });
        const [dapurItem, barItem] = sale.flagged; // the last flagged product is the Bar one
        expect(await ticket(barDevice, sale.invoice)).toContain(barItem);
        expect(await ticket(dapurDevice, sale.invoice)).toContain(dapurItem);

        // The add-on sits at the Bar station: its TAMBAHAN ticket is titled Bar and only its device gets it.
        const addOn = arrange('kitchen-sale', { prefix: uniq('Susulan'), add_on_to: sale.invoice, station: bar });
        const addOnCount = () => addOnTickets(barDevice, sale.invoice).then((tickets) => tickets.length);
        await expect.poll(addOnCount, { timeout: 15_000 }).toBe(1);
        const [addOnTicket] = await addOnTickets(barDevice, sale.invoice);
        expect(addOnTicket).toContain(`\n${bar.toUpperCase()}\n`);
        expect(addOnTicket).toContain(addOn.flagged[0]);
        await waitOutPolls(dapurDevice);
        expect(await addOnTickets(dapurDevice, sale.invoice)).toEqual([]);

        // Returning the Bar item tells the device that printed it (index 1: the Bar line), under its title.
        arrange('kitchen.return', { invoice: sale.invoice, index: 1 });
        const cancelCount = () => cancelTickets(barDevice, sale.invoice).then((tickets) => tickets.length);
        await expect.poll(cancelCount, { timeout: 15_000 }).toBe(1);
        const [cancelTicket] = await cancelTickets(barDevice, sale.invoice);
        expect(cancelTicket).toContain(`\n${bar.toUpperCase()}\n`);
        expect(cancelTicket).toContain(barItem);
        expect(cancelTicket).not.toContain(dapurItem);
        await waitOutPolls(dapurDevice);
        expect(await cancelTickets(dapurDevice, sale.invoice)).toEqual([]);
    });
});
