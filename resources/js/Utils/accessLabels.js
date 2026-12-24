import i18n from "@/i18n";

const BUILT_IN_ROLES = ["super-admin", "manager", "cashier", "finance"];

// "cashier-shifts-force-close" -> { area: "cashier-shifts", action: "force-close" }; null when unlabelled.
export function permissionParts(name) {
    const words = name.split("-");
    for (let i = 1; i < words.length; i++) {
        const area = words.slice(0, i).join("-");
        const action = words.slice(i).join("-");
        if (i18n.exists(`access.areas.${area}`) && i18n.exists(`access.actions.${action}`)) return { area, action };
    }
    return null;
}

export function permissionLabel(name, t) {
    // The few that read badly when composed have their own wording; so does roleLabel.
    if (i18n.exists(`access.permissionNames.${name}`)) return t(`access.permissionNames.${name}`);
    const parts = permissionParts(name);
    if (!parts) return name;
    return t("access.permission", { area: t(`access.areas.${parts.area}`), action: t(`access.actions.${parts.action}`) });
}

// A single-area access set is named after what it opens: "products-access", "stock-waste-approve".
export function isModuleRole(name) {
    return !BUILT_IN_ROLES.includes(name) && (name.endsWith("-access") || permissionParts(name) !== null);
}

export function roleLabel(name, t) {
    if (i18n.exists(`access.roles.${name}`)) return t(`access.roles.${name}`);
    const parts = permissionParts(name);
    if (parts?.action === "access") return t("access.moduleRole", { area: t(`access.areas.${parts.area}`) });
    return permissionLabel(name, t);
}

export function splitRoles(roles, t) {
    const rank = (role) => {
        const index = BUILT_IN_ROLES.indexOf(role.name);
        return index === -1 ? BUILT_IN_ROLES.length : index;
    };
    const byLabel = (a, b) => rank(a) - rank(b) || roleLabel(a.name, t).localeCompare(roleLabel(b.name, t));

    return {
        work: roles.filter((role) => !isModuleRole(role.name)).sort(byLabel),
        modules: roles.filter((role) => isModuleRole(role.name)).sort(byLabel),
    };
}

// [{ area, label, items }] by area label; permissions without a label come last.
export function groupByArea(permissions, t) {
    const groups = new Map();
    for (const permission of permissions) {
        const area = permissionParts(permission.name)?.area ?? "";
        if (!groups.has(area)) {
            groups.set(area, { area, label: t(area ? `access.areas.${area}` : "access.other"), items: [] });
        }
        groups.get(area).items.push(permission);
    }

    return [...groups.values()].sort((a, b) => !a.area - !b.area || a.label.localeCompare(b.label));
}

export function matches(name, label, search) {
    return `${label} ${name}`.toLowerCase().includes(search.trim().toLowerCase());
}
