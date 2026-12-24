import { Link } from "@inertiajs/react";
import React from "react";
import { useForm } from "@inertiajs/react";
import toast from "react-hot-toast";
import useConfirm from "./ConfirmDialog";
import { useTranslation } from "react-i18next";

export default function Button({
    className,
    icon,
    label,
    type,
    href,
    added,
    url,
    id,
    ...props
}) {
    const { delete: destroy } = useForm();
    const { t } = useTranslation();

    const [confirm, confirmDialog] = useConfirm();

    const deleteData = async (url) => {
        const confirmed = await confirm({
            title: "Hapus Data?",
            text: "Data yang dihapus tidak dapat dikembalikan!",
            danger: true,
            confirmText: "Ya, Hapus!",
            cancelText: "Batal",
        });
        if (!confirmed) return;

        // Announced only once the server answers: it can refuse the delete.
        destroy(url, {
            onSuccess: () => toast.success("Data berhasil dihapus!"),
            onError: (errors) => toast.error(Object.values(errors)[0]),
        });
    };

    const baseStyles =
        "inline-flex items-center justify-center gap-2 font-medium transition-all duration-200 active:scale-[0.98]";
    const sizeStyles = "px-4 py-2.5 text-sm rounded-xl";
    const smallStyles = "px-3 py-2 rounded-xl";

    // The icon-only forms still need a name for screen readers; the page's own title or aria-label wins.
    const defaultName = { edit: "common.buttons.edit", delete: "common.buttons.delete" }[type];
    const iconName = label ? undefined : props.title ?? (defaultName && t(defaultName));

    return (
        <>
            {type === "link" && href && (
                <Link
                    href={href}
                    className={`${baseStyles} ${sizeStyles} ${className}`}
                >
                    {icon}{" "}
                    <span
                        className={`${added === true ? "sr-only lg:not-sr-only" : ""}`}
                    >
                        {label}
                    </span>
                </Link>
            )}
            {type === "link" && !href && (
                <button
                    type="button"
                    onClick={props.onClick}
                    className={`${baseStyles} ${sizeStyles} ${className}`}
                >
                    {icon}{" "}
                    <span
                        className={`${added === true ? "sr-only lg:not-sr-only" : ""}`}
                    >
                        {label}
                    </span>
                </button>
            )}
            {type === "button" && (
                <button
                    type="button"
                    className={`${baseStyles} ${sizeStyles} ${className}`}
                    {...props}
                >
                    {icon}{" "}
                    <span
                        className={`${added === true ? "sr-only md:not-sr-only" : ""}`}
                    >
                        {label}
                    </span>
                </button>
            )}
            {type === "submit" && (
                <button
                    type="submit"
                    className={`${baseStyles} ${sizeStyles} ${className}`}
                    {...props}
                >
                    {icon}{" "}
                    <span
                        className={`${added === true ? "sr-only lg:not-sr-only" : ""}`}
                    >
                        {label}
                    </span>
                </button>
            )}
            {type === "delete" && (
                <>
                    <button
                        onClick={() => deleteData(url)}
                        aria-label={iconName}
                        className={`${baseStyles} ${smallStyles} ${className}`}
                        {...props}
                    >
                        {icon} {label && <span>{label}</span>}
                    </button>
                    {confirmDialog}
                </>
            )}
            {type === "modal" && (
                <button
                    className={`${baseStyles} ${smallStyles} ${className}`}
                    aria-label={iconName}
                    {...props}
                >
                    {icon}
                </button>
            )}
            {type === "edit" && (
                <Link
                    href={href}
                    className={`${baseStyles} ${smallStyles} ${className}`}
                    aria-label={iconName}
                    {...props}
                >
                    {icon}
                </Link>
            )}
            {type === "bulk" && (
                <button
                    {...props}
                    className={`${baseStyles} ${sizeStyles} ${className}`}
                >
                    {icon}{" "}
                    <span
                        className={`${added === true ? "sr-only lg:not-sr-only" : ""}`}
                    >
                        {label}
                    </span>
                </button>
            )}
        </>
    );
}
