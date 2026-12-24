import { useId } from "react";

export default function Checkbox({ label, errors, ...props }) {
    const autoId = useId();
    const id = props.id ?? autoId;

    return (
        <div>
            <div className="flex flex-row items-center gap-2">
                <input
                    {...props}
                    id={id}
                    type="checkbox"
                    className="rounded-md border-slate-200 bg-white text-primary-500 focus:ring-primary-500 dark:border-slate-800 dark:bg-slate-950 dark:checked:bg-primary-500"
                />
                {label && (
                    <label htmlFor={id} className="text-sm text-slate-700 dark:text-slate-300">
                        {label}
                    </label>
                )}

                {errors && (
                    <small className="text-xs text-danger-500 dark:text-danger-400">{errors}</small>
                )}
            </div>
        </div>
    );
}
