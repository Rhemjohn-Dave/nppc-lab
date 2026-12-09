import type { SampleSummary } from '@/components/analyst/types';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';
import { useForm } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { useEffect, useState } from 'react';

type Props = {
    jobId: number;
    sample: SampleSummary;
    className?: string;
};

export default function SampleCodeEditor({ jobId, sample, className }: Props) {
    const canEdit = Boolean(sample.can_edit_description && sample.id);
    const [editing, setEditing] = useState(false);
    const savedCode = sample.sample_code?.trim() ?? '';
    const form = useForm({
        sample_code: savedCode,
    });

    useEffect(() => {
        setEditing(false);
        form.setData('sample_code', savedCode);
        form.clearErrors();
        // Reset when the saved sample code changes after a successful save.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sample.id, sample.sample_code]);

    function save(next?: string) {
        const sampleCode = (next ?? form.data.sample_code).trim();
        form.transform(() => ({ sample_code: sampleCode }));
        form.patch(`/analyst/job-orders/${jobId}/samples/${sample.id}`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setEditing(false),
        });
    }

    if (!editing) {
        return (
            <div
                className={cn(
                    'flex min-w-0 items-start justify-between gap-2',
                    className,
                )}
            >
                <p className="min-w-0 font-mono text-sm text-slate-700">
                    {savedCode || '—'}
                </p>
                {canEdit ? (
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-7 shrink-0 text-nppc-800"
                        aria-label={`Edit sample code${savedCode ? ` ${savedCode}` : ''}`}
                        onClick={() => {
                            form.setData('sample_code', savedCode);
                            form.clearErrors();
                            setEditing(true);
                        }}
                    >
                        <Pencil className="size-3.5" />
                    </Button>
                ) : null}
            </div>
        );
    }

    return (
        <div className={cn('space-y-2', className)}>
            <p className="text-[10px] font-bold tracking-wider text-slate-400 uppercase">
                Sample code
            </p>
            <Input
                value={form.data.sample_code}
                maxLength={100}
                autoFocus
                aria-label="Sample code"
                disabled={form.processing}
                onChange={(event) =>
                    form.setData('sample_code', event.target.value)
                }
                onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        save(event.currentTarget.value);
                    }
                }}
            />
            <InputError message={form.errors.sample_code} />
            <div className="flex gap-2">
                <Button
                    type="button"
                    size="sm"
                    disabled={form.processing}
                    onClick={() => save()}
                >
                    Save
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={form.processing}
                    onClick={() => {
                        form.setData('sample_code', savedCode);
                        form.clearErrors();
                        setEditing(false);
                    }}
                >
                    Cancel
                </Button>
            </div>
        </div>
    );
}
