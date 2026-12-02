import { Keyboard } from 'lucide-react';
import { useState } from 'react';

const SHORTCUT_ITEMS = [
    { keys: 'Tab', label: 'Next field' },
    { keys: 'P / F', label: 'Pass / Fail' },
    { keys: 'Ctrl+S', label: 'Save draft' },
    { keys: 'Ctrl+Enter', label: 'Save & complete' },
    { keys: 'Alt+←/→', label: 'Prev / Next JO' },
    { keys: 'Alt+1..9', label: 'Switch test' },
    { keys: 'Alt+F', label: 'Toggle focus' },
];

export default function EncodingShortcutStrip() {
    const [open, setOpen] = useState(false);

    return (
        <div className="relative hidden sm:block">
            <button
                type="button"
                onClick={() => setOpen((prev) => !prev)}
                onBlur={() => setOpen(false)}
                className="inline-flex h-7 items-center gap-1.5 rounded-md border border-slate-200 bg-slate-50 px-2 text-[11px] font-medium text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-900"
                title="Keyboard shortcuts"
            >
                <Keyboard className="size-3.5 text-slate-500" />
                <span>Shortcuts</span>
            </button>

            {open ? (
                <div className="absolute bottom-full left-0 z-40 mb-2 w-60 rounded-xl border border-slate-200 bg-white p-3 shadow-lg">
                    <p className="mb-2 text-[10px] font-bold tracking-wider text-slate-400 uppercase">
                        Keyboard shortcuts
                    </p>
                    <ul className="space-y-1.5 text-xs">
                        {SHORTCUT_ITEMS.map((item) => (
                            <li
                                key={item.keys}
                                className="flex items-center justify-between gap-2"
                            >
                                <span className="text-slate-600">
                                    {item.label}
                                </span>
                                <kbd className="rounded border border-slate-200 bg-slate-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-slate-700">
                                    {item.keys}
                                </kbd>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
        </div>
    );
}
