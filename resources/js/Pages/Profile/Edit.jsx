import DashboardLayout from '@/Layouts/DashboardLayout';
import DeleteUserForm from './Partials/DeleteUserForm';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';
import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

const card = 'rounded-2xl border border-slate-200 bg-white p-4 sm:p-8 dark:border-slate-800 dark:bg-slate-900';

export default function Edit() {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('profile.title')} />

            <div className="max-w-3xl space-y-6">
                <h1 className="text-2xl font-bold text-slate-800 dark:text-slate-200">{t('profile.title')}</h1>

                <div className={card}>
                    <UpdateProfileInformationForm className="max-w-xl" />
                </div>

                <div className={card}>
                    <UpdatePasswordForm className="max-w-xl" />
                </div>

                <div className={card}>
                    <DeleteUserForm className="max-w-xl" />
                </div>
            </div>
        </>
    );
}

Edit.layout = (page) => <DashboardLayout children={page} />;
