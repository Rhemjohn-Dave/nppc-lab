import EncodingAssayForm from '@/components/analyst/encoding-assay-form';
import EncodingAssayTabs from '@/components/analyst/encoding-assay-tabs';
import EncodingContextRail from '@/components/analyst/encoding-context-rail';
import EncodingSampleTable from '@/components/analyst/encoding-sample-table';
import EncodingShortcutStrip from '@/components/analyst/encoding-shortcut-strip';
import EncodingWorkbenchHeader from '@/components/analyst/encoding-workbench-header';
import type {
    AnalystTask,
    Consolidation,
    ReleasedPrint,
    SampleSummary,
} from '@/components/analyst/types';
import {
    groupTasksBySample,
    hasEncodedResult,
    jobProgress,
} from '@/components/analyst/types';
import { Button } from '@/components/ui/button';
import { useSidebar } from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';
import {
    ArrowRight,
    ChevronLeft,
    FileText,
    PanelRight,
    Send,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useMemo, useState } from 'react';

type FormData = {
    performed_at: string;
    result_value: string;
    result_raw: string;
    result_finish: string;
    result_pass_fail: string;
    result_measurement: string;
    result_unit: string;
    result_remarks: string;
    result_remarks_raw: string;
    result_remarks_finish: string;
    result_method: string;
    accreditation_footnote: string;
};

type FormErrors = Partial<Record<keyof FormData | 'analysis', string>>;

type Props = {
    job: AnalystTask['job_order'];
    tasks: AnalystTask[];
    active: AnalystTask | null;
    consolidation?: Consolidation;
    releasedPrint?: ReleasedPrint;
    formData: FormData;
    formErrors: FormErrors;
    formProcessing: boolean;
    draftSaving?: boolean;
    formDirty: boolean;
    readOnly: boolean;
    canEditPerformedAt?: boolean;
    performedAtSaving?: boolean;
    onSavePerformedAt?: () => void;
    saveStateLabel: string;
    analysisError?: string | null;
    sendGateError?: string | null;
    sendSuccessNote?: string | null;
    queuePendingCount?: number;
    focusPosition?: { index: number; total: number } | null;
    canGoPrev?: boolean;
    canGoNext?: boolean;
    onBackToQueue?: () => void;
    onBackToSamples?: () => void;
    onPrevJob?: () => void;
    onNextJob?: () => void;
    onFocusTask: (task: AnalystTask) => void;
    onFieldChange: (key: keyof FormData, value: string) => void;
    onFieldsPatch?: (patch: Partial<FormData>) => void;
    onSaveDraft: () => void;
    onRequestComplete: (event: FormEvent) => void;
    onPreview: (url: string) => void;
    onSendToHead: (jobId: number, sampleId?: number | null) => void;
    onEditSignatories?: (jobId: number) => void;
    onEditFooter?: (jobId: number) => void;
};

function isTypingTarget(target: EventTarget | null): boolean {
    const el = target as HTMLElement | null;
    const tag = el?.tagName?.toLowerCase();
    return (
        tag === 'input' ||
        tag === 'textarea' ||
        tag === 'select' ||
        Boolean(el?.isContentEditable)
    );
}

export default function AnalystEncodingStudio({
    job,
    tasks,
    active,
    consolidation,
    releasedPrint,
    formData,
    formErrors,
    formProcessing,
    draftSaving = false,
    formDirty,
    readOnly,
    canEditPerformedAt = false,
    performedAtSaving = false,
    onSavePerformedAt,
    saveStateLabel,
    analysisError,
    sendGateError = null,
    sendSuccessNote = null,
    queuePendingCount = 0,
    focusPosition = null,
    canGoPrev = false,
    canGoNext = false,
    onBackToQueue,
    onBackToSamples,
    onPrevJob,
    onNextJob,
    onFocusTask,
    onFieldChange,
    onFieldsPatch,
    onSaveDraft,
    onRequestComplete,
    onPreview,
    onSendToHead,
    onEditSignatories,
    onEditFooter,
}: Props) {
    const { setOpen: setSidebarOpen, open: sidebarOpen } = useSidebar();
    const [distractionFree, setDistractionFree] = useState(false);
    const [specimenOpen, setSpecimenOpen] = useState(() => {
        if (typeof window === 'undefined') {
            return false;
        }
        const saved = window.localStorage.getItem('nppc.analyst.specimenOpen');
        if (saved !== null) {
            return saved === '1';
        }
        return window.innerWidth >= 1440;
    });
    const toggleSpecimenOpen = () => {
        setSpecimenOpen((prev) => {
            const next = !prev;
            try {
                window.localStorage.setItem(
                    'nppc.analyst.specimenOpen',
                    next ? '1' : '0',
                );
            } catch {
                // ignore storage errors
            }
            return next;
        });
    };
    const [sidebarBeforeFocus, setSidebarBeforeFocus] = useState<
        boolean | null
    >(null);

    const progress = jobProgress(tasks);
    const hasReturned = tasks.some((t) => t.status === 'returned');
    const isCompletedLine = active?.status === 'completed';
    const reviewNotes = (
        job.review_notes ||
        consolidation?.review_notes ||
        ''
    ).trim();

    const activeSheetFooter = useMemo(() => {
        const sampleId = active?.sample_id ?? null;
        const formId = active?.report?.form_id ?? null;
        const sample = consolidation?.samples?.find((row) =>
            sampleId == null
                ? false
                : Number(row.id) === Number(sampleId),
        );
        const reportFooter =
            sample?.reports?.find((report) =>
                formId == null
                    ? Boolean(report.footer)
                    : Number(report.form_id) === Number(formId),
            )?.footer ??
            sample?.reports?.find((report) => report.footer)?.footer ??
            null;

        return (
            reportFooter ??
            active?.report?.footer ??
            consolidation?.footer ??
            releasedPrint?.footer ??
            null
        );
    }, [active, consolidation, releasedPrint]);

    const canEditFooter = Boolean(activeSheetFooter?.can_edit);
    const atmosphereComplete = Boolean(
        activeSheetFooter?.atmosphere_complete ?? true,
    );
    const requiresAtmosphere = Boolean(
        activeSheetFooter?.requires_atmosphere,
    );
    const testReportComplete = Boolean(
        activeSheetFooter?.test_report_complete ?? true,
    );
    const requiresTestReport = Boolean(
        activeSheetFooter?.requires_test_report,
    );
    const fieldDataComplete = Boolean(
        activeSheetFooter?.field_data_complete ?? true,
    );
    const requiresFieldData = Boolean(
        activeSheetFooter?.requires_field_data,
    );
    const encodeBlockedByLabConditions =
        (requiresAtmosphere && !atmosphereComplete) ||
        (requiresTestReport && !testReportComplete) ||
        (requiresFieldData && !fieldDataComplete);
    const canEditSignatories = Boolean(
        consolidation?.signatory?.can_edit ||
            releasedPrint?.signatory?.can_edit,
    );

    const sampleGroups = useMemo(() => groupTasksBySample(tasks), [tasks]);
    const isMultiSample = sampleGroups.length >= 2;
    /** Multi-sample JOs list samples first; encode only after Open sample. */
    const showingSampleList = isMultiSample && active == null;

    const activeSampleGroup = useMemo(() => {
        if (sampleGroups.length === 0) {
            return null;
        }
        if (!active) {
            return isMultiSample ? null : sampleGroups[0];
        }
        const sampleId = active.sample_id ?? null;
        return (
            sampleGroups.find((g) =>
                sampleId == null
                    ? g.sample_id == null
                    : g.sample_id === sampleId,
            ) ?? (isMultiSample ? null : sampleGroups[0])
        );
    }, [sampleGroups, active, isMultiSample]);

    const checklist = activeSampleGroup?.tasks ?? (isMultiSample ? [] : tasks);

    const activeSample: SampleSummary | null = useMemo(() => {
        const id = active?.sample_id ?? activeSampleGroup?.sample_id ?? null;
        if (id == null) {
            return job.samples?.[0] ?? null;
        }
        return (
            job.samples?.find((s) => Number(s.id) === Number(id)) ?? null
        );
    }, [active, activeSampleGroup, job.samples]);

    const activeSampleId =
        active?.sample_id ?? activeSampleGroup?.sample_id ?? null;
    const activeConsolidationSample = consolidation?.samples?.find(
        (sample) => Number(sample.id) === Number(activeSampleId),
    );
    const activeReleasedSample = releasedPrint?.samples?.find(
        (sample) => Number(sample.id) === Number(activeSampleId),
    );
    // Active-sample readiness (ignore other samples on the JO).
    const sampleFullyEncoded =
        checklist.length > 0 &&
        checklist.every(
            (task) =>
                task.is_sample_preparation === true ||
                hasEncodedResult(task) ||
                task.status === 'completed',
        );
    const sampleFullyCompleted =
        checklist.length > 0 &&
        checklist.every(
            (task) =>
                task.is_sample_preparation === true ||
                task.status === 'completed',
        );
    const activeFormId = active?.report?.form_id ?? null;
    const activeReportRow =
        activeFormId != null
            ? activeConsolidationSample?.reports?.find(
                  (row) => Number(row.form_id) === Number(activeFormId),
              )
            : null;
    const sheetAlreadyAtHead = Boolean(
        activeReleasedSample?.released ||
            activeReportRow?.submitted ||
            (activeFormId == null &&
                (activeConsolidationSample?.submitted ||
                    activeSample?.submitted_for_review)),
    );
    const canSend = Boolean(
        !sheetAlreadyAtHead &&
            (activeReportRow?.can_submit ||
                activeConsolidationSample?.can_submit ||
                consolidation?.unscoped_can_submit ||
                (activeFormId == null &&
                    (consolidation?.can_submit || sampleFullyCompleted))),
    );
    const taskPreviewQuery = (() => {
        const params = new URLSearchParams();
        if (activeSampleId != null) {
            params.set('sample_id', String(activeSampleId));
        }
        if (activeFormId != null) {
            params.set('form_id', String(activeFormId));
        }
        const query = params.toString();

        return query ? `?${query}` : '';
    })();
    // Prefer the active result sheet URL — never fall back to a sibling sheet's ready preview.
    const sheetScopedPreviewUrl =
        activeSampleId != null || activeFormId != null
            ? `/analyst/job-orders/${job.id}/result-report${taskPreviewQuery}`
            : null;
    const previewUrl =
        activeReportRow?.preview_url ||
        (activeFormId != null ? sheetScopedPreviewUrl : null) ||
        (activeSampleId != null && activeFormId == null
            ? activeReleasedSample?.preview_url || sheetScopedPreviewUrl
            : null) ||
        (activeFormId == null
            ? releasedPrint?.preview_url ||
              (tasks[0]
                  ? `/analyst/job-orders/${job.id}/result-report${taskPreviewQuery}`
                  : null)
            : null);
    const previewMissing = (
        activeReportRow?.missing ??
        active?.report?.missing ??
        []
    ).filter((name) => name.trim() !== '');
    // Gate on the active sheet only — a finished sibling form must not enable Preview here.
    const canPreview = Boolean(
        previewUrl &&
            (activeReportRow
                ? activeReportRow.can_preview ||
                  activeReportRow.submitted ||
                  activeReleasedSample?.released
                : active?.report?.can_preview ||
                  sampleFullyCompleted ||
                  sheetAlreadyAtHead ||
                  activeReleasedSample?.released ||
                  releasedPrint?.can_preview),
    );
    const previewDisabledTitle =
        previewMissing.length > 0
            ? `Still need: ${previewMissing.join(', ')}`
            : active?.report?.message?.trim() ||
              'Encode all tests on this result sheet to preview';

    const sampleLabel = (() => {
        if (!active && showingSampleList) {
            return null;
        }
        const control =
            active?.control_number?.trim() ||
            activeSampleGroup?.control_number?.trim() ||
            activeSample?.control_number?.trim() ||
            null;
        const name =
            active?.sample_label?.trim() ||
            activeSampleGroup?.label ||
            activeSample?.description ||
            null;
        if (control && name && !name.startsWith(control)) {
            return `${control} · ${name}`;
        }
        return name || control;
    })();

    const activeIndex = checklist.findIndex((t) => t.id === active?.id);
    const nextAssay =
        activeIndex >= 0 && activeIndex < checklist.length - 1
            ? checklist[activeIndex + 1]
            : null;

    function applyDistractionFree(next: boolean) {
        setDistractionFree(next);
        if (next) {
            setTabletRailOpen(false);
            setSidebarBeforeFocus(sidebarOpen);
            setSidebarOpen(false);
        } else if (sidebarBeforeFocus !== null) {
            setSidebarOpen(sidebarBeforeFocus);
            setSidebarBeforeFocus(null);
        } else {
            setSidebarOpen(true);
        }
    }

    useEffect(() => {
        function onKeyDown(event: KeyboardEvent) {
            if (document.querySelector('[data-slot="dialog-content"]')) {
                return;
            }

            if (event.altKey && event.key.toLowerCase() === 'f') {
                event.preventDefault();
                setDistractionFree((current) => {
                    const next = !current;
                    if (next) {
                        setTabletRailOpen(false);
                        setSidebarBeforeFocus(sidebarOpen);
                        setSidebarOpen(false);
                    } else {
                        setSidebarOpen(true);
                        setSidebarBeforeFocus(null);
                    }
                    return next;
                });
                return;
            }

            if (isTypingTarget(event.target)) {
                return;
            }

            if (
                (event.ctrlKey || event.metaKey) &&
                event.key.toLowerCase() === 's'
            ) {
                event.preventDefault();
                if (!readOnly && !isCompletedLine) {
                    onSaveDraft();
                }
                return;
            }

            if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
                event.preventDefault();
                if (!readOnly && active) {
                    const formEl = document.getElementById(
                        'analyst-encoding-form',
                    ) as HTMLFormElement | null;
                    formEl?.requestSubmit();
                }
                return;
            }

            if (
                !readOnly &&
                active?.requires_pass_fail === true &&
                formData.performed_at.trim()
            ) {
                if (event.key.toLowerCase() === 'p') {
                    event.preventDefault();
                    onFieldChange('result_pass_fail', 'Passed');
                    return;
                }
                if (event.key.toLowerCase() === 'f') {
                    event.preventDefault();
                    onFieldChange('result_pass_fail', 'Failed');
                    return;
                }
            }

            if (event.altKey && /^[1-9]$/.test(event.key)) {
                const index = Number(event.key) - 1;
                const task = checklist[index];
                if (task) {
                    event.preventDefault();
                    onFocusTask(task);
                }
            }
        }

        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        readOnly,
        isCompletedLine,
        active,
        formData.performed_at,
        checklist,
        sidebarOpen,
        onSaveDraft,
        onFieldChange,
        onFocusTask,
    ]);

    return (
        <main className="flex h-full min-h-0 min-w-0 w-full flex-1 flex-col overflow-hidden bg-nppc-page">
            <EncodingWorkbenchHeader
                referenceNo={job.reference_no}
                classification={job.classification}
                sampleLabel={sampleLabel}
                customerName={
                    job.company_name?.trim() || job.customer_name
                }
                statusLabel={job.status_label}
                receivedAt={job.received_at}
                queuePendingCount={queuePendingCount}
                saveStateLabel={saveStateLabel}
                focusPosition={focusPosition}
                canGoPrev={canGoPrev}
                canGoNext={canGoNext}
                distractionFree={distractionFree}
                hasReturned={hasReturned}
                specimenOpen={specimenOpen}
                onToggleSpecimen={
                    !showingSampleList ? toggleSpecimenOpen : undefined
                }
                onBackToQueue={onBackToQueue}
                onPrevJob={onPrevJob}
                onNextJob={onNextJob}
                onToggleDistractionFree={() =>
                    applyDistractionFree(!distractionFree)
                }
            />

            {showingSampleList ? (
                <EncodingSampleTable
                    groups={sampleGroups}
                    jobSamples={job.samples}
                    consolidationSamples={consolidation?.samples}
                    onOpenSample={onFocusTask}
                />
            ) : null}

            {!showingSampleList && isMultiSample && onBackToSamples ? (
                <div className="flex h-9 shrink-0 items-center gap-2 border-b border-slate-200 bg-white px-3 sm:px-4">
                    <button
                        type="button"
                        onClick={onBackToSamples}
                        className="inline-flex h-7 shrink-0 items-center gap-1 rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700 transition-colors hover:bg-slate-200 sm:text-xs"
                    >
                        <ChevronLeft className="size-3.5" />
                        Back to samples
                    </button>
                    {sampleLabel ? (
                        <>
                            <span className="text-slate-300">·</span>
                            <span className="min-w-0 truncate text-xs font-medium text-slate-700">
                                {sampleLabel}
                            </span>
                        </>
                    ) : null}
                </div>
            ) : null}

            {!showingSampleList ? (
                <EncodingAssayTabs
                    tasks={checklist}
                    activeId={active?.id ?? null}
                    onFocusTask={onFocusTask}
                    variant="bar"
                />
            ) : null}

            {!showingSampleList && hasReturned && reviewNotes ? (
                <div className="shrink-0 border-b border-rose-100 bg-rose-50 px-3 py-1.5 text-xs text-rose-950 sm:px-4">
                    <span className="font-bold">QA return · </span>
                    <span className="whitespace-pre-wrap">{reviewNotes}</span>
                </div>
            ) : null}

            {showingSampleList ? null : (
            <form
                id="analyst-encoding-form"
                className="flex min-h-0 flex-1 flex-col overflow-hidden"
                onSubmit={onRequestComplete}
            >
                <div className="relative flex min-h-0 flex-1 overflow-hidden">
                    {/* Left unified test rail (desktop) */}
                    {!distractionFree ? (
                        <EncodingAssayTabs
                            tasks={checklist}
                            activeId={active?.id ?? null}
                            onFocusTask={onFocusTask}
                            variant="rail"
                        />
                    ) : null}

                    {/* Main assay column — sole primary scroller */}
                    <div className="nppc-scroll-sidebar min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6 sm:py-5">
                        <div className="mx-auto flex w-full max-w-4xl min-w-0 flex-col gap-4">
                            {active ? (
                                <section className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
                                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50/70 px-5 py-3">
                                        <div className="flex min-w-0 items-center gap-2">
                                            <span className="flex size-5 shrink-0 items-center justify-center rounded-md bg-nppc-900 text-[11px] font-bold text-white">
                                                {Math.max(activeIndex, 0) + 1}
                                </span>
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <h2 className="truncate text-sm font-bold tracking-tight text-slate-900">
                                                        {active.name}
                                                    </h2>
                                                    {active.category_label ? (
                                                        <span className="rounded border border-indigo-200 bg-indigo-50 px-1.5 py-px text-[10px] font-medium text-indigo-800">
                                                            {
                                                                active.category_label
                                                            }
                                </span>
                                                    ) : null}
                                                </div>
                                                {sampleLabel ||
                                                job.classification ? (
                                                    <p className="mt-0.5 truncate text-[11px] text-slate-500">
                                                        {[
                                                            sampleLabel,
                                                            job.classification
                                                                ? `Matrix: ${job.classification}`
                                                                : null,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </p>
                                                ) : null}
                                            </div>
                            </div>
                                        <div className="flex shrink-0 items-center gap-1.5">
                                            <span
                                                className={cn(
                                                    'inline-flex items-center gap-1.5 rounded border px-2 py-0.5 text-[11px] font-medium',
                                                    isCompletedLine
                                                        ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                                        : hasReturned
                                                          ? 'border-rose-200 bg-rose-50 text-rose-800'
                                                          : 'border-amber-200 bg-amber-50 text-amber-900',
                                                )}
                                            >
                                                <span
                                                    className={cn(
                                                        'size-1.5 rounded-full',
                                                        isCompletedLine
                                                            ? 'bg-emerald-500'
                                                            : 'bg-amber-500',
                                                    )}
                                                />
                                                {isCompletedLine
                                                    ? 'Completed'
                                                    : readOnly
                                                      ? 'View only'
                                                      : 'Editing'}
                                </span>
                            </div>
                                    </div>

                                    <div className="p-3.5 sm:p-4">
                                        {encodeBlockedByLabConditions ? (
                                            <div className="mb-2.5 rounded-md border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-xs text-amber-950">
                                                <p className="font-semibold">
                                                    Lab conditions required
                                                </p>
                                                <p className="mt-0.5">
                                                    {requiresAtmosphere &&
                                                    !atmosphereComplete
                                                        ? 'Enter temperature, humidity, and Test Report #'
                                                        : null}
                                                    {requiresTestReport &&
                                                    !testReportComplete
                                                        ? 'Enter the Test Report #'
                                                        : null}
                                                    {requiresAtmosphere &&
                                                    !atmosphereComplete &&
                                                    requiresFieldData &&
                                                    !fieldDataComplete
                                                        ? ' and FIELD DATA'
                                                        : null}
                                                    {!(
                                                        requiresAtmosphere &&
                                                        !atmosphereComplete
                                                    ) &&
                                                    !(
                                                        requiresTestReport &&
                                                        !testReportComplete
                                                    ) &&
                                                    requiresFieldData &&
                                                    !fieldDataComplete
                                                        ? 'Enter FIELD DATA (temperature, DO, time of sampling)'
                                                        : null}{' '}
                                                    before encoding dates and
                                                    results.
                                                    {canEditFooter &&
                                                    onEditFooter ? (
                                                        <>
                                                            {' '}
                                                            <button
                                                                type="button"
                                                                className="font-semibold underline"
                                                                onClick={() =>
                                                                    onEditFooter(
                                                                        job.id,
                                                                    )
                                                                }
                                                            >
                                                                Open Lab
                                                                conditions
                                                            </button>
                                                        </>
                                                    ) : null}
                                                </p>
                                            </div>
                                        ) : null}
                                        {active.status === 'returned' &&
                                        reviewNotes ? (
                                            <div className="mb-2.5 rounded-md border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-xs text-amber-950">
                                                <p className="font-semibold">
                                                    Result returned
                                                </p>
                                                <p className="mt-0.5 whitespace-pre-wrap">
                                                    {reviewNotes}
                                                </p>
                                            </div>
                                        ) : null}
                                        <EncodingAssayForm
                                            task={active}
                                            formData={formData}
                                            formErrors={formErrors}
                                            readOnly={
                                                readOnly ||
                                                encodeBlockedByLabConditions
                                            }
                                            canEditPerformedAt={
                                                canEditPerformedAt
                                            }
                                            performedAtSaving={
                                                performedAtSaving
                                            }
                                            onSavePerformedAt={
                                                onSavePerformedAt
                                            }
                                            analysisError={analysisError}
                                            onFieldChange={onFieldChange}
                                            onFieldsPatch={onFieldsPatch}
                                        />
                                    </div>
                                </section>
                            ) : (
                                <div className="rounded-lg border border-slate-200 bg-white p-6 text-center text-sm text-slate-500 shadow-xs">
                                    Select a test to begin encoding.
                                </div>
                            )}

                            {/* Mobile: sample + checklist in the same scroller */}
                            {!distractionFree ? (
                                <div className="md:hidden">
                                    <EncodingContextRail
                                        job={job}
                                        active={active}
                                        sample={activeSample}
                                        sampleLabel={sampleLabel}
                                        checklist={checklist}
                                        onFocusTask={onFocusTask}
                                        className="w-full border-l-0 border-t"
                                    />
                                </div>
                            ) : null}
                        </div>
                    </div>

                    {/* Collapsible Sample Specimen Log rail (desktop) */}
                    {!distractionFree && specimenOpen ? (
                        <EncodingContextRail
                            job={job}
                            active={active}
                            sample={activeSample}
                            sampleLabel={sampleLabel}
                            onClose={toggleSpecimenOpen}
                            className="hidden xl:flex"
                        />
                    ) : null}

                    {/* Collapsible overlay drawer on medium viewports */}
                    {!distractionFree && specimenOpen ? (
                        <>
                            <button
                                type="button"
                                aria-label="Close sample panel"
                                className="absolute inset-0 z-10 bg-slate-900/20 md:block xl:hidden"
                                onClick={toggleSpecimenOpen}
                            />
                            <EncodingContextRail
                                job={job}
                                active={active}
                                sample={activeSample}
                                sampleLabel={sampleLabel}
                                onClose={toggleSpecimenOpen}
                                className="absolute inset-y-0 right-0 z-20 flex shadow-lg md:flex xl:hidden"
                            />
                        </>
                    ) : null}
                </div>

                <footer className="relative z-30 flex h-14 shrink-0 items-center justify-between gap-3 border-t border-slate-200 bg-white px-3 shadow-[0_-2px_8px_rgba(0,0,0,0.06)] sm:h-15 sm:px-4">
                    <div className="flex min-w-0 items-center gap-2.5">
                        <div
                            className={cn(
                                'flex size-7 shrink-0 items-center justify-center rounded-full border text-[11px] font-bold',
                                progress.percent === 100
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                                    : 'border-slate-200 bg-slate-50 text-slate-600',
                            )}
                        >
                            {progress.done}/{progress.total}
                        </div>
                        <div className="min-w-0">
                            <p className="truncate text-xs font-semibold text-slate-900">
                                {progress.done} / {progress.total} Tests
                                Validated
                            </p>
                            <p className="truncate text-[10px] text-emerald-700">
                                {formDirty
                                    ? '● Unsaved changes'
                                    : draftSaving
                                      ? '● Saving draft…'
                                      : `● ${saveStateLabel}`}
                            </p>
                        </div>
                        <EncodingShortcutStrip />
                    </div>

                    <div className="hidden min-w-0 items-center gap-2 text-[11px] text-slate-500 md:flex">
                        {active ? (
                            <span className="truncate rounded bg-slate-100 px-2 py-0.5 font-medium text-slate-700">
                                Current: {active.name}
                            </span>
                        ) : null}
                        {nextAssay ? (
                            <>
                                <ArrowRight className="size-3 shrink-0 text-slate-400" />
                                <span className="truncate text-slate-400">
                                    {nextAssay.name}
                                </span>
                            </>
                        ) : null}
                    </div>

                    <div className="flex shrink-0 flex-wrap items-center justify-end gap-1.5">
                        {previewUrl ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-9 gap-1 border-slate-200 text-xs shadow-xs"
                                disabled={!canPreview}
                                title={
                                    canPreview
                                        ? 'Preview result form for this sheet'
                                        : previewDisabledTitle
                                }
                                onClick={() => {
                                    if (canPreview) {
                                        onPreview(previewUrl);
                                    }
                                }}
                            >
                                <FileText className="size-3.5" />
                                <span className="hidden sm:inline">Preview</span>
                            </Button>
                        ) : null}
                        {active &&
                        !readOnly &&
                        !encodeBlockedByLabConditions &&
                        !isCompletedLine ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-9 border-slate-200 text-xs font-medium shadow-xs"
                                disabled={formProcessing || draftSaving}
                                onClick={onSaveDraft}
                            >
                                {draftSaving ? 'Saving…' : 'Save Draft'}
                            </Button>
                        ) : null}
                        {canEditFooter && onEditFooter ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-9 border-slate-200 text-xs shadow-xs"
                                onClick={() => onEditFooter(job.id)}
                            >
                                Lab conditions
                            </Button>
                        ) : null}
                        {canEditSignatories && onEditSignatories ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-9 border-slate-200 text-xs shadow-xs"
                                onClick={() => onEditSignatories(job.id)}
                            >
                                Signatories
                            </Button>
                        ) : null}
                        {active && !readOnly && !encodeBlockedByLabConditions ? (
                            <Button
                                type="submit"
                                size="sm"
                                disabled={formProcessing}
                                className="h-9 gap-1 bg-nppc-900 px-3 text-xs font-semibold shadow-sm hover:bg-nppc-700"
                            >
                                {formProcessing
                                    ? 'Saving…'
                                    : isCompletedLine
                                      ? 'Save changes'
                                      : 'Save & Complete'}
                                {!formProcessing && !isCompletedLine ? (
                                    <ArrowRight className="size-3.5" />
                                ) : null}
                            </Button>
                        ) : null}
                        {sampleFullyEncoded ||
                        sampleFullyCompleted ||
                        canSend ||
                        sheetAlreadyAtHead ? (
                            <div className="flex flex-col items-end gap-1">
                                {sendGateError ? (
                                    <p
                                        className="max-w-xs text-right text-[11px] font-medium text-rose-700"
                                        role="alert"
                                    >
                                        {sendGateError}
                                    </p>
                                ) : null}
                                {sendSuccessNote ? (
                                    <p
                                        className="max-w-xs text-right text-[11px] font-medium text-emerald-700"
                                        role="status"
                                    >
                                        {sendSuccessNote}
                                    </p>
                                ) : null}
                                {sheetAlreadyAtHead && !canSend ? (
                                    <p className="max-w-xs text-right text-[11px] font-medium text-emerald-800">
                                        This sample is already with Head.
                                    </p>
                                ) : (
                                    <Button
                                        type="button"
                                        size="sm"
                                        className="h-9 gap-1 bg-nppc-900 text-xs font-semibold hover:bg-nppc-700"
                                        disabled={!canSend}
                                        title={
                                            canSend
                                                ? 'Send this sample to Head for release'
                                                : 'Save & Complete every test on this sample first'
                                        }
                                        onClick={() => {
                                            if (canSend) {
                                                onSendToHead(
                                                    job.id,
                                                    activeSampleId,
                                                );
                                            }
                                        }}
                                    >
                                        {hasReturned
                                            ? 'Resubmit sample'
                                            : activeSampleId != null &&
                                                (sampleGroups.length > 1 ||
                                                    (consolidation?.samples
                                                        ?.length ?? 0) > 1)
                                              ? 'Send sample to Head'
                                              : 'Send to Head'}
                                        <Send className="size-3.5" />
                                    </Button>
                                )}
                            </div>
                        ) : null}
                    </div>
                </footer>
            </form>
            )}
        </main>
    );
}
