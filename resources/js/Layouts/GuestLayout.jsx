import { usePage } from '@inertiajs/react';

// The frame of a guest page: the store's own logo and name above the content.
export default function Guest({ children }) {
    const { storeProfile } = usePage().props;
    const name = storeProfile?.name;

    return (
        <div className="min-h-screen bg-slate-50 px-4 py-8 text-slate-800 dark:bg-slate-950 dark:text-slate-200">
            <header className="mx-auto mb-6 flex max-w-lg flex-col items-center gap-2 text-center">
                {storeProfile?.logo ? (
                    <img src={storeProfile.logo} alt="" className="h-20 w-20 object-contain" />
                ) : (
                    <div aria-hidden="true" className="flex h-20 w-20 items-center justify-center rounded-2xl bg-primary-600 text-3xl font-bold text-white">
                        {name?.charAt(0)?.toUpperCase()}
                    </div>
                )}
                <p className="text-lg font-bold">{name}</p>
            </header>

            <main className="mx-auto max-w-lg">{children}</main>
        </div>
    );
}
