import Button from '@/Components/Dashboard/Button';
import Input from '@/Components/Dashboard/Input';
import InputError from '@/Components/Dashboard/InputError';
import { useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Transition } from '@headlessui/react';
import { useEffect, useState } from 'react';

export default function UpdateProfileInformation({ className = '' }) {
    const { t } = useTranslation();
    const user = usePage().props.auth.user;

    const { data, setData, patch, errors, processing, recentlySuccessful, reset } = useForm({
        name: user.name,
        email: user.email,
        avatar: null,
    });

    const [preview, setPreview] = useState(user.avatar || null);

    const submit = (e) => {
        e.preventDefault();

        patch(route('profile.update'), {
            onSuccess: () => {
                reset('avatar');
            },
            preserveScroll: true,
        });
    };

    useEffect(() => {
        return () => {
            if (preview && preview.startsWith('blob:')) {
                URL.revokeObjectURL(preview);
            }
        };
    }, [preview]);

    return (
        <section className={className}>
            <header>
                <h2 className="text-lg font-medium text-slate-800 dark:text-slate-200">{t('profile.info.title')}</h2>

                <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    {t('profile.info.description')}
                </p>
            </header>

            <form onSubmit={submit} className="mt-6 space-y-6">
                <Input
                    id="name"
                    label={t('common.labels.name')}
                    value={data.name}
                    onChange={(e) => setData('name', e.target.value)}
                    required
                    autoFocus
                    autoComplete="name"
                    errors={errors.name}
                />

                <Input
                    id="email"
                    label={t('profile.info.email')}
                    type="email"
                    value={data.email}
                    onChange={(e) => setData('email', e.target.value)}
                    required
                    autoComplete="username"
                    errors={errors.email}
                />

                <div>
                    <label htmlFor="avatar" className="text-sm font-medium text-slate-700 dark:text-slate-300">
                        Avatar
                    </label>

                    <div className="flex items-center gap-4 mt-2">
                        <div className="w-16 h-16 shrink-0 rounded-full bg-slate-200 dark:bg-slate-700 flex items-center justify-center overflow-hidden">
                            {preview ? (
                                <img src={preview} alt="Preview" className="w-full h-full object-cover" />
                            ) : (
                                <span className="text-lg font-semibold text-slate-600 dark:text-slate-300">
                                    {user.name?.charAt(0)?.toUpperCase() || '?'}
                                </span>
                            )}
                        </div>
                        <input
                            id="avatar"
                            type="file"
                            accept="image/*"
                            className="min-w-0 flex-1 text-sm text-slate-500 dark:text-slate-400"
                            onChange={(e) => {
                                const file = e.target.files[0];
                                if (file) {
                                    setData('avatar', file);
                                    setPreview(URL.createObjectURL(file));
                                }
                            }}
                        />
                    </div>
                    <InputError message={errors.avatar} />
                </div>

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
