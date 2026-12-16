import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';

import id from './locales/id.json';
import en from './locales/en.json';

const resources = {
    id: { translation: id },
    en: { translation: en },
};

// The server resolves the locale (SetLocale) and renders it as <html lang>: one language per screen,
// whatever the browser says. Anything but 'en' is 'id', the default.
export const serverLocale = () => (document.documentElement.lang.startsWith('en') ? 'en' : 'id');

i18n
    .use(initReactI18next)
    .init({
        resources,
        lng: serverLocale(),
        fallbackLng: 'id',
        supportedLngs: ['id', 'en'],
        interpolation: {
            escapeValue: false,
        },
    });

// Inertia visits keep the page, so a locale that changed in between (a guest signs in as a user with
// another language) is picked up by reloading: tours.js translates at load time and would stay stale.
export function followServerLocale(page) {
    const current = page?.props?.locale?.current;
    if (current && current !== i18n.language) window.location.reload();
}

export default i18n;

export const languages = [
    { code: 'id', name: 'Indonesia', nativeName: 'Indonesia' },
    { code: 'en', name: 'English', nativeName: 'English' },
];
