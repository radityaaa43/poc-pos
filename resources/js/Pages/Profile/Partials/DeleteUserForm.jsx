import { useRef, useState } from 'react';
import Button from '@/Components/Dashboard/Button';
import Input from '@/Components/Dashboard/Input';
import Modal from '@/Components/Dashboard/Modal';
import { useForm } from '@inertiajs/react';

export default function DeleteUserForm({ className = '' }) {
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
                <h2 className="text-lg font-medium text-gray-900">Delete Account</h2>

                <p className="mt-1 text-sm text-gray-600">
                    Once your account is deleted, all of its resources and data will be permanently deleted. Before
                    deleting your account, please download any data or information that you wish to retain.
                </p>
            </header>

            <Button type="button" label="Delete Account" onClick={confirmUserDeletion} className="bg-danger-600 text-white hover:bg-danger-700 disabled:opacity-50" />

            <Modal show={confirmingUserDeletion} onClose={closeModal} title="Are you sure you want to delete your account?">
                <form onSubmit={deleteUser}>
                    <p className="text-sm text-slate-600 dark:text-slate-400">
                        Once your account is deleted, all of its resources and data will be permanently deleted. Please
                        enter your password to confirm you would like to permanently delete your account.
                    </p>

                    <div className="mt-6">
                        <Input
                            id="password"
                            type="password"
                            name="password"
                            aria-label="Password"
                            ref={passwordInput}
                            value={data.password}
                            onChange={(e) => setData('password', e.target.value)}
                            autoFocus
                            placeholder="Password"
                            errors={errors.password}
                        />
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <Button
                            type="button"
                            label="Cancel"
                            onClick={closeModal}
                            className="border border-slate-200 text-slate-700 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                        />

                        <Button type="submit" label="Delete Account" disabled={processing} className="bg-danger-600 text-white hover:bg-danger-700 disabled:opacity-50" />
                    </div>
                </form>
            </Modal>
        </section>
    );
}
