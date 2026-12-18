import React, { useState } from "react";
import { router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconDownload, IconUpload } from "@tabler/icons-react";

const buttonClass =
    "inline-flex h-10 cursor-pointer items-center gap-2 rounded-xl bg-primary-500 px-4 text-sm font-medium text-white transition hover:bg-primary-600 focus-within:ring-2 focus-within:ring-primary-500/40";

// Counting sheet of a draft stock opname (REQ-016): download it, count away from the screen, upload it back.
export default function OpnameTemplatePanel({ stockOpnameId, categories = [] }) {
    const { t } = useTranslation();
    const [categoryId, setCategoryId] = useState("");
    const [uploading, setUploading] = useState(false);
    const [summary, setSummary] = useState(null);
    const [errors, setErrors] = useState(null);

    const downloadUrl = route("stock-opnames.template.download", {
        stockOpname: stockOpnameId,
        ...(categoryId ? { category_id: categoryId } : {}),
    });

    const upload = (event) => {
        const input = event.target;
        const file = input.files?.[0];
        if (!file) {
            return;
        }

        router.post(
            route("stock-opnames.template.upload", stockOpnameId),
            { file },
            {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setUploading(true),
                onSuccess: (page) => {
                    // A redirect that only flashes an error also counts as success: trust the summary message.
                    const message = page.props.flash?.success;
                    setSummary(message ?? null);
                    setErrors(message ? null : { error: page.props.flash?.error });
                },
                onError: (received) => {
                    setSummary(null);
                    setErrors(received);
                },
                onFinish: () => {
                    setUploading(false);
                    input.value = "";
                },
            }
        );
    };

    const messages = errors ? Object.values(errors).filter(Boolean) : [];

    return (
        <section aria-labelledby="opname-template-heading" className="mb-5 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
            <h3 id="opname-template-heading" className="mb-3 text-sm font-semibold text-slate-900 dark:text-white">
                {t("stock.opname.template.heading")}
            </h3>

            <div className="flex flex-wrap items-end gap-3">
                <div>
                    <label htmlFor="opname-template-category" className="mb-1 block text-xs font-medium text-slate-500 dark:text-slate-400">
                        {t("stock.opname.template.category")}
                    </label>
                    <select
                        id="opname-template-category"
                        value={categoryId}
                        onChange={(event) => setCategoryId(event.target.value)}
                        className="h-10 rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                    >
                        <option value="">{t("stock.opname.template.allCategories")}</option>
                        {categories.map((category) => (
                            <option key={category.id} value={category.id}>
                                {category.name}
                            </option>
                        ))}
                    </select>
                </div>

                <a href={downloadUrl} className={buttonClass}>
                    <IconDownload size={18} aria-hidden="true" />
                    {t("stock.opname.template.download")}
                </a>

                <label className={`${buttonClass} ${uploading ? "pointer-events-none opacity-60" : ""}`}>
                    <IconUpload size={18} aria-hidden="true" />
                    {uploading ? t("stock.opname.template.uploading") : t("stock.opname.template.upload")}
                    <input type="file" accept=".xlsx" className="sr-only" onChange={upload} disabled={uploading} />
                </label>
            </div>

            <p className="mt-3 text-xs text-slate-500 dark:text-slate-400">{t("stock.opname.template.hint")}</p>

            {summary && (
                <p role="status" className="mt-3 rounded-lg bg-success-50 px-3 py-2 text-sm font-medium text-success-700 dark:bg-success-950/30 dark:text-success-400">
                    {summary}
                </p>
            )}

            {messages.length > 0 && (
                <div role="alert" className="mt-3 rounded-lg bg-danger-50 px-3 py-2 text-sm text-danger-700 dark:bg-danger-950/30 dark:text-danger-400">
                    <p className="font-semibold">{t("stock.opname.template.rejected")}</p>
                    <ul className="mt-1 list-disc pl-5">
                        {messages.map((message) => (
                            <li key={message}>{message}</li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}
