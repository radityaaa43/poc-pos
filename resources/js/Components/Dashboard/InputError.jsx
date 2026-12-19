// Validation message under a field that is not a Dashboard/Input (which shows its own `errors`).
export default function InputError({ message }) {
    if (!message) return null;

    return <p className="mt-1 text-xs text-danger-500 dark:text-danger-400">{message}</p>;
}
