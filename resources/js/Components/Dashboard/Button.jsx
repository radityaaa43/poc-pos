import { Link } from "@inertiajs/react";
import React from "react";
import { useForm } from "@inertiajs/react";
import toast from "react-hot-toast";
import useConfirm from "./ConfirmDialog";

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

    return (
        <>
            {type === "link" && href && (
                <Link
                    href={href}
                    className={`${baseStyles} ${sizeStyles} ${className}`}
                >
                    {icon}{" "}
                    <span
                        className={`${added === true ? "hidden lg:block" : ""}`}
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
                        className={`${added === true ? "hidden lg:block" : ""}`}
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
                        className={`${added === true ? "hidden md:block" : ""}`}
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
                        className={`${added === true ? "hidden lg:block" : ""}`}
                    >
                        {label}
                    </span>
                </button>
            )}
            {type === "delete" && (
                <>
                    <button
                        onClick={() => deleteData(url)}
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
                    {...props}
                >
                    {icon}
                </button>
            )}
            {type === "edit" && (
                <Link
                    href={href}
                    className={`${baseStyles} ${smallStyles} ${className}`}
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
                        className={`${added === true ? "hidden lg:block" : ""}`}
                    >
                        {label}
                    </span>
                </button>
            )}
        </>
    );
}
