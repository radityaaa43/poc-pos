import { useRef } from 'react';
import Button from '@/Components/Dashboard/Button';
import Input from '@/Components/Dashboard/Input';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Transition } from '@headlessui/react';

export default function UpdatePasswordForm({ className = '' }) {
    const { t } = useTranslation();
    const passwordInput = useRef();
    const currentPasswordInput = useRef();

    const { data, setData, errors, put, reset, processing, recentlySuccessful } = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const updatePassword = (e) => {
        e.preventDefault();

        put(route('password.update'), {
            preserveScroll: true,
            onSuccess: () => reset(),
            onError: (errors) => {
                if (errors.password) {
                    reset('password', 'password_confirmation');
                    passwordInput.current.focus();
                }

                if (errors.current_password) {
                    reset('current_password');
                    currentPasswordInput.current.focus();
                }
            },
        });
    };

    return (
        <section className={className}>
            <header>
                <h2 className="text-lg font-medium text-slate-800 dark:text-slate-200">{t('profile.password.title')}</h2>

                <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    {t('profile.password.description')}
                </p>
            </header>

            <form onSubmit={updatePassword} className="mt-6 space-y-6">
                <Input
                    id="current_password"
                    label={t('profile.password.current')}
                    ref={currentPasswordInput}
                    value={data.current_password}
                    onChange={(e) => setData('current_password', e.target.value)}
                    type="password"
                    autoComplete="current-password"
                    errors={errors.current_password}
                />

                <Input
                    id="password"
                    label={t('profile.password.new')}
                    ref={passwordInput}
                    value={data.password}
                    onChange={(e) => setData('password', e.target.value)}
                    type="password"
                    autoComplete="new-password"
                    errors={errors.password}
                />

                <Input
                    id="password_confirmation"
                    label={t('profile.password.confirm')}
                    value={data.password_confirmation}
                    onChange={(e) => setData('password_confirmation', e.target.value)}
                    type="password"
                    autoComplete="new-password"
                    errors={errors.password_confirmation}
                />

                <div className="flex items-center gap-4">
                    <Button type="submit" label={t('common.buttons.save')} disabled={processing} className="bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50" />

                    <Transition
                        show={recentlySuccessful}
                        enter="transition ease-in-out"
                        enterFrom="opacity-0"
                        leave="transition ease-in-out"
                        leaveTo="opacity-0"
                    >
                        <p className="text-sm text-slate-500 dark:text-slate-400">{t('profile.saved')}</p>
                    </Transition>
                </div>
            </form>
        </section>
    );
}
