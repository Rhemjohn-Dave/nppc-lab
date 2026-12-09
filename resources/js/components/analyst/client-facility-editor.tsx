import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';
import { useForm } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { useEffect, useState } from 'react';

type Props = {
    jobId: number;
    companyName?: string | null;
    customerName: string;
    canEdit: boolean;
    className?: string;
};

export default function ClientFacilityEditor({
    jobId,
    companyName,
    customerName,
    canEdit,
    className,
}: Props) {
    const [editing, setEditing] = useState(false);
    const savedCompany = companyName?.trim() ?? '';
    const display = savedCompany || customerName.trim() || '—';
    const form = useForm({
        company_name: savedCompany,
    });

    useEffect(() => {
        setEditing(false);
        form.setData('company_name', savedCompany);
        form.clearErrors();
        // Reset when the saved company changes after a successful save.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [jobId, companyName, customerName]);

    function save(next?: string) {
        const company_name = (next ?? form.data.company_name).trim();
        form.transform(() => ({
            company_name: company_name !== '' ? company_name : null,
        }));
        form.patch(`/analyst/job-orders/${jobId}/client-facility`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setEditing(false),
        });
    }

    if (!editing) {
        return (
            <div
                className={cn(
                    'min-w-0 rounded-lg border border-slate-200/80 bg-slate-50/80 px-3 py-2',
                    className,
                )}
            >
                <span className="block text-[10px] font-semibold tracking-wider text-slate-500 uppercase">
                    Client / facility
                </span>
                <div className="mt-0.5 flex min-w-0 items-start justify-between gap-2">
                    <p className="min-w-0 break-words text-[13px] leading-snug font-semibold text-slate-900">
                        {display}
                    </p>
                    {canEdit ? (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-7 shrink-0 text-nppc-800"
                            aria-label={`Edit client / facility for ${display}`}
                            onClick={() => {
                                form.setData('company_name', savedCompany);
                                form.clearErrors();
                                setEditing(true);
                            }}
                        >
                            <Pencil className="size-3.5" />
                        </Button>
                    ) : null}
                </div>
            </div>
        );
    }

    return (
        <div
            className={cn(
                'space-y-2 rounded-lg border border-slate-200/80 bg-slate-50/80 px-3 py-2',
                className,
            )}
        >
            <span className="block text-[10px] font-semibold tracking-wider text-slate-500 uppercase">
                Client / facility
            </span>
            <Input
                value={form.data.company_name}
                maxLength={255}
                autoFocus
                aria-label="Client / facility"
                placeholder={customerName.trim() || 'Facility / organization'}
                disabled={form.processing}
                onChange={(event) =>
                    form.setData('company_name', event.target.value)
                }
                onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        save(event.currentTarget.value);
                    }
                }}
            />
            <InputError message={form.errors.company_name} />
            <p className="text-[11px] text-slate-500">
                Saved as company / facility on the result sheet. Leave blank to
                use the requestor name.
            </p>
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
                        form.setData('company_name', savedCompany);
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
