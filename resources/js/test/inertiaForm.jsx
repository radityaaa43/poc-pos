import { useRef, useState } from "react";

// Inertia's useForm with real state, recording what would be sent.
export function statefulUseForm(posted) {
    return (initial) => {
        const [data, setState] = useState(initial);
        const transformer = useRef((value) => value);

        return {
            data,
            errors: {},
            setData: (key, value) =>
                setState((old) => (typeof key === "string" ? { ...old, [key]: value } : key)),
            transform: (callback) => {
                transformer.current = callback;
            },
            post: (url) => posted(url, transformer.current(data)),
            delete: () => {},
        };
    };
}
