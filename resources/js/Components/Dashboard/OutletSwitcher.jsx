import React from "react";
import { router } from "@inertiajs/react";
import { IconBuildingStore } from "@tabler/icons-react";

export default function OutletSwitcher({ outlet, outlets = [], locked = false }) {
    if (outlets.length < 2) {
        return null;
    }

    return (
        <label className="flex min-w-0 flex-1 items-center gap-2 rounded-xl md:flex-none border border-slate-200 bg-slate-50 px-2 py-2 sm:px-3 dark:border-slate-700 dark:bg-slate-800">
            <IconBuildingStore size={18} className="hidden shrink-0 text-primary-500 sm:block" />
            <select
                value={outlet?.id || ""}
                disabled={locked}
                onChange={(event) => router.post(route("outlet.switch"), { outlet_id: event.target.value }, { preserveScroll: true })}
                className="w-full min-w-0 truncate border-0 bg-transparent py-0 pl-0 pr-8 md:w-auto md:max-w-44 text-sm font-medium text-slate-700 outline-none focus:ring-0 dark:text-slate-200 disabled:cursor-not-allowed disabled:opacity-60"
                title={locked ? "Tutup shift aktif untuk mengganti outlet" : "Pilih outlet"}
            >
                {outlets.map((item) => (
                    <option key={item.id} value={item.id}>
                        {item.code} - {item.name}
                    </option>
                ))}
            </select>
        </label>
    );
}
