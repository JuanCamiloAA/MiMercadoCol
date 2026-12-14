import { MagnifyingGlassIcon, XIcon } from '@phosphor-icons/react';
import { useEffect, useId, useRef, useState } from 'react';
import { Field } from '@/components/ui/Field';
import { cn } from '@/lib/cn';

interface Option {
    value: string;
    label: string;
}

interface Props {
    label?: string;
    value: string | null;
    onChange: (code: string | null, label: string | null) => void;
    /** El nombre que ya se conoce («Medellín, Antioquia»); si falta, se le pregunta al servidor. */
    initialLabel?: string | null;
    error?: string;
    hint?: string;
    required?: boolean;
    /** La URL del buscador: la del panel (`catalogs.municipalities`) o la de la tienda. */
    endpoint?: string;
}

/**
 * El buscador de municipios del DANE. Guarda el código (cinco dígitos) y muestra el nombre con su
 * departamento. La lista vive en el servidor: aquí no hay municipios escritos a mano.
 */
export function MunicipalitySelect({ label = 'Municipio', value, onChange, initialLabel, error, hint, required, endpoint }: Props) {
    const id = useId();
    const url = endpoint ?? route('catalogs.municipalities');
    const [query, setQuery] = useState('');
    const [selectedLabel, setSelectedLabel] = useState<string | null>(initialLabel ?? null);
    const [options, setOptions] = useState<Option[]>([]);
    const [open, setOpen] = useState(false);
    const [empty, setEmpty] = useState(false);
    const [active, setActive] = useState(0);
    const box = useRef<HTMLDivElement>(null);

    // Con código y sin nombre (una ficha guardada), el nombre se le pide al servidor una vez.
    useEffect(() => {
        if (!value) {
            setSelectedLabel(null);

            return;
        }

        if (initialLabel) {
            setSelectedLabel(initialLabel);

            return;
        }

        let cancelled = false;

        fetch(`${url}?code=${encodeURIComponent(value)}`, { headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : { data: [] }))
            .then((body: { data: Option[] }) => {
                if (!cancelled) {
                    setSelectedLabel(body.data[0]?.label ?? value);
                }
            })
            .catch(() => !cancelled && setSelectedLabel(value));

        return () => {
            cancelled = true;
        };
    }, [value, initialLabel, url]);

    useEffect(() => {
        if (query.trim().length < 2) {
            setOptions([]);

            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(`${url}?q=${encodeURIComponent(query.trim())}`, { headers: { Accept: 'application/json' }, signal: controller.signal })
                .then((response) => (response.ok ? response.json() : { data: [] }))
                .then((body: { data: Option[]; empty?: boolean }) => {
                    setOptions(body.data);
                    setEmpty(Boolean(body.empty));
                    setActive(0);
                    setOpen(true);
                })
                .catch(() => undefined);
        }, 200);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [query, url]);

    useEffect(() => {
        const close = (event: MouseEvent) => {
            if (box.current && !box.current.contains(event.target as Node)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', close);

        return () => document.removeEventListener('mousedown', close);
    }, []);

    const pick = (option: Option) => {
        setSelectedLabel(option.label);
        setQuery('');
        setOpen(false);
        onChange(option.value, option.label);
    };

    return (
        <Field label={label} error={error} hint={hint} required={required} htmlFor={id}>
            <div ref={box} className="relative">
                {value && selectedLabel ? (
                    <div className="flex h-[calc(2.5rem*var(--density))] items-center justify-between gap-2 rounded-control border border-[var(--line)] bg-[var(--surface)] px-3 text-sm">
                        <span className="truncate">{selectedLabel}</span>
                        <button
                            type="button"
                            className="rounded-chip p-1 text-[var(--muted)] hover:bg-[var(--surface-2)] hover:text-[var(--text)]"
                            onClick={() => onChange(null, null)}
                            aria-label="Cambiar el municipio"
                        >
                            <XIcon size={14} />
                        </button>
                    </div>
                ) : (
                    <div className="relative">
                        <MagnifyingGlassIcon size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--muted)]" />
                        <input
                            id={id}
                            type="search"
                            autoComplete="off"
                            value={query}
                            placeholder="Escribe el municipio o el departamento"
                            onChange={(event) => setQuery(event.target.value)}
                            onFocus={() => options.length > 0 && setOpen(true)}
                            onKeyDown={(event) => {
                                if (event.key === 'ArrowDown') {
                                    event.preventDefault();
                                    setActive((current) => Math.min(current + 1, options.length - 1));
                                } else if (event.key === 'ArrowUp') {
                                    event.preventDefault();
                                    setActive((current) => Math.max(current - 1, 0));
                                } else if (event.key === 'Enter' && open && options[active]) {
                                    event.preventDefault();
                                    pick(options[active]);
                                } else if (event.key === 'Escape') {
                                    setOpen(false);
                                }
                            }}
                            className={cn(
                                'h-[calc(2.5rem*var(--density))] w-full rounded-control border border-[var(--line)] bg-[var(--surface)] pl-9 pr-3 text-sm text-[var(--text)]',
                                'placeholder:text-[var(--muted)]/70 focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/25',
                                error && 'border-[var(--danger)]',
                            )}
                        />
                    </div>
                )}

                {open && !value && (
                    <ul className="absolute z-30 mt-1 max-h-64 w-full overflow-auto rounded-control border border-[var(--line)] bg-[var(--surface)] py-1 shadow-lg" role="listbox">
                        {options.length === 0 ? (
                            <li className="px-3 py-2 text-[0.8125rem] text-[var(--muted)]">
                                {empty ? 'La lista de municipios del DANE todavía no está cargada.' : 'No hay municipios con ese nombre.'}
                            </li>
                        ) : (
                            options.map((option, index) => (
                                <li key={option.value} role="option" aria-selected={index === active}>
                                    <button
                                        type="button"
                                        className={cn('block w-full px-3 py-2 text-left text-[0.8125rem]', index === active ? 'bg-[var(--surface-2)]' : 'hover:bg-[var(--surface-2)]')}
                                        onMouseEnter={() => setActive(index)}
                                        onClick={() => pick(option)}
                                    >
                                        {option.label}
                                    </button>
                                </li>
                            ))
                        )}
                    </ul>
                )}
            </div>
        </Field>
    );
}
