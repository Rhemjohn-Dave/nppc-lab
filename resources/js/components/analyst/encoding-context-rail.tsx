import ClientFacilityEditor from '@/components/analyst/client-facility-editor';
import ReportDateEditor from '@/components/analyst/report-date-editor';
import ResultFactEditor from '@/components/analyst/result-fact-editor';
import SampleCodeEditor from '@/components/analyst/sample-code-editor';
import SampleDescriptionEditor from '@/components/analyst/sample-description-editor';
import type { AnalystTask, SampleSummary } from '@/components/analyst/types';
import { cn } from '@/lib/utils';
import { TriangleAlert, X } from 'lucide-react';

type Props = {
    job: AnalystTask['job_order'];
    active: AnalystTask | null;
    sample: SampleSummary | null;
    sampleLabel: string | null;
    checklist?: AnalystTask[];
    onFocusTask?: (task: AnalystTask) => void;
    onClose?: () => void;
    className?: string;
};

function IdentityTile({
    label,
    value,
}: {
    label: string;
    value: string | null | undefined;
}) {
    if (!value?.trim()) {
        return null;
    }

    return (
        <div className="min-w-0 rounded-lg border border-slate-200/80 bg-slate-50/80 px-3 py-2">
            <span className="block text-[10px] font-semibold tracking-wider text-slate-500 uppercase">
                {label}
            </span>
            <p className="mt-0.5 break-words text-[13px] leading-snug font-semibold text-slate-900">
                {value}
            </p>
        </div>
    );
}

export default function EncodingContextRail({
    job,
    active,
    sample,
    sampleLabel,
    onClose,
    className,
}: Props) {
    const controlCode =
        active?.control_number?.trim() ||
        sample?.control_number?.trim() ||
        sample?.sample_code?.trim() ||
        null;
    const matrix =
        sample?.matrix?.trim() || job.classification?.trim() || null;
    const showCustody = Boolean(
        job.received_at?.trim() || job.sample_storage_temp?.trim(),
    );

    return (
        <aside
            className={cn(
                'flex w-[320px] shrink-0 flex-col border-l border-slate-200 bg-white xl:w-[340px]',
                className,
            )}
        >
            <div className="flex items-center justify-between border-b border-slate-100 px-4 py-3">
                <h3 className="text-[11px] font-bold tracking-wider text-slate-700 uppercase">
                    Sample specimen log
                </h3>
                {onClose ? (
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close specimen log"
                        className="rounded-md p-1 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-700"
                    >
                        <X className="size-4" />
                    </button>
                ) : null}
            </div>

            <div className="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain p-4 [scrollbar-gutter:stable]">
                {/* Group A: Specimen Identity */}
                <section className="space-y-2">
                    <p className="text-[10px] font-bold tracking-wider text-slate-500 uppercase">
                        Specimen identity
                    </p>
                    <div className="grid grid-cols-2 gap-2">
                        <IdentityTile label="Control code" value={controlCode} />
                        <IdentityTile label="Matrix" value={matrix} />
                    </div>
                    {sample ? (
                        <div className="rounded-lg border border-slate-200/80 bg-slate-50/80 px-3 py-2">
                            <span className="block text-[10px] font-semibold tracking-wider text-slate-500 uppercase">
                                Sample code
                            </span>
                            {sample.can_edit_description ? (
                                <div className="mt-0.5 text-[13px] font-semibold text-slate-900">
                                    <SampleCodeEditor
                                        jobId={job.id}
                                        sample={sample}
                                    />
                                </div>
                            ) : (
                                <p className="mt-0.5 break-words font-mono text-[13px] leading-snug font-semibold text-slate-900">
                                    {sample.sample_code?.trim() || '—'}
                                </p>
                            )}
                        </div>
                    ) : null}
                    <div className="rounded-lg border border-slate-200/80 bg-slate-50/80 px-3 py-2">
                        <span className="block text-[10px] font-semibold tracking-wider text-slate-500 uppercase">
                            Sample description
                        </span>
                        {sample?.can_edit_description ? (
                            <div className="mt-0.5 text-[13px] font-semibold text-slate-900">
                                <SampleDescriptionEditor
                                    jobId={job.id}
                                    sample={sample}
                                    fallback={
                                        sample.description?.trim() || 'Sample'
                                    }
                                />
                            </div>
                        ) : (
                            <p className="mt-0.5 break-words text-[13px] leading-snug font-semibold text-slate-900">
                                {sampleLabel || sample?.description || '—'}
                            </p>
                        )}
                    </div>
                    <ClientFacilityEditor
                        jobId={job.id}
                        companyName={job.company_name}
                        customerName={job.customer_name}
                        canEdit={Boolean(job.can_edit_client_facility)}
                    />
                    {job.sample_storage_temp ? (
                        <IdentityTile
                            label="Storage"
                            value={job.sample_storage_temp}
                        />
                    ) : null}
                </section>

                {/* Group B: Collection & Reporting */}
                {(sample?.id && active?.result_facts?.length) ||
                active?.report_date ? (
                    <section className="space-y-2">
                        <p className="text-[10px] font-bold tracking-wider text-slate-500 uppercase">
                            Collection &amp; reporting
                        </p>
                        <div className="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white px-3">
                            {sample?.id && active?.result_facts?.length
                                ? active.result_facts.map((fact) => (
                                      <div key={fact.key} className="py-2.5">
                                          <ResultFactEditor
                                              jobId={job.id}
                                              sampleId={sample.id!}
                                              formId={
                                                  active.report?.form_id ?? null
                                              }
                                              fact={fact}
                                              canEdit={Boolean(
                                                  active.can_edit_result_facts,
                                              )}
                                          />
                                      </div>
                                  ))
                                : null}
                            {active?.report_date ? (
                                <div className="py-2.5">
                                    <ReportDateEditor
                                        jobId={job.id}
                                        config={active.report_date}
                                    />
                                </div>
                            ) : null}
                        </div>
                    </section>
                ) : null}

                {showCustody ? (
                    <div className="rounded-lg border border-amber-200 bg-amber-50/80 px-3 py-2.5 text-xs text-amber-950">
                        <div className="flex items-center gap-1.5 font-semibold text-amber-900">
                            <TriangleAlert className="size-3.5 shrink-0 text-amber-600" />
                            <span>Receipt / storage</span>
                        </div>
                        <p className="mt-1 break-words text-[11px] leading-relaxed font-medium text-amber-900">
                            {[
                                job.received_at
                                    ? `Received ${job.received_at}`
                                    : null,
                                job.sample_storage_temp
                                    ? `Storage ${job.sample_storage_temp}`
                                    : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </div>
                ) : null}
            </div>
        </aside>
    );
}
