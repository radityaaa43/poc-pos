// The order-ready screen's steps (69-ready-screen-board): the E2E outlet with numbers "A001".. and screens of its own.

// Starts from no numbered sale, so the screen shows only what the step sells. Returns the new screens' link tokens.
export function openBoard(arrange, count = 1, language = 'id') {
    arrange('queue.reset', {});
    arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A' });
    arrange('screen.reset', {});

    return arrange('screen.create', { count, language }).tokens;
}

// Other steps share the database and expect the outlet's queue numbers off.
export function closeBoard(arrange) {
    arrange('screen.reset', {});
    arrange('queue.reset', {});
}

// A POS sale with kitchen items and the queue number it printed. Items start "accepted".
export function order(arrange, options) {
    const sale = arrange('kitchen-sale', options);

    return { ...sale, number: arrange('queue.state', { invoice: sale.invoice }).sale.queue_number };
}

// The numbers a column lists, in order.
export const numbers = (page, column) => page.getByRole('list', { name: column, exact: true }).getByRole('listitem');

// Two answers on: the second was asked for after everything done before this call, so the page is up to date.
export async function polled(page) {
    for (let answer = 0; answer < 2; answer++) {
        await page.waitForResponse((response) => response.url().endsWith('/state'));
    }
}

// Playwright cannot hear: a stand-in AudioContext counts the tones started (one chime is two).
export const countTones = (page) =>
    page.addInitScript(() => {
        window.tones = 0;
        window.AudioContext = class {
            currentTime = 0;
            destination = {};
            resume() {
                return Promise.resolve();
            }
            createOscillator() {
                return { frequency: {}, connect() {}, start: () => window.tones++, stop() {} };
            }
            createGain() {
                return { gain: { setValueAtTime() {}, exponentialRampToValueAtTime() {} }, connect() {} };
            }
        };
    });

export const tones = (page) => page.evaluate(() => window.tones);

