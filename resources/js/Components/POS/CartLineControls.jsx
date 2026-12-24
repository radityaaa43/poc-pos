import { IconTrash } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";

// Quantity, remove and line total of one till cart line; the line's title element names the remove button.
export default function CartLineControls({ item, total, onUpdateQty, onRemove }) {
    const { t } = useTranslation();
    const name = item.product?.title || "Produk";
    const step = "w-11 h-11 rounded flex items-center justify-center bg-slate-200 dark:bg-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-300 dark:hover:bg-slate-600 text-xs";

    return (
        <div className="ml-auto flex items-center gap-2">
            <div className="flex items-center gap-1">
                <button onClick={() => onUpdateQty(item.id, Math.max(1, item.qty - 1))} disabled={item.qty <= 1} aria-label={t("dineMenu.stepper.less", { name })} className={`${step} disabled:opacity-50`}>
                    -
                </button>
                <span className="w-6 text-center text-xs font-medium">{item.qty}</span>
                <button onClick={() => onUpdateQty(item.id, item.qty + 1)} aria-label={t("dineMenu.stepper.more", { name })} className={step}>
                    +
                </button>
                <button
                    onClick={() => onRemove(item.id)}
                    aria-label={t("pos.removeLine")}
                    aria-describedby={`cart-line-${item.id}`}
                    className="w-11 h-11 rounded flex items-center justify-center text-slate-500 dark:text-slate-400 hover:text-danger-500 hover:bg-danger-50 dark:hover:bg-danger-950/50 ml-1"
                >
                    <IconTrash size={12} />
                </button>
            </div>
            <p className="text-xs font-semibold text-primary-600 dark:text-primary-400 w-16 text-right">{total}</p>
        </div>
    );
}
