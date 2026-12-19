import { useEffect } from 'react';
import GuestLayout from '@/Layouts/GuestLayout';
import Button from '@/Components/Dashboard/Button';
import Input from '@/Components/Dashboard/Input';
import { Head, useForm } from '@inertiajs/react';

export default function ResetPassword({ token, email }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        token: token,
        email: email,
        password: '',
        password_confirmation: '',
    });

    useEffect(() => {
        return () => {
            reset('password', 'password_confirmation');
        };
    }, []);

    const submit = (e) => {
        e.preventDefault();

        post(route('password.store'));
    };

    return (
        <GuestLayout>
            <Head title="Reset Password" />

            <form onSubmit={submit} className="space-y-4">
                <Input
                    id="email"
                    label="Email"
                    type="email"
                    name="email"
                    value={data.email}
                    autoComplete="username"
                    onChange={(e) => setData('email', e.target.value)}
                    errors={errors.email}
                />

                <Input
                    id="password"
                    label="Password"
                    type="password"
                    name="password"
                    value={data.password}
                    autoComplete="new-password"
                    autoFocus
                    onChange={(e) => setData('password', e.target.value)}
                    errors={errors.password}
                />

                <Input
                    id="password_confirmation"
                    label="Confirm Password"
                    type="password"
                    name="password_confirmation"
                    value={data.password_confirmation}
                    autoComplete="new-password"
                    onChange={(e) => setData('password_confirmation', e.target.value)}
                    errors={errors.password_confirmation}
                />

                <div className="flex items-center justify-end">
                    <Button type="submit" label="Reset Password" disabled={processing} className="bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50" />
                </div>
            </form>
        </GuestLayout>
    );
}
