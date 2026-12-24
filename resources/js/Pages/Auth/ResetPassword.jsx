import { useEffect } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconLock, IconMail, IconShoppingCart } from "@tabler/icons-react";
import Input from "@/Components/Dashboard/Input";

export default function ResetPassword({ token, email }) {
    const { t } = useTranslation();
    const { data, setData, post, processing, errors, reset } = useForm({
        token: token,
        email: email,
        password: "",
        password_confirmation: "",
    });

    useEffect(() => {
        return () => reset("password", "password_confirmation");
    }, []);

    const submit = (e) => {
        e.preventDefault();
        post(route("password.store"));
    };

    const field = (name, label, props) => (
        <Input
            id={name}
            name={name}
            label={label}
            value={data[name]}
            onChange={(e) => setData(name, e.target.value)}
            errors={errors[name]}
            className="h-12"
            {...props}
        />
    );

    return (
        <>
            <Head title={t("auth.resetPassword.title")} />

            <div className="min-h-screen flex bg-slate-50 dark:bg-slate-950">
                <div className="flex-1 flex items-center justify-center p-8">
                    <div className="w-full max-w-md">
                        <div className="mb-8">
                            <Link href="/" className="inline-flex items-center gap-3 mb-6">
                                <div className="w-12 h-12 rounded-xl bg-gradient-to-br from-primary-500 to-primary-600 flex items-center justify-center">
                                    <IconShoppingCart size={24} className="text-white" />
                                </div>
                                <span className="text-2xl font-bold text-slate-900 dark:text-white">
                                    {t("auth.login.appName")}
                                </span>
                            </Link>
                            <h1 className="text-3xl font-bold text-slate-900 dark:text-white">
                                {t("auth.resetPassword.title")}
                            </h1>
                        </div>

                        <form onSubmit={submit} className="space-y-5">
                            {field("email", t("auth.resetPassword.email"), {
                                type: "email",
                                autoComplete: "username",
                                icon: <IconMail size={20} />,
                            })}
                            {field("password", t("auth.resetPassword.password"), {
                                type: "password",
                                autoComplete: "new-password",
                                autoFocus: true,
                                icon: <IconLock size={20} />,
                            })}
                            {field("password_confirmation", t("auth.resetPassword.confirmPassword"), {
                                type: "password",
                                autoComplete: "new-password",
                                icon: <IconLock size={20} />,
                            })}

                            <button
                                type="submit"
                                disabled={processing}
                                className="w-full h-12 rounded-xl bg-gradient-to-r from-primary-500 to-primary-600 text-white font-semibold hover:from-primary-600 hover:to-primary-700 focus:ring-4 focus:ring-primary-500/30 disabled:opacity-50 transition-all"
                            >
                                {t("auth.resetPassword.submit")}
                            </button>
                        </form>
                    </div>
                </div>

                <div className="hidden lg:flex flex-1 bg-gradient-to-br from-primary-500 to-primary-700 items-center justify-center p-12">
                    <div className="max-w-md text-center text-white">
                        <div className="w-24 h-24 rounded-2xl bg-white/20 flex items-center justify-center mx-auto mb-8">
                            <IconShoppingCart size={48} />
                        </div>
                        <h2 className="text-3xl font-bold mb-4">{t("auth.login.heroTitle")}</h2>
                        <p className="text-lg opacity-90">{t("auth.login.heroDescription")}</p>
                    </div>
                </div>
            </div>
        </>
    );
}
