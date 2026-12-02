import type { AnalystTask } from '@/components/analyst/types';
import { hasEncodedResult } from '@/components/analyst/types';
import { cn } from '@/lib/utils';

type Props = {
    tasks: AnalystTask[];
    activeId: number | null;
    onFocusTask: (task: AnalystTask) => void;
    variant?: 'rail' | 'bar';
};

function tabMeta(task: AnalystTask, active: boolean) {
    if (active) {
        return { label: 'Active', className: 'bg-nppc-900 text-white' };
    }
    if (task.status === 'completed') {
        return { label: 'Done', className: 'bg-emerald-50 text-emerald-800' };
    }
    if (task.status === 'returned') {
        return { label: 'Revise', className: 'bg-rose-50 text-rose-800' };
    }
    if (hasEncodedResult(task)) {
        return { label: 'Encoded', className: 'bg-sky-50 text-sky-800' };
    }
    return { label: 'Pending', className: 'bg-slate-100 text-slate-500' };
}

export default function EncodingAssayTabs({
    tasks,
    activeId,
    onFocusTask,
    variant = 'rail',
}: Props) {
    const done = tasks.filter((t) => t.status === 'completed').length;
    const encoded = tasks.filter((t) => hasEncodedResult(t)).length;

    if (variant === 'bar') {
        return (
            <div className="flex min-h-10 shrink-0 items-center gap-2 border-b border-slate-200 bg-white px-3 py-1.5 md:hidden">
                <span className="shrink-0 text-[10px] font-bold tracking-wider text-slate-400 uppercase">
                    Tests ({encoded}/{tasks.length})
                </span>
                <div className="flex min-w-0 flex-1 items-center gap-1.5 overflow-x-auto overflow-y-hidden py-0.5">
                    {tasks.map((task, index) => {
                        const active = task.id === activeId;
                        const meta = tabMeta(task, active);

                        return (
                            <button
                                key={task.id}
                                type="button"
                                onClick={() => onFocusTask(task)}
                                className={cn(
                                    'flex h-7 shrink-0 items-center gap-1.5 rounded-md border px-2 text-xs transition',
                                    active
                                        ? 'border-nppc-500 bg-nppc-50 font-semibold text-nppc-900'
                                        : 'border-slate-200 bg-white font-medium text-slate-600 hover:bg-slate-50',
                                )}
                            >
                                <span className="max-w-[10rem] truncate">
                                    {index + 1}. {task.name}
                                </span>
                                <span
                                    className={cn(
                                        'rounded px-1 py-px text-[9px] font-bold uppercase',
                                        meta.className,
                                    )}
                                >
                                    {meta.label}
                                </span>
                            </button>
                        );
                    })}
                </div>
            </div>
        );
    }

    const progressPercent =
        tasks.length > 0 ? Math.round((done / tasks.length) * 100) : 0;

    return (
        <aside className="hidden w-60 shrink-0 flex-col border-r border-slate-200 bg-white md:flex xl:w-64">
            <div className="border-b border-slate-100 px-4 py-3">
                <div className="flex items-center justify-between gap-2">
                    <span className="text-[11px] font-bold tracking-wider text-slate-600 uppercase">
                        Tests
                    </span>
                    <span className="rounded-full bg-slate-100 px-2 py-0.5 font-mono text-[10px] font-semibold text-slate-700">
                        {done} of {tasks.length}
                    </span>
                </div>
                <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
                    <div
                        className="h-full rounded-full bg-nppc-900 transition-all duration-300"
                        style={{ width: `${progressPercent}%` }}
                    />
                </div>
            </div>
            <div className="min-h-0 flex-1 space-y-1.5 overflow-y-auto overscroll-contain p-2.5 [scrollbar-gutter:stable]">
                {tasks.map((task, index) => {
                    const active = task.id === activeId;
                    const meta = tabMeta(task, active);
                    const doneTask = task.status === 'completed' && !active;
                    const encodedIdle =
                        !active && !doneTask && hasEncodedResult(task);

                    return (
                        <button
                            key={task.id}
                            type="button"
                            onClick={() => onFocusTask(task)}
                            className={cn(
                                'group relative flex w-full items-start gap-2.5 rounded-lg border px-3 py-2.5 text-left transition',
                                active
                                    ? 'border-nppc-200 bg-nppc-50/90 shadow-xs'
                                    : 'border-transparent bg-transparent hover:border-slate-200 hover:bg-slate-50',
                            )}
                        >
                            {active ? (
                                <span className="absolute inset-y-1.5 left-0 w-1 rounded-r-full bg-nppc-900" />
                            ) : null}
                            <span
                                className={cn(
                                    'mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full text-[10px] font-bold',
                                    active
                                        ? 'bg-nppc-900 text-white'
                                        : doneTask
                                          ? 'bg-emerald-500 text-white'
                                          : encodedIdle
                                            ? 'bg-sky-500 text-white'
                                            : task.status === 'returned'
                                              ? 'bg-rose-500 text-white'
                                              : 'bg-slate-100 text-slate-500',
                                )}
                            >
                                {doneTask ? '✓' : index + 1}
                            </span>
                            <span className="min-w-0 flex-1">
                                <span
                                    className={cn(
                                        'block break-words text-xs leading-snug',
                                        active
                                            ? 'font-semibold text-nppc-950'
                                            : 'font-medium text-slate-700 group-hover:text-slate-900',
                                    )}
                                >
                                    {task.name}
                                </span>
                                <span
                                    className={cn(
                                        'mt-1 inline-block rounded px-1.5 py-px text-[9px] font-bold tracking-wide uppercase',
                                        meta.className,
                                    )}
                                >
                                    {meta.label}
                                </span>
                            </span>
                        </button>
                    );
                })}
            </div>
        </aside>
    );
}
