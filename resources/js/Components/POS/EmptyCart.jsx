import React from "react";
import { IconShoppingCart } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";

/** The POS cart with nothing in it. */
export default function EmptyCart() {
    const { t } = useTranslation();

    return (
        <div className="py-6 text-center">
            <IconShoppingCart
                size={32}
                className="mx-auto text-slate-300 dark:text-slate-600 mb-2"
            />
            <p className="text-sm text-slate-500 dark:text-slate-400">
                {t("transactions.cartEmpty")}
            </p>
        </div>
    );
}
