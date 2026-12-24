import { useRef, useState } from 'react';
import Button from '@/Components/Dashboard/Button';
import Input from '@/Components/Dashboard/Input';
import Modal from '@/Components/Dashboard/Modal';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

export default function DeleteUserForm({ className = '' }) {
    const { t } = useTranslation();
    const [confirmingUserDeletion, setConfirmingUserDeletion] = useState(false);
    const passwordInput = useRef();

    const {
        data,
        setData,
        delete: destroy,
        processing,
        reset,
        errors,
    } = useForm({
        password: '',
    });

    const confirmUserDeletion = () => {
        setConfirmingUserDeletion(true);
    };

    const deleteUser = (e) => {
        e.preventDefault();

        destroy(route('profile.destroy'), {
            preserveScroll: true,
            onSuccess: () => closeModal(),
            onError: () => passwordInput.current.focus(),
            onFinish: () => reset(),
        });
    };

    const closeModal = () => {
        setConfirmingUserDeletion(false);

        reset();
    };

    return (
        <section className={`space-y-6 ${className}`}>
            <header>
                <h2 className="text-lg font-medium text-slate-800 dark:text-slate-200">{t('profile.delete.title')}</h2>

                <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    {t('profile.delete.description')}
                </p>
            </header>

            <Button type="button" label={t('profile.delete.title')} onClick={confirmUserDeletion} className="bg-danger-600 text-white hover:bg-danger-700 disabled:opacity-50" />

            <Modal show={confirmingUserDeletion} onClose={closeModal} title={t('profile.delete.confirmTitle')}>
                <form onSubmit={deleteUser}>
                    <p className="text-sm text-slate-600 dark:text-slate-400">
                        {t('profile.delete.confirmDescription')}
                    </p>

                    <div className="mt-6">
                        <Input
                            id="password"
                            type="password"
                            name="password"
                            aria-label={t('profile.delete.password')}
                            ref={passwordInput}
                            value={data.password}
                            onChange={(e) => setData('password', e.target.value)}
                            autoFocus
                            placeholder={t('profile.delete.password')}
                            errors={errors.password}
                        />
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <Button
                            type="button"
                            label={t('common.buttons.cancel')}
                            onClick={closeModal}
                            className="border border-slate-200 text-slate-700 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                        />

                        <Button type="submit" label={t('profile.delete.title')} disabled={processing} className="bg-danger-600 text-white hover:bg-danger-700 disabled:opacity-50" />
                    </div>
                </form>
            </Modal>
        </section>
    );
}
