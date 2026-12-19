import { useEffect, useRef, useState } from "react";
import Modal from "./Modal";

const buttonStyles =
    "inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-medium transition-all duration-200 active:scale-[0.98]";

// The house confirmation (DESIGN.md → Feedback), a Dashboard/Modal that answers a promise:
//   const [confirm, confirmDialog] = useConfirm();
//   if (await confirm({ title, text, confirmText, cancelText, danger })) { ... }
//   ...and render {confirmDialog} once in the component.
// Escape and a click outside count as cancel.
export default function useConfirm() {
    const [dialog, setDialog] = useState({ open: false });
    const resolver = useRef(null);

    // A caller awaiting the answer must not hang when the page goes away mid-dialog.
    useEffect(() => () => resolver.current?.(false), []);

    const settle = (answer) => {
        resolver.current?.(answer);
        resolver.current = null;
        setDialog((current) => ({ ...current, open: false }));
    };

    const confirm = (options) =>
        new Promise((resolve) => {
            resolver.current?.(false);
            resolver.current = resolve;
            setDialog({ ...options, open: true });
        });

    const confirmDialog = (
        <Modal show={dialog.open} title={dialog.title} maxWidth="md" onClose={() => settle(false)}>
            {dialog.text && <p className="text-sm text-slate-600 dark:text-slate-400">{dialog.text}</p>}
            <div className="mt-4 flex justify-end gap-2">
                <button
                    type="button"
                    onClick={() => settle(false)}
                    className={`${buttonStyles} border border-slate-200 text-slate-700 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800`}
                >
                    {dialog.cancelText}
                </button>
                <button
                    type="button"
                    onClick={() => settle(true)}
                    className={`${buttonStyles} text-white ${dialog.danger ? "bg-danger-600 hover:bg-danger-700" : "bg-primary-600 hover:bg-primary-700"}`}
                >
                    {dialog.confirmText}
                </button>
            </div>
        </Modal>
    );

    return [confirm, confirmDialog];
}
