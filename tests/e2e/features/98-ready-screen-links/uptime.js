import { expect as baseExpect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

// Pages here are slow to answer on a shared machine: wait longer than the 15 s default.
export const expect = baseExpect.configure({ timeout: 45_000 });

// UPTR only holds an old minute, so the report's "first minute recorded anywhere" is older than every arranged shift.
export const OTHER = { code: 'UPTR' };

/** An outlet of the step's own with one screen made 200 minutes ago. Returns the screen's link token. */
export function arrangeOutlet(arrange, own) {
    for (const outlet of [own, OTHER]) {
        arrange('screen.outlet', outlet);
        arrange('screen.reset', outlet);
    }
    arrange('screen.minutes-reset', {});
    arrange('screen.setting', { ...own, enabled: 1 });

    return arrange('screen.create', { ...own, created_ago: 200 }).tokens[0];
}

export function cleanUptime(arrange, own) {
    arrange('screen.minutes-reset', {});
    arrange('screen.reset', own);
    arrange('screen.setting', { ...own, enabled: 0 });
    for (const outlet of [own, OTHER]) arrange('screen.outlet', { ...outlet, is_active: 0, is_sales_enabled: 0 });
}

/** Signs in a super-admin and opens the outlet's screens page, in `language`. */
export async function openScreens(page, arrange, own, language = 'id') {
    const admin = arrange('platform.user', { role: 'super-admin' });
    await signIn(page, admin.email);
    // The page speaks the user's saved language; the new user is the test's own, so nothing to reset.
    if (language !== 'id') arrange('platform.locale', { email: admin.email, locale: language });
    const { outlet_id: id } = arrange('screen.setting', { ...own, enabled: 1 });
    await page.goto(`/dashboard/settings/outlets/${id}/ready-screens`);

    return page.getByRole('main');
}
