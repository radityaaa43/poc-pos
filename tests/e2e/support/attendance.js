// Helpers for the staff clock-in steps (folder 102-attendance-clock).

const wibTime = (ms) => new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(ms));

/**
 * A regex source for the WIB HH:mm the server may have stamped: every minute from a minute before `now` to a minute
 * and a half after it. The server reads its own clock, a moment after the click.
 */
export function wibNow(now = Date.now()) {
    const times = new Set();
    for (let t = now - 60_000; t <= now + 90_000; t += 30_000) times.add(wibTime(t));

    return `(?:${[...times].join('|')})`;
}

export const clockBar = (page) => page.getByTestId('attendance-clock');

// A direct POST with the page's session, as a second tab or a script would send it. Resolves with the status.
export const postClock = (page, action, count = 1) => page.evaluate(async ([path, times]) => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')).split('=')[1]);
    const send = () => fetch(path, { method: 'POST', redirect: 'manual', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf } });

    return (await Promise.all(Array.from({ length: times }, send))).map((response) => response.status);
}, [`/dashboard/attendance/${action}`, count]);

export const gotoMine = (page, month) => page.goto(`/dashboard/attendance/mine?month=${month}`);
