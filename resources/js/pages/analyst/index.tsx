import AnalystEncodingStudio from '@/components/analyst/analyst-encoding-studio';
import AnalystQueuePanel from '@/components/analyst/analyst-queue-panel';
import CompleteJobOrderDialog from '@/components/analyst/complete-job-order-dialog';
import ResultSheetNotReadyDialog from '@/components/analyst/result-sheet-not-ready-dialog';
import type {
    AnalystTask,
    Consolidation,
    ReleasedPrint,
} from '@/components/analyst/types';
import {
    actionableTasks,
    canWorkTask,
    encodedResultLabel,
    groupTasksBySample,
    summarizeRawFinishResults,
    summarizeResidualChlorineResults,
} from '@/components/analyst/types';
import ConfirmDialog from '@/components/confirm-dialog';
import LimsWorkspace from '@/components/lims/lims-workspace';
import NavigationLoadingShell from '@/components/loading/navigation-loading-shell';
import ResultFooterPanel, {
    type ResultFooterConfig,
} from '@/components/result-footer-dialog';
import ResultReportPreview from '@/components/result-report-preview';
import ResultSignatoryPanel, {
    type ResultSignatoryConfig,
    type ResultSignatoryRow,
} from '@/components/result-signatory-dialog';
import WorkspaceHeader from '@/components/workspace-header';
import { LabQueueRealtime } from '@/hooks/use-lab-queue-realtime';
import { useInertiaNavigation } from '@/hooks/use-inertia-navigation';
import { formatScientificResult } from '@/lib/scientific-result';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import {
    Dialog,
    DialogContent,
} from '@/components/ui/dialog';

type Props = {
    tasks: AnalystTask[];
    consolidations?: Consolidation[];
    releasedPrints?: ReleasedPrint[];
    counts: {
        all: number;
        needs_action?: number;
        returned: number;
        in_progress: number;
        assigned: number;
        ready_to_submit?: number;
        completed: number;
    };
    jobs: {
        from: number | null;
        to: number | null;
        total: number;
        links: Array<{ url: string | null; label: string; active: boolean }>;
    };
    filters: {
        q: string;
        status: string;
        sort?: string;
        day?: string;
    };
};

const LAB_TIMEZONE = 'Asia/Manila';

function labDate(offsetDays = 0): string {
    const date = new Date(Date.now() + offsetDays * 86_400_000);

    return new Intl.DateTimeFormat('en-CA', {
        timeZone: LAB_TIMEZONE,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(date);
}

function formatDay(day: string): string {
    const [year, month, date] = day.split('-').map(Number);

    return new Date(year, month - 1, date).toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
}

function emptyMessage(filters: Props['filters']): {
    title: string;
    body: string;
} {
    if (filters.day) {
        const verb = filters.status === 'completed' ? 'completed' : 'received';

        return {
            title: `No tests ${verb} on ${formatDay(filters.day)}`,
            body: 'Pick another day or choose All days.',
        };
    }

    if (filters.q) {
        return {
            title: 'No matching laboratory tests found',
            body: 'Try searching by Job Order, customer, sample, or test.',
        };
    }

    if (filters.status === 'returned') {
        return {
            title: 'No returned results',
            body: 'Head has not sent any tests back for correction.',
        };
    }

    if (filters.status === 'completed') {
        return {
            title: 'No completed tests yet',
            body: 'Completed results for your assignments will appear here.',
        };
    }

    if (filters.status === 'in_progress') {
        return {
            title: 'Nothing in progress',
            body: 'Drafted or started tests will show up in this filter.',
        };
    }

    if (filters.status === 'ready_to_submit') {
        return {
            title: 'Nothing ready for Head',
            body: 'Fully encoded job orders you can send to Head will appear here.',
        };
    }

    return {
        title: "You're all caught up",
        body: 'There are no laboratory tests requiring your attention.',
    };
}

function firstFocusTask(tasks: AnalystTask[]): AnalystTask | null {
    const open = actionableTasks(tasks);
    return (
        open.find((t) => t.status === 'returned') ??
        open[0] ??
        tasks.find((t) => canWorkTask(t)) ??
        tasks[0] ??
        null
    );
}

function isMultiSampleJob(tasks: AnalystTask[]): boolean {
    return groupTasksBySample(tasks).length >= 2;
}

function setJobQueryParam(jobId: number | null) {
    const url = new URL(window.location.href);
    if (jobId == null) {
        url.searchParams.delete('job');
    } else {
        url.searchParams.set('job', String(jobId));
    }
    window.history.replaceState({}, '', url);
}

export default function AnalystIndex({
    tasks: tasksProp,
    consolidations = [],
    releasedPrints = [],
    counts,
    jobs,
    filters,
}: Props) {
    const { errors } = usePage().props as {
        errors?: Record<string, string>;
    };
    const [tasks, setTasks] = useState(tasksProp);
    const [query, setQuery] = useState(filters.q ?? '');
    const [selectedJobId, setSelectedJobId] = useState<number | null>(null);
    const [active, setActive] = useState<AnalystTask | null>(null);
    /** When true, discard confirm continues by leaving focus for the bench queue. */
    const [pendingBackToQueue, setPendingBackToQueue] = useState(false);
    /** When true, discard confirm continues by returning to the multi-sample list. */
    const [pendingBackToSamples, setPendingBackToSamples] = useState(false);
    const [previewUrl, setPreviewUrl] = useState<string | null>(null);
    const [confirmComplete, setConfirmComplete] = useState(false);
    const [sampleCompletePending, setSampleCompletePending] = useState<{
        jobId: number;
        sampleId: number | null;
        formId: number | null;
    } | null>(null);
    const [sampleCompleteProcessing, setSampleCompleteProcessing] =
        useState(false);
    const [sampleCompleteFallback, setSampleCompleteFallback] = useState(false);
    /** Gaps that block Complete — shown in ResultSheetNotReadyDialog. */
    const [sampleCompleteMissing, setSampleCompleteMissing] = useState<
        string[] | null
    >(null);
    const [discardConfirm, setDiscardConfirm] = useState(false);
    const [pendingTask, setPendingTask] = useState<AnalystTask | null>(null);
    const [pendingJobId, setPendingJobId] = useState<number | null>(null);
    const [savedJustNow, setSavedJustNow] = useState(false);
    const [lastAutosavedAt, setLastAutosavedAt] = useState<Date | null>(null);
    const [draftSaving, setDraftSaving] = useState(false);
    const draftInFlight = useRef(false);
    const pendingAfterDraft = useRef<(() => void) | null>(null);
    const draftTaskIdRef = useRef<number | null>(null);
    const [submitSignatoryJobId, setSubmitSignatoryJobId] = useState<
        number | null
    >(null);
    const [submitSignatorySampleId, setSubmitSignatorySampleId] = useState<
        number | null
    >(null);
    const [submitSignatoryFormId, setSubmitSignatoryFormId] = useState<
        number | null
    >(null);
    const [submitSignatoryError, setSubmitSignatoryError] = useState<
        string | null
    >(null);
    const [submitSignatorySaving, setSubmitSignatorySaving] = useState(false);
    const [editSignatoryJobId, setEditSignatoryJobId] = useState<number | null>(
        null,
    );
    const [editSignatoryError, setEditSignatoryError] = useState<string | null>(
        null,
    );
    const [editSignatorySaving, setEditSignatorySaving] = useState(false);
    const [footerJobId, setFooterJobId] = useState<number | null>(null);
    const [footerSampleId, setFooterSampleId] = useState<number | null>(null);
    const [footerFormId, setFooterFormId] = useState<number | null>(null);
    const [footerContinueSubmit, setFooterContinueSubmit] = useState(false);
    const [footerError, setFooterError] = useState<string | null>(null);
    const [footerSaving, setFooterSaving] = useState(false);
    const [sendGateError, setSendGateError] = useState<string | null>(null);
    const [sendSuccessNote, setSendSuccessNote] = useState<string | null>(null);
    const { isRefreshing } = useInertiaNavigation();
    const form = useForm({
        performed_at: '',
        result_value: '',
        result_raw: '',
        result_finish: '',
        result_chlorinated: '',
        result_pass_fail: '',
        result_measurement: '',
        result_unit: '',
        result_remarks: '',
        result_remarks_raw: '',
        result_remarks_finish: '',
        result_remarks_chlorinated: '',
        result_method: '',
        accreditation_footnote: '',
    });

    const groups = useMemo(() => {
        const map = new Map<
            number,
            { job: AnalystTask['job_order']; tasks: AnalystTask[] }
        >();

        tasks.forEach((task) => {
            const existing = map.get(task.job_order.id);

            if (existing) {
                existing.tasks.push(task);
            } else {
                map.set(task.job_order.id, {
                    job: task.job_order,
                    tasks: [task],
                });
            }
        });

        return Array.from(map.values());
    }, [tasks]);

    const selectedGroup = useMemo(
        () => groups.find((g) => g.job.id === selectedJobId) ?? null,
        [groups, selectedJobId],
    );

    const editableJobStatuses = [
        'in_analysis',
        'pending_review',
        'ready_for_pickup',
    ];
    const jobAllowsEdit = editableJobStatuses.includes(
        active?.job_order.status ?? '',
    );
    const readOnly = !active || !canWorkTask(active) || !jobAllowsEdit;
    const canEditPerformedAt = Boolean(active && canWorkTask(active));
    const [performedAtSaving, setPerformedAtSaving] = useState(false);
    const isCompletedLine = active?.status === 'completed';
    const pauseQueueReload =
        form.isDirty ||
        draftSaving ||
        Boolean(previewUrl) ||
        confirmComplete ||
        sampleCompleteFallback ||
        Boolean(sampleCompletePending) ||
        discardConfirm ||
        Boolean(submitSignatoryJobId) ||
        Boolean(editSignatoryJobId) ||
        Boolean(footerJobId);

    useEffect(() => {
        setTasks(tasksProp);
    }, [tasksProp]);

    useEffect(() => {
        setQuery(filters.q ?? '');
    }, [filters.q]);

    useEffect(() => {
        const trimmed = query.trim();
        const activeQuery = filters.q ?? '';
        const id = window.setTimeout(() => {
            if (trimmed === activeQuery) {
                return;
            }

            applyFilters({ q: trimmed });
        }, 350);

        return () => window.clearTimeout(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query, filters.q, filters.status, filters.sort]);

    // Deep-link ?job= opens focus; otherwise stay on the bench queue (no auto-open).
    useEffect(() => {
        if (groups.length === 0) {
            setSelectedJobId(null);
            setActive(null);
            return;
        }

        const params = new URLSearchParams(window.location.search);
        const jobParam = Number(params.get('job'));
        const fromQuery =
            Number.isFinite(jobParam) && jobParam > 0
                ? groups.find((g) => g.job.id === jobParam)
                : null;

        if (fromQuery) {
            setSelectedJobId(fromQuery.job.id);
            return;
        }

        setSelectedJobId((current) => {
            if (current && groups.some((g) => g.job.id === current)) {
                return current;
            }

            if (current) {
                setJobQueryParam(null);
            }

            return null;
        });
    }, [groups]);

    useEffect(() => {
        if (!selectedGroup) {
            setActive(null);
            return;
        }

        if (form.isDirty) {
            return;
        }

        const refreshed =
            active != null
                ? selectedGroup.tasks.find((t) => t.id === active.id)
                : null;

        if (refreshed) {
            if (
                refreshed.performed_at !== active?.performed_at ||
                refreshed.result_value !== active?.result_value ||
                refreshed.result_raw !== active?.result_raw ||
                refreshed.result_finish !== active?.result_finish ||
                refreshed.result_chlorinated !== active?.result_chlorinated ||
                refreshed.status !== active?.status
            ) {
                loadTaskIntoForm(refreshed);
            } else {
                setActive(refreshed);
            }
            return;
        }

        // Multi-sample: stay on the samples list until the analyst opens a sample.
        if (isMultiSampleJob(selectedGroup.tasks)) {
            setActive(null);
            return;
        }

        const focus = firstFocusTask(selectedGroup.tasks);
        if (focus) {
            loadTaskIntoForm(focus);
        } else {
            setActive(null);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [selectedGroup, tasks]);

    const consolidationsById = useMemo(() => {
        const map = new Map<number, Consolidation>();
        consolidations.forEach((item) => map.set(item.id, item));
        return map;
    }, [consolidations]);

    const releasedById = useMemo(() => {
        const map = new Map<number, ReleasedPrint>();
        releasedPrints.forEach((item) => map.set(item.id, item));
        return map;
    }, [releasedPrints]);

    function applyFilters(next: {
        q?: string;
        status?: string;
        sort?: string;
        day?: string;
    }) {
        const day = next.day ?? filters.day ?? '';

        router.get(
            '/analyst',
            {
                q: next.q ?? query,
                status: next.status ?? filters.status,
                sort: next.sort ?? filters.sort ?? 'needs_action',
                ...(day ? { day } : {}),
            },
            {
                preserveState: true,
                replace: true,
            },
        );
    }

    function loadTaskIntoForm(task: AnalystTask) {
        setActive(task);
        setSavedJustNow(false);
        setConfirmComplete(false);
        setDiscardConfirm(false);
        form.clearErrors();
        const payload = {
            performed_at: task.performed_at ?? '',
            result_value: task.result_value ?? '',
            result_raw: task.result_raw ?? '',
            result_finish: task.result_finish ?? '',
            result_chlorinated: task.result_chlorinated ?? '',
            result_pass_fail: task.result_pass_fail ?? '',
            result_measurement: task.result_measurement ?? '',
            result_unit: task.result_unit ?? '',
            result_remarks: task.result_remarks ?? '',
            result_remarks_raw:
                task.result_remarks_raw ??
                (task.uses_raw_finish ? (task.result_remarks ?? '') : ''),
            result_remarks_finish:
                task.result_remarks_finish ??
                (task.uses_residual_chlorine
                    ? (task.result_remarks ?? '')
                    : ''),
            result_remarks_chlorinated: task.result_remarks_chlorinated ?? '',
            result_method: task.result_method ?? task.procedure_method ?? '',
            accreditation_footnote: task.supports_accreditation_footnote
                ? task.accreditation_footnote === '' ||
                  task.accreditation_footnote == null
                    ? 'none'
                    : task.accreditation_footnote
                : '',
        };
        form.setData(payload);
        form.setDefaults(payload);
    }

    async function savePerformedAtOnly() {
        if (!active || !canEditPerformedAt || performedAtSaving) {
            return;
        }
        const performedAt = form.data.performed_at.trim();
        if (!performedAt) {
            form.setError(
                'performed_at',
                'Enter the date and time this test was performed.',
            );
            return;
        }
        setPerformedAtSaving(true);
        form.clearErrors('performed_at');
        try {
            const token = csrfToken();
            const response = await fetch(
                `/analyst/tasks/${active.id}/performed-at`,
                {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(token ? { 'X-XSRF-TOKEN': token } : {}),
                    },
                    body: JSON.stringify({ performed_at: performedAt }),
                },
            );
            const payload = (await response.json().catch(() => null)) as {
                task?: Partial<AnalystTask> & { id: number };
                synced_task_ids?: number[];
                errors?: Record<string, string[]>;
            } | null;
            if (!response.ok) {
                const msg = payload?.errors?.performed_at?.[0];
                if (msg) {
                    form.setError('performed_at', msg);
                }
                return;
            }
            if (payload?.task) {
                const syncedIds = new Set(payload.synced_task_ids ?? []);
                const syncedPerformedAt = payload.task.performed_at ?? null;
                setTasks((prev) =>
                    prev.map((task) => {
                        if (task.id === payload.task!.id) {
                            return { ...task, ...payload.task };
                        }
                        if (syncedPerformedAt && syncedIds.has(task.id)) {
                            return { ...task, performed_at: syncedPerformedAt };
                        }
                        return task;
                    }),
                );
                setActive((current) =>
                    current?.id === payload.task!.id
                        ? { ...current, ...payload.task }
                        : current,
                );
                setSavedJustNow(true);
            }
        } finally {
            setPerformedAtSaving(false);
        }
    }

    function openTask(task: AnalystTask) {
        if (task.can_work === false) {
            return;
        }

        if (active?.id === task.id) {
            return;
        }

        if (!readOnly && form.isDirty) {
            if (isCompletedLine) {
                setPendingTask(task);
                setPendingJobId(null);
                setDiscardConfirm(true);
                return;
            }

            flushDraft(() => loadTaskIntoForm(task));
            return;
        }

        loadTaskIntoForm(task);
    }

    function selectJob(jobId: number) {
        if (jobId === selectedJobId) {
            return;
        }

        if (!readOnly && form.isDirty) {
            if (isCompletedLine) {
                setPendingJobId(jobId);
                setPendingTask(null);
                setPendingBackToQueue(false);
                setDiscardConfirm(true);
                return;
            }

            flushDraft(() => applyJobSelection(jobId));
            return;
        }

        applyJobSelection(jobId);
    }

    function applyJobSelection(jobId: number) {
        const group = groups.find((g) => g.job.id === jobId);
        setSelectedJobId(jobId);
        setJobQueryParam(jobId);
        setPendingBackToQueue(false);
        if (!group) {
            setActive(null);
            return;
        }

        // Multi-sample: show samples table first; encode only after Open sample.
        if (isMultiSampleJob(group.tasks)) {
            setActive(null);
            form.clearErrors();
            form.reset();
        } else {
            const focus = firstFocusTask(group.tasks);
            if (focus) {
                loadTaskIntoForm(focus);
            } else {
                setActive(null);
            }
        }

        const footer = consolidationsById.get(jobId)?.footer;
        if (
            footer?.can_edit &&
            ((footer.requires_atmosphere && !footer.atmosphere_complete) ||
                (footer.requires_test_report && !footer.test_report_complete) ||
                (footer.requires_field_data && !footer.field_data_complete))
        ) {
            setFooterError(null);
            setFooterContinueSubmit(false);
            setFooterJobId(jobId);
        }
    }

    function backToSamples() {
        if (!readOnly && form.isDirty) {
            if (isCompletedLine) {
                setPendingTask(null);
                setPendingJobId(null);
                setPendingBackToQueue(false);
                setPendingBackToSamples(true);
                setDiscardConfirm(true);
                return;
            }

            flushDraft(() => applyBackToSamples());
            return;
        }

        applyBackToSamples();
    }

    function applyBackToSamples() {
        setActive(null);
        setConfirmComplete(false);
        setDiscardConfirm(false);
        setPendingBackToSamples(false);
        setPendingTask(null);
        form.clearErrors();
        form.reset();
    }

    function applyBackToQueue() {
        setSelectedJobId(null);
        setActive(null);
        setJobQueryParam(null);
        setPendingBackToQueue(false);
        setPendingBackToSamples(false);
        setPendingJobId(null);
        setPendingTask(null);
    }

    function backToQueue() {
        if (!readOnly && form.isDirty) {
            if (isCompletedLine) {
                setPendingBackToQueue(true);
                setPendingJobId(null);
                setPendingTask(null);
                setDiscardConfirm(true);
                return;
            }

            flushDraft(() => applyBackToQueue());
            return;
        }

        applyBackToQueue();
    }

    const focusIndex =
        selectedJobId == null
            ? -1
            : groups.findIndex((g) => g.job.id === selectedJobId);
    const focusPosition =
        focusIndex >= 0
            ? { index: focusIndex + 1, total: groups.length }
            : null;
    const prevJobId =
        focusIndex > 0 ? (groups[focusIndex - 1]?.job.id ?? null) : null;
    const nextJobId =
        focusIndex >= 0 && focusIndex < groups.length - 1
            ? (groups[focusIndex + 1]?.job.id ?? null)
            : null;

    function goAdjacentJob(direction: 'prev' | 'next') {
        const targetId = direction === 'prev' ? prevJobId : nextJobId;
        if (targetId == null) {
            return;
        }

        selectJob(targetId);
    }

    // Focus mode: Alt+← / Alt+→ switches Job Orders when not typing in a field.
    useEffect(() => {
        if (selectedJobId == null) {
            return;
        }

        function onKeyDown(event: KeyboardEvent) {
            if (!event.altKey) {
                return;
            }

            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
                return;
            }

            if (document.querySelector('[data-slot="dialog-content"]')) {
                return;
            }

            const target = event.target as HTMLElement | null;
            const tag = target?.tagName?.toLowerCase();
            if (
                tag === 'input' ||
                tag === 'textarea' ||
                tag === 'select' ||
                target?.isContentEditable
            ) {
                return;
            }

            event.preventDefault();
            if (event.key === 'ArrowLeft') {
                goAdjacentJob('prev');
            } else {
                goAdjacentJob('next');
            }
        }

        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [selectedJobId, prevJobId, nextJobId, form.isDirty, readOnly, isCompletedLine]);

    function discardAndContinue() {
        setDiscardConfirm(false);
        form.clearErrors();
        form.reset();
        setSavedJustNow(false);

        if (pendingBackToQueue) {
            applyBackToQueue();
            return;
        }

        if (pendingBackToSamples) {
            applyBackToSamples();
            return;
        }

        if (pendingJobId != null) {
            const jobId = pendingJobId;
            setPendingJobId(null);
            setPendingTask(null);
            applyJobSelection(jobId);
            return;
        }

        if (pendingTask) {
            const task = pendingTask;
            setPendingTask(null);
            loadTaskIntoForm(task);
        }
    }

    function flushDraft(onDone?: () => void) {
        if (!active || readOnly || isCompletedLine) {
            onDone?.();
            return;
        }

        if (!form.isDirty) {
            onDone?.();
            return;
        }

        // Another draft is saving — queue the follow-up (e.g. switch assay) instead of
        // running it immediately and wiping form data mid-request.
        if (draftInFlight.current) {
            if (onDone) {
                const previous = pendingAfterDraft.current;
                pendingAfterDraft.current = () => {
                    previous?.();
                    onDone();
                };
            }
            return;
        }

        const taskId = active.id;
        const passFail =
            active.requires_pass_fail === true
                ? form.data.result_pass_fail
                : '';
        const usesRawFinish = active.uses_raw_finish === true;
        const usesResidualCl = active.uses_residual_chlorine === true;
        const residualRawMode =
            usesResidualCl && form.data.result_raw.trim() !== '';
        const formattedRaw = usesRawFinish
            ? formatScientificResult(form.data.result_raw)
            : residualRawMode
              ? form.data.result_raw.trim()
              : '';
        const formattedFinish =
            usesRawFinish || (usesResidualCl && !residualRawMode)
                ? formatScientificResult(form.data.result_finish)
                : '';
        const formattedChlorinated =
            usesResidualCl && !residualRawMode
                ? formatScientificResult(form.data.result_chlorinated)
                : '';
        const formattedValue = usesRawFinish
            ? summarizeRawFinishResults(formattedRaw, formattedFinish)
            : usesResidualCl
              ? summarizeResidualChlorineResults(
                    formattedFinish,
                    formattedChlorinated,
                    formattedRaw,
                )
              : formatScientificResult(form.data.result_value);
        if (usesRawFinish) {
            if (formattedRaw !== form.data.result_raw) {
                form.setData('result_raw', formattedRaw);
            }
            if (formattedFinish !== form.data.result_finish) {
                form.setData('result_finish', formattedFinish);
            }
            if (formattedValue !== form.data.result_value) {
                form.setData('result_value', formattedValue);
            }
        } else if (usesResidualCl) {
            if (formattedRaw !== form.data.result_raw) {
                form.setData('result_raw', formattedRaw);
            }
            if (formattedFinish !== form.data.result_finish) {
                form.setData('result_finish', formattedFinish);
            }
            if (formattedChlorinated !== form.data.result_chlorinated) {
                form.setData('result_chlorinated', formattedChlorinated);
            }
            if (formattedValue !== form.data.result_value) {
                form.setData('result_value', formattedValue);
            }
        } else if (formattedValue !== form.data.result_value) {
            form.setData('result_value', formattedValue);
        }
        const snapshot = {
            performed_at: form.data.performed_at,
            result_value: formattedValue,
            result_raw:
                usesRawFinish || usesResidualCl ? formattedRaw : '',
            result_finish:
                usesRawFinish || usesResidualCl ? formattedFinish : '',
            result_chlorinated: usesResidualCl ? formattedChlorinated : '',
            result_pass_fail: passFail,
            result_measurement: form.data.result_measurement,
            result_unit: form.data.result_unit,
            result_remarks: usesRawFinish
                ? summarizeRawFinishResults(
                      form.data.result_remarks_raw,
                      form.data.result_remarks_finish,
                  )
                : usesResidualCl
                  ? summarizeResidualChlorineResults(
                        form.data.result_remarks_finish,
                        form.data.result_remarks_chlorinated,
                    )
                  : form.data.result_remarks,
            result_remarks_raw: usesRawFinish
                ? form.data.result_remarks_raw
                : '',
            result_remarks_finish:
                usesRawFinish || usesResidualCl
                    ? form.data.result_remarks_finish
                    : '',
            result_remarks_chlorinated: usesResidualCl
                ? form.data.result_remarks_chlorinated
                : '',
            result_method: form.data.result_method,
            accreditation_footnote: form.data.accreditation_footnote,
        };

        draftInFlight.current = true;
        draftTaskIdRef.current = taskId;
        setDraftSaving(true);
        if (onDone) {
            pendingAfterDraft.current = onDone;
        }

        void (async () => {
            try {
                const token = csrfToken();
                const response = await fetch(`/analyst/tasks/${taskId}/draft`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(token ? { 'X-XSRF-TOKEN': token } : {}),
                    },
                    body: JSON.stringify(snapshot),
                });

                const payload = (await response.json().catch(() => null)) as {
                    task?: Partial<AnalystTask> & { id: number };
                    synced_task_ids?: number[];
                    message?: string;
                    errors?: Record<string, string[]>;
                } | null;

                if (!response.ok) {
                    const fieldErrors = payload?.errors ?? {};
                    Object.entries(fieldErrors).forEach(([key, messages]) => {
                        if (messages?.[0]) {
                            form.setError(
                                key as keyof typeof form.data,
                                messages[0],
                            );
                        }
                    });
                    pendingAfterDraft.current = null;
                    return;
                }

                if (payload?.task) {
                    const syncedIds = new Set(payload.synced_task_ids ?? []);
                    const syncedPerformedAt = payload.task.performed_at ?? null;
                    setTasks((prev) =>
                        prev.map((task) => {
                            if (task.id === payload.task!.id) {
                                return { ...task, ...payload.task };
                            }
                            if (syncedPerformedAt && syncedIds.has(task.id)) {
                                return {
                                    ...task,
                                    performed_at: syncedPerformedAt,
                                };
                            }
                            return task;
                        }),
                    );
                    setActive((current) =>
                        current?.id === payload.task!.id
                            ? { ...current, ...payload.task }
                            : current,
                    );
                }

                setSavedJustNow(true);
                setLastAutosavedAt(new Date());
                // Align defaults to what was saved so isDirty clears when the form
                // still matches. Do NOT setData — that can wipe keystrokes typed
                // after this draft request started.
                if (draftTaskIdRef.current === taskId) {
                    form.setDefaults(snapshot);
                }
            } catch {
                pendingAfterDraft.current = null;
            } finally {
                draftInFlight.current = false;
                draftTaskIdRef.current = null;
                setDraftSaving(false);
                const next = pendingAfterDraft.current;
                pendingAfterDraft.current = null;
                next?.();
            }
        })();
    }

    function saveDraft() {
        if (!active || readOnly || isCompletedLine) {
            return;
        }

        flushDraft();
    }

    function jobWorkableTasks(): AnalystTask[] {
        if (!selectedGroup) {
            return [];
        }

        return selectedGroup.tasks.filter((t) => canWorkTask(t));
    }

    function missingJobAssays(jobTasks: AnalystTask[]): string[] {
        const sampleRows = groupTasksBySample(selectedGroup?.tasks ?? jobTasks);
        const multiSample = sampleRows.length > 1;

        function assayLabel(task: AnalystTask, suffix?: string): string {
            const base = (() => {
                if (!multiSample) {
                    return task.name;
                }
                const sample =
                    task.sample_label?.trim() ||
                    sampleRows.find((g) =>
                        task.sample_id == null
                            ? g.sample_id == null
                            : g.sample_id === task.sample_id,
                    )?.label ||
                    'Sample';
                return `${sample} / ${task.name}`;
            })();

            return suffix ? `${base} (${suffix})` : base;
        }

        function isPassFailSet(value: string | null | undefined): boolean {
            const normalized = (value ?? '').trim().toLowerCase();
            return normalized === 'passed' || normalized === 'failed';
        }

        const gaps: string[] = [];

        for (const task of jobTasks) {
            if (task.is_sample_preparation === true) {
                continue;
            }

            const isActive = active?.id === task.id;
            const performedAt = isActive
                ? form.data.performed_at.trim() ||
                  (task.status === 'returned'
                      ? (task.performed_at ?? '').trim()
                      : '')
                : (task.performed_at ?? '').trim();
            const resultValue = isActive
                ? form.data.result_value.trim()
                : (task.result_value ?? '').trim();
            const resultRaw = isActive
                ? form.data.result_raw.trim()
                : (task.result_raw ?? '').trim();
            const resultFinish = isActive
                ? form.data.result_finish.trim()
                : (task.result_finish ?? '').trim();
            const resultChlorinated = isActive
                ? form.data.result_chlorinated.trim()
                : (task.result_chlorinated ?? '').trim();
            const passFail = isActive
                ? form.data.result_pass_fail
                : task.result_pass_fail;

            if (task.uses_raw_finish === true) {
                if (!resultRaw && !resultFinish) {
                    gaps.push(assayLabel(task, 'Raw or Finish'));
                    continue;
                }
            } else if (task.uses_residual_chlorine === true) {
                if (!resultFinish && !resultChlorinated && !resultRaw) {
                    gaps.push(
                        assayLabel(task, 'Finish, Chlorinated, or Raw'),
                    );
                    continue;
                }
            } else if (!resultValue) {
                gaps.push(assayLabel(task));
                continue;
            }

            if (!performedAt) {
                gaps.push(assayLabel(task, 'date/time performed'));
                continue;
            }

            if (
                task.requires_pass_fail === true &&
                !isPassFailSet(passFail)
            ) {
                gaps.push(assayLabel(task, 'Pass/Fail'));
            }
        }

        return gaps;
    }

    function openSampleCompletePreview() {
        if (!active || !selectedGroup) {
            return;
        }

        const sampleId = active.sample_id ?? null;
        const formId = active.report?.form_id ?? null;
        const jobTasks = jobWorkableTasks().filter((task) => {
            if (sampleId == null) {
                return task.sample_id == null;
            }
            if (Number(task.sample_id) !== Number(sampleId)) {
                return false;
            }
            if (formId == null) {
                return true;
            }

            return Number(task.report?.form_id ?? 0) === Number(formId);
        });
        const scopeTasks =
            jobTasks.length > 0 ? jobTasks : jobWorkableTasks();
        const missing = missingJobAssays(scopeTasks);
        if (missing.length > 0) {
            setSampleCompleteMissing(missing);
            return;
        }

        setSampleCompleteMissing(null);
        setSampleCompletePending({
            jobId: selectedGroup.job.id,
            sampleId,
            formId,
        });

        const consolidation = consolidationsById.get(selectedGroup.job.id);
        const sampleRow = consolidation?.samples?.find(
            (row) => Number(row.id) === Number(sampleId),
        );
        const reportRow =
            formId != null
                ? sampleRow?.reports?.find(
                      (row) => Number(row.form_id) === Number(formId),
                  )
                : null;
        // Sheet-scoped only — a finished sibling form must not unlock this sheet's preview.
        const canPreview = Boolean(
            formId != null
                ? reportRow?.can_preview || active.report?.can_preview
                : reportRow?.can_preview ||
                      sampleRow?.can_preview ||
                      scopeTasks.every(
                          (t) =>
                              t.is_sample_preparation === true ||
                              t.status === 'completed' ||
                              t.report?.can_preview,
                      ) ||
                      active.report?.can_preview,
        );

        if (!canPreview) {
            // Drafts are present (missingJobAssays already passed). consolidations/
            // WAITING "missing" means not Completed yet — that is expected before
            // this complete step. Allow complete without preview.
            setSampleCompleteFallback(true);
            return;
        }

        const previewUrl =
            reportRow?.preview_url ||
            (() => {
                const params = new URLSearchParams();
                if (sampleId != null) {
                    params.set('sample_id', String(sampleId));
                }
                if (formId != null) {
                    params.set('form_id', String(formId));
                }
                const query = params.toString();

                return `/analyst/job-orders/${selectedGroup.job.id}/result-report${query ? `?${query}` : ''}`;
            })();
        setPreviewUrl(previewUrl);
    }

    function requestComplete(event: FormEvent) {
        event.preventDefault();

        if (!active || readOnly) {
            return;
        }

        if (
            active.is_sample_preparation !== true &&
            !form.data.performed_at.trim() &&
            !(
                active.status === 'returned' &&
                (active.performed_at ?? '').trim() !== ''
            )
        ) {
            form.setError(
                'performed_at',
                'Enter the date and time this test was performed.',
            );
            return;
        }

        if (isCompletedLine) {
            form.clearErrors();
            setConfirmComplete(true);
            return;
        }

        flushDraft(() => openSampleCompletePreview());
    }

    function confirmCompleteTask() {
        if (!active || readOnly) {
            return;
        }

        const passFail =
            active.requires_pass_fail === true
                ? form.data.result_pass_fail
                : '';
        const usesRawFinish = active.uses_raw_finish === true;
        const usesResidualCl = active.uses_residual_chlorine === true;
        const residualRawMode =
            usesResidualCl && form.data.result_raw.trim() !== '';
        const formattedRaw = usesRawFinish
            ? formatScientificResult(form.data.result_raw)
            : residualRawMode
              ? form.data.result_raw.trim()
              : usesResidualCl
                ? ''
                : form.data.result_raw;
        const formattedFinish =
            usesRawFinish || (usesResidualCl && !residualRawMode)
                ? formatScientificResult(form.data.result_finish)
                : usesResidualCl
                  ? ''
                  : form.data.result_finish;
        const formattedChlorinated =
            usesResidualCl && !residualRawMode
                ? formatScientificResult(form.data.result_chlorinated)
                : usesResidualCl
                  ? ''
                  : form.data.result_chlorinated;
        const formattedValue = usesRawFinish
            ? summarizeRawFinishResults(formattedRaw, formattedFinish)
            : usesResidualCl
              ? summarizeResidualChlorineResults(
                    formattedFinish,
                    formattedChlorinated,
                    formattedRaw,
                )
              : formatScientificResult(form.data.result_value);

        const remarksSummary = usesRawFinish
            ? summarizeRawFinishResults(
                  form.data.result_remarks_raw,
                  form.data.result_remarks_finish,
              )
            : usesResidualCl
              ? summarizeResidualChlorineResults(
                    form.data.result_remarks_finish,
                    form.data.result_remarks_chlorinated,
                )
              : form.data.result_remarks;

        form.transform((data) => ({
            ...data,
            result_value: formattedValue,
            result_raw:
                usesRawFinish || usesResidualCl ? formattedRaw : '',
            result_finish:
                usesRawFinish || usesResidualCl ? formattedFinish : '',
            result_chlorinated: usesResidualCl ? formattedChlorinated : '',
            result_remarks: remarksSummary,
            result_remarks_raw: usesRawFinish
                ? form.data.result_remarks_raw
                : '',
            result_remarks_finish:
                usesRawFinish || usesResidualCl
                    ? form.data.result_remarks_finish
                    : '',
            result_remarks_chlorinated: usesResidualCl
                ? form.data.result_remarks_chlorinated
                : '',
            result_pass_fail: passFail,
        }));

        form.post(`/analyst/tasks/${active.id}/complete`, {
            preserveScroll: true,
            onSuccess: () => {
                setConfirmComplete(false);
                setSavedJustNow(true);
                form.setDefaults({
                    performed_at: form.data.performed_at,
                    result_value: formattedValue,
                    result_raw:
                        usesRawFinish || usesResidualCl
                            ? formattedRaw
                            : '',
                    result_finish:
                        usesRawFinish || usesResidualCl
                            ? formattedFinish
                            : '',
                    result_chlorinated: usesResidualCl
                        ? formattedChlorinated
                        : '',
                    result_pass_fail: passFail,
                    result_measurement: form.data.result_measurement,
                    result_unit: form.data.result_unit,
                    result_remarks: remarksSummary,
                    result_remarks_raw: usesRawFinish
                        ? form.data.result_remarks_raw
                        : '',
                    result_remarks_finish:
                        usesRawFinish || usesResidualCl
                            ? form.data.result_remarks_finish
                            : '',
                    result_remarks_chlorinated: usesResidualCl
                        ? form.data.result_remarks_chlorinated
                        : '',
                    result_method: form.data.result_method,
                    accreditation_footnote: form.data.accreditation_footnote,
                });
            },
            onError: () => {
                // Keep confirm open so the analyst can see the error and retry.
            },
        });
    }

    function confirmCompleteSample() {
        if (!sampleCompletePending) {
            return;
        }

        const jobId = sampleCompletePending.jobId;
        const sampleId = sampleCompletePending.sampleId;
        const formId = sampleCompletePending.formId;

        setSampleCompleteProcessing(true);
        setSampleCompleteMissing(null);

        router.post(
            `/analyst/job-orders/${jobId}/complete-sample`,
            {
                ...(sampleId != null ? { sample_id: sampleId } : {}),
                ...(formId != null ? { form_id: formId } : {}),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setPreviewUrl(null);
                    setSampleCompletePending(null);
                    setSampleCompleteFallback(false);
                    setSavedJustNow(true);
                    // Stay on encoding; server redirects with ?job= so Send to Head can enable.
                    setSelectedJobId(jobId);
                },
                onError: (errs) => {
                    const first =
                        errs.assays ||
                        errs.sample_id ||
                        errs.job_order ||
                        Object.values(errs)[0];
                    const message =
                        typeof first === 'string'
                            ? first
                            : 'Could not complete this job order.';
                    const listed = message.match(
                        /before completing:\s*(.+?)\.?\s*$/i,
                    );
                    setSampleCompleteMissing(
                        listed?.[1]
                            ? listed[1]
                                  .split(/,\s*/)
                                  .map((part) => part.trim())
                                  .filter(Boolean)
                            : [message],
                    );
                    setSampleCompleteFallback(false);
                    setPreviewUrl(null);
                },
                onFinish: () => setSampleCompleteProcessing(false),
            },
        );
    }

    function proceedSubmitAfterFooter(
        jobId: number,
        sampleId: number | null = null,
        formId: number | null = null,
    ) {
        const consolidation = consolidationsById.get(jobId);
        if (consolidation?.signatory) {
            setSubmitSignatoryError(null);
            setSubmitSignatoryJobId(jobId);
            setSubmitSignatorySampleId(sampleId);
            setSubmitSignatoryFormId(formId);

            return;
        }

        setSendSuccessNote(null);
        router.post(
            `/analyst/job-orders/${jobId}/submit-for-review`,
            {
                ...(sampleId != null ? { sample_id: sampleId } : {}),
                ...(formId != null ? { form_id: formId } : {}),
            },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    const flash = (
                        page.props as { flash?: { success?: string | null } }
                    ).flash;
                    setSendGateError(null);
                    setSendSuccessNote(
                        flash?.success?.trim() ||
                            'Sent to Head for review and signature.',
                    );
                },
                onError: (formErrors) => {
                    const first =
                        formErrors.job_order ||
                        formErrors.signatories ||
                        Object.values(formErrors)[0];
                    setSendGateError(
                        typeof first === 'string'
                            ? first
                            : 'Could not send to Head. Please check the sample results.',
                    );
                },
            },
        );
    }

    function submitJob(jobId: number, sampleId: number | null = null) {
        const consolidation = consolidationsById.get(jobId);
        const readySample =
            consolidation?.samples?.find((sample) =>
                sampleId != null
                    ? Number(sample.id) === Number(sampleId) && sample.can_submit
                    : sample.can_submit,
            ) ??
            consolidation?.samples?.find((sample) => sample.can_submit) ??
            null;
        const resolvedSampleId = sampleId ?? readySample?.id ?? null;
        const readyReport =
            readySample?.reports?.find((report) => report.can_submit) ?? null;
        const resolvedFormId =
            readyReport?.form_id ??
            readySample?.form_id ??
            consolidation?.form_id ??
            active?.report?.form_id ??
            null;
        const sheetFooter =
            readySample?.reports?.find(
                (report) =>
                    resolvedFormId != null &&
                    Number(report.form_id) === Number(resolvedFormId),
            )?.footer ??
            readySample?.reports?.find((report) => report.footer)?.footer ??
            consolidation?.footer ??
            tasks.find(
                (task) =>
                    Number(task.job_order.id) === Number(jobId) &&
                    (resolvedSampleId == null ||
                        Number(task.sample_id) === Number(resolvedSampleId)),
            )?.report?.footer;
        if (
            sheetFooter?.requires_atmosphere &&
            !sheetFooter.atmosphere_complete
        ) {
            setSendGateError(
                'Enter lab temperature and humidity (Lab conditions) before Send to Head.',
            );

            return;
        }

        if (
            sheetFooter?.requires_test_report &&
            !sheetFooter.test_report_complete
        ) {
            setSendGateError(
                'Enter the Test Report # (Lab conditions) before Send to Head.',
            );

            return;
        }

        if (
            sheetFooter?.requires_field_data &&
            !sheetFooter.field_data_complete
        ) {
            setSendGateError(
                'Enter FIELD DATA for Coastal Water before Send to Head.',
            );

            return;
        }

        setSendGateError(null);
        // Lab conditions are captured at encode time — Send to Head goes to signatories only.
        proceedSubmitAfterFooter(jobId, resolvedSampleId, resolvedFormId);
    }

    function openEditFooter(jobId: number) {
        setFooterError(null);
        setSendGateError(null);
        setFooterContinueSubmit(false);
        const sampleId = active?.sample_id ?? null;
        const formId = active?.report?.form_id ?? null;
        setFooterSampleId(sampleId != null ? Number(sampleId) : null);
        setFooterFormId(formId != null ? Number(formId) : null);
        setFooterJobId(jobId);
    }

    function csrfToken(): string | undefined {
        const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
        return match ? decodeURIComponent(match[1]) : undefined;
    }

    async function confirmFooter(values: {
        temperature_c: string;
        humidity_pct: string;
        test_report_no: string;
        lab_conditions: string;
        references: string;
        notes: string;
        field_data?: string;
        field_data_temperature?: string;
        field_data_dissolved_oxygen?: string;
        field_data_time_of_sampling?: string;
        field_data_time_of_sampling_from?: string;
        field_data_time_of_sampling_to?: string;
    }) {
        const config = footerConfig;
        if (!footerJobId || !config?.save_url) {
            return;
        }

        setFooterSaving(true);
        setFooterError(null);

        try {
            const response = await fetch(config.save_url, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    ...(csrfToken() ? { 'X-XSRF-TOKEN': csrfToken() } : {}),
                },
                body: JSON.stringify({
                    ...values,
                    ...(config.sample_id != null
                        ? { sample_id: config.sample_id }
                        : footerSampleId != null
                          ? { sample_id: footerSampleId }
                          : {}),
                    ...(config.form_id != null
                        ? { form_id: config.form_id }
                        : footerFormId != null
                          ? { form_id: footerFormId }
                          : {}),
                }),
            });

            const payload = (await response.json().catch(() => null)) as {
                message?: string;
                errors?: Record<string, string[]>;
            } | null;

            if (!response.ok) {
                const firstError = payload?.errors
                    ? Object.values(payload.errors)[0]?.[0]
                    : null;
                throw new Error(
                    firstError ||
                        payload?.message ||
                        'Could not save footer notes.',
                );
            }

            const continueSubmit = footerContinueSubmit;
            const jobId = footerJobId;
            setFooterJobId(null);
            setFooterSampleId(null);
            setFooterFormId(null);
            setFooterContinueSubmit(false);

            router.reload({
                only: ['consolidations', 'releasedPrints'],
                preserveScroll: true,
                onFinish: () => {
                    if (continueSubmit && jobId) {
                        proceedSubmitAfterFooter(
                            jobId,
                            submitSignatorySampleId,
                            submitSignatoryFormId,
                        );
                    }
                },
            });
        } catch (cause: unknown) {
            setFooterError(
                cause instanceof Error
                    ? cause.message
                    : 'Could not save footer notes.',
            );
        } finally {
            setFooterSaving(false);
        }
    }

    function confirmSubmitWithSignatories(signatories: ResultSignatoryRow[]) {
        if (!submitSignatoryJobId) {
            return;
        }

        setSubmitSignatorySaving(true);
        setSubmitSignatoryError(null);

        router.post(
            `/analyst/job-orders/${submitSignatoryJobId}/submit-for-review`,
            {
                signatories,
                ...(submitSignatorySampleId != null
                    ? { sample_id: submitSignatorySampleId }
                    : {}),
                ...(submitSignatoryFormId != null
                    ? { form_id: submitSignatoryFormId }
                    : {}),
            },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    const flash = (
                        page.props as { flash?: { success?: string | null } }
                    ).flash;
                    setSubmitSignatoryJobId(null);
                    setSubmitSignatorySampleId(null);
                    setSubmitSignatoryFormId(null);
                    setSendGateError(null);
                    setSendSuccessNote(
                        flash?.success?.trim() ||
                            'Sent to Head for review and signature.',
                    );
                },
                onError: (formErrors) => {
                    const first =
                        formErrors.signatories ||
                        formErrors['signatories.0.name'] ||
                        formErrors['signatories.0.prc_id'] ||
                        formErrors.job_order ||
                        Object.values(formErrors)[0];
                    setSubmitSignatoryError(
                        typeof first === 'string'
                            ? first
                            : 'Could not send to Head. Check analyst name and PRC.',
                    );
                },
                onFinish: () => setSubmitSignatorySaving(false),
            },
        );
    }

    const submitSignatoryConfig: ResultSignatoryConfig | null = useMemo(() => {
        if (!submitSignatoryJobId) {
            return null;
        }

        return consolidationsById.get(submitSignatoryJobId)?.signatory ?? null;
    }, [submitSignatoryJobId, consolidationsById]);

    const submitSignatorySampleLabel = useMemo(() => {
        if (!submitSignatoryJobId || submitSignatorySampleId == null) {
            return null;
        }

        const samples =
            consolidationsById.get(submitSignatoryJobId)?.samples ?? [];
        const sample = samples.find(
            (row) => row.id === submitSignatorySampleId,
        );
        if (!sample) {
            return null;
        }

        return (
            sample.control_number ||
            sample.sample_code ||
            sample.description ||
            String(sample.id)
        );
    }, [submitSignatoryJobId, submitSignatorySampleId, consolidationsById]);

    const editSignatoryConfig: ResultSignatoryConfig | null = useMemo(() => {
        if (!editSignatoryJobId) {
            return null;
        }

        return (
            consolidationsById.get(editSignatoryJobId)?.signatory ??
            releasedById.get(editSignatoryJobId)?.signatory ??
            null
        );
    }, [editSignatoryJobId, consolidationsById, releasedById]);

    const footerConfig: ResultFooterConfig | null = useMemo(() => {
        if (!footerJobId) {
            return null;
        }

        const consolidation = consolidationsById.get(footerJobId);
        const released = releasedById.get(footerJobId);
        const sample = consolidation?.samples?.find(
            (row) =>
                footerSampleId != null &&
                Number(row.id) === Number(footerSampleId),
        );
        const reportFooter =
            sample?.reports?.find(
                (report) =>
                    footerFormId != null &&
                    Number(report.form_id) === Number(footerFormId),
            )?.footer ??
            sample?.reports?.find((report) => report.footer)?.footer ??
            null;

        const taskFooter =
            tasks.find(
                (task) =>
                    Number(task.job_order.id) === Number(footerJobId) &&
                    (footerSampleId == null ||
                        Number(task.sample_id) === Number(footerSampleId)) &&
                    (footerFormId == null ||
                        Number(task.report?.form_id) === Number(footerFormId)),
            )?.report?.footer ?? null;

        const base =
            reportFooter ??
            taskFooter ??
            consolidation?.footer ??
            released?.footer ??
            null;
        if (!base) {
            return null;
        }

        return {
            ...base,
            sample_id: footerSampleId ?? base.sample_id ?? null,
            form_id: footerFormId ?? base.form_id ?? null,
        };
    }, [
        footerJobId,
        footerSampleId,
        footerFormId,
        consolidationsById,
        releasedById,
        tasks,
    ]);

    function openEditSignatories(jobId: number) {
        setEditSignatoryError(null);
        setEditSignatoryJobId(jobId);
    }

    async function confirmEditSignatories(signatories: ResultSignatoryRow[]) {
        const config = editSignatoryConfig;
        if (!editSignatoryJobId || !config?.save_url) {
            return;
        }

        setEditSignatorySaving(true);
        setEditSignatoryError(null);

        try {
            const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
            const token = match ? decodeURIComponent(match[1]) : null;
            const response = await fetch(config.save_url, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    ...(token ? { 'X-XSRF-TOKEN': token } : {}),
                },
                body: JSON.stringify({
                    signatories,
                    ...(config.form_id != null ? { form_id: config.form_id } : {}),
                    ...(config.sample_id != null
                        ? { sample_id: config.sample_id }
                        : {}),
                }),
            });

            const payload = (await response.json().catch(() => null)) as {
                message?: string;
                errors?: Record<string, string[]>;
            } | null;

            if (!response.ok) {
                const firstError = payload?.errors
                    ? Object.values(payload.errors)[0]?.[0]
                    : null;
                setEditSignatoryError(
                    firstError ||
                        payload?.message ||
                        'Could not save printed analyst details.',
                );
                return;
            }

            setEditSignatoryJobId(null);
            router.reload({
                only: ['consolidations', 'releasedPrints'],
                preserveScroll: true,
            });
        } catch {
            setEditSignatoryError('Could not save printed analyst details.');
        } finally {
            setEditSignatorySaving(false);
        }
    }

    function saveStateLabel(): string {
        if (form.processing) {
            return 'Saving…';
        }

        if (draftSaving) {
            return 'Saving draft…';
        }

        if (form.isDirty) {
            return '● Unsaved changes';
        }

        if (savedJustNow && lastAutosavedAt) {
            const time = lastAutosavedAt.toLocaleTimeString(undefined, {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false,
            });
            return `✓ Saved ${time}`;
        }

        if (savedJustNow) {
            return '✓ Saved just now';
        }

        return '✓ Saved';
    }

    const needsAction =
        counts.needs_action ?? counts.assigned + counts.returned;
    const readyToSubmit = counts.ready_to_submit ?? 0;
    const kpiTotal = Math.max(
        counts.all ||
            needsAction +
                counts.in_progress +
                readyToSubmit +
                counts.returned +
                counts.completed,
        1,
    );

    const kpis = [
        {
            id: 'needs_action',
            label: 'Needs Action',
            value: needsAction,
            unit: 'Jobs pending bench prep',
            tone: 'info' as const,
            share: Math.round((needsAction / kpiTotal) * 100),
        },
        {
            id: 'in_progress',
            label: 'In Progress',
            value: counts.in_progress,
            unit: 'Active test encoding',
            tone: 'warning' as const,
            share: Math.round((counts.in_progress / kpiTotal) * 100),
        },
        {
            id: 'ready_to_submit',
            label: 'Ready for Head',
            value: readyToSubmit,
            unit: 'Fully encoded — send to Head',
            tone: 'info' as const,
            share: Math.round((readyToSubmit / kpiTotal) * 100),
        },
        {
            id: 'returned',
            label: 'Returned',
            value: counts.returned,
            unit: 'Requires supervisor re-check',
            tone: 'danger' as const,
            share: Math.round((counts.returned / kpiTotal) * 100),
            badge: counts.returned > 0 ? 'QA Bounceback' : null,
        },
        {
            id: 'completed',
            label: 'Completed',
            value: counts.completed,
            unit: 'Encoded results',
            tone: 'success' as const,
            share: Math.round((counts.completed / kpiTotal) * 100),
        },
    ];

    const empty = emptyMessage(filters);
    const sort = filters.sort || 'needs_action';
    const inFocus = selectedGroup != null;

    return (
        <>
            <Head title="Analyst workspace" />
            <LabQueueRealtime
                role="analyst"
                only={[
                    'tasks',
                    'counts',
                    'jobs',
                    'consolidations',
                    'releasedPrints',
                ]}
                pause={pauseQueueReload}
            />
            <NavigationLoadingShell variant="queue">
                {inFocus ? (
                    <div
                        data-analyst-workbench
                        className="flex h-full min-h-0 min-w-0 flex-1 flex-col overflow-hidden"
                    >
                        {errors?.job_order && (
                            <p className="shrink-0 border-b border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">
                                {errors.job_order}
                            </p>
                        )}
                        <AnalystEncodingStudio
                            job={selectedGroup.job}
                            tasks={selectedGroup.tasks}
                            active={active}
                            consolidation={consolidationsById.get(
                                selectedGroup.job.id,
                            )}
                            releasedPrint={releasedById.get(
                                selectedGroup.job.id,
                            )}
                            formData={form.data}
                            formErrors={form.errors}
                            formProcessing={form.processing}
                            draftSaving={draftSaving}
                            formDirty={form.isDirty}
                            readOnly={readOnly}
                            canEditPerformedAt={canEditPerformedAt}
                            performedAtSaving={performedAtSaving}
                            onSavePerformedAt={() => void savePerformedAtOnly()}
                            saveStateLabel={saveStateLabel()}
                            analysisError={
                                errors?.analysis ||
                                (
                                    form.errors as typeof form.errors & {
                                        analysis?: string;
                                    }
                                ).analysis
                            }
                            queuePendingCount={needsAction}
                            focusPosition={focusPosition}
                            sendGateError={sendGateError}
                            sendSuccessNote={sendSuccessNote}
                            canGoPrev={prevJobId != null}
                            canGoNext={nextJobId != null}
                            onBackToQueue={backToQueue}
                            onBackToSamples={
                                isMultiSampleJob(selectedGroup.tasks)
                                    ? backToSamples
                                    : undefined
                            }
                            onPrevJob={() => goAdjacentJob('prev')}
                            onNextJob={() => goAdjacentJob('next')}
                            onFocusTask={openTask}
                            onFieldChange={(key, value) => {
                                setSavedJustNow(false);
                                form.setData(key, value);
                            }}
                            onFieldsPatch={(patch) => {
                                setSavedJustNow(false);
                                form.setData({
                                    ...form.data,
                                    ...patch,
                                });
                            }}
                            onSaveDraft={saveDraft}
                            onRequestComplete={requestComplete}
                            onPreview={(url) => {
                                setSampleCompletePending(null);
                                setPreviewUrl(url);
                            }}
                            onSendToHead={submitJob}
                            onEditSignatories={openEditSignatories}
                            onEditFooter={openEditFooter}
                        />
                    </div>
                ) : (
                    <LimsWorkspace className="gap-5">
                        <WorkspaceHeader
                            title="Analyst Workspace"
                            description="Assigned bench queue"
                            refreshing={isRefreshing}
                            refreshLabel="Updating queue…"
                        />

                        {errors?.job_order && (
                            <p className="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">
                                {errors.job_order}
                            </p>
                        )}

                        <AnalystQueuePanel
                            groups={groups}
                            selectedJobId={selectedJobId}
                            empty={empty}
                            consolidationsById={consolidationsById}
                            kpis={kpis}
                            allCount={counts.all}
                            activeStatus={filters.status || ''}
                            onSelectStatus={(id) =>
                                applyFilters({
                                    status: id,
                                    q: query.trim(),
                                })
                            }
                            query={query}
                            onQueryChange={setQuery}
                            sort={sort}
                            onSortChange={(next) =>
                                applyFilters({ sort: next })
                            }
                            day={filters.day ?? ''}
                            today={labDate()}
                            yesterday={labDate(-1)}
                            onDayChange={(next) => applyFilters({ day: next })}
                            onSelectJob={selectJob}
                            pagination={jobs}
                        />
                    </LimsWorkspace>
                )}
            </NavigationLoadingShell>

            <ConfirmDialog
                open={confirmComplete}
                onOpenChange={setConfirmComplete}
                title="Save result changes?"
                description="This will update the completed result on the printable form."
                confirmLabel="Save changes"
                processingLabel="Saving…"
                processing={form.processing}
                error={
                    (
                        form.errors as typeof form.errors & {
                            analysis?: string;
                        }
                    ).analysis ||
                    form.errors.performed_at ||
                    form.errors.result_value ||
                    form.errors.result_raw ||
                    form.errors.result_finish ||
                    form.errors.result_chlorinated ||
                    form.errors.result_pass_fail ||
                    form.errors.result_method ||
                    form.errors.result_remarks ||
                    Object.values(form.errors).find(
                        (value) => typeof value === 'string' && value.trim(),
                    ) ||
                    null
                }
                onConfirm={confirmCompleteTask}
            >
                {active && (
                    <dl className="space-y-2 text-sm">
                        <div>
                            <dt className="text-muted-foreground">Test</dt>
                            <dd className="font-medium">{active.name}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                Date & time performed
                            </dt>
                            <dd className="font-medium">
                                {form.data.performed_at.trim() || '—'}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Result</dt>
                            <dd className="font-medium">
                                {encodedResultLabel({
                                    result_value: form.data.result_value,
                                    result_raw: form.data.result_raw,
                                    result_finish: form.data.result_finish,
                                    result_chlorinated:
                                        form.data.result_chlorinated,
                                    uses_raw_finish: active.uses_raw_finish,
                                    uses_residual_chlorine:
                                        active.uses_residual_chlorine,
                                    result_pass_fail:
                                        active.requires_pass_fail === true
                                            ? form.data.result_pass_fail
                                            : null,
                                    result_unit: form.data.result_unit,
                                    requires_pass_fail:
                                        active.requires_pass_fail,
                                }) || '—'}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Method</dt>
                            <dd className="font-medium whitespace-pre-wrap">
                                {form.data.result_method.trim() || '—'}
                            </dd>
                        </div>
                    </dl>
                )}
            </ConfirmDialog>

            <ResultSheetNotReadyDialog
                open={Boolean(sampleCompleteMissing?.length)}
                onOpenChange={(open) => {
                    if (!open) {
                        setSampleCompleteMissing(null);
                    }
                }}
                items={sampleCompleteMissing ?? []}
                jobReference={selectedGroup?.job.reference_no}
            />

            <CompleteJobOrderDialog
                open={sampleCompleteFallback}
                onOpenChange={(open) => {
                    if (!open && !sampleCompleteProcessing) {
                        setSampleCompleteFallback(false);
                        setSampleCompletePending(null);
                    }
                }}
                processing={sampleCompleteProcessing}
                onConfirm={confirmCompleteSample}
                jobReference={selectedGroup?.job.reference_no}
                samples={groupTasksBySample(selectedGroup?.tasks ?? [])}
                activeSampleId={sampleCompletePending?.sampleId ?? null}
                activeTaskId={active?.id ?? null}
                formResultValue={
                    active?.uses_raw_finish === true
                        ? summarizeRawFinishResults(
                              form.data.result_raw,
                              form.data.result_finish,
                          )
                        : active?.uses_residual_chlorine === true
                          ? summarizeResidualChlorineResults(
                                form.data.result_finish,
                                form.data.result_chlorinated,
                                form.data.result_raw,
                            )
                          : form.data.result_value
                }
            />

            <ConfirmDialog
                open={discardConfirm}
                onOpenChange={(open) => {
                    setDiscardConfirm(open);
                    if (!open) {
                        setPendingTask(null);
                        setPendingJobId(null);
                        setPendingBackToQueue(false);
                        setPendingBackToSamples(false);
                    }
                }}
                title="You have unsaved changes. Discard them?"
                description="Encoded values that were not saved as draft will be lost."
                confirmLabel="Discard changes"
                cancelLabel="Keep editing"
                variant="destructive"
                onConfirm={discardAndContinue}
            />

            <Dialog
                open={Boolean(footerJobId && footerConfig)}
                onOpenChange={(open) => {
                    if (!open && !footerSaving) {
                        setFooterJobId(null);
                        setFooterContinueSubmit(false);
                        setFooterError(null);
                    }
                }}
            >
                <DialogContent className="flex max-h-[90vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-xl">
                    {footerConfig && (
                        <ResultFooterPanel
                            config={footerConfig}
                            submitting={footerSaving}
                            error={footerError}
                            confirmLabel={
                                footerContinueSubmit
                                    ? 'Save notes & continue'
                                    : 'Save footer notes'
                            }
                            onCancel={() => {
                                if (!footerSaving) {
                                    setFooterJobId(null);
                                    setFooterContinueSubmit(false);
                                    setFooterError(null);
                                }
                            }}
                            onConfirm={confirmFooter}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <Dialog
                open={Boolean(submitSignatoryJobId && submitSignatoryConfig)}
                onOpenChange={(open) => {
                    if (!open && !submitSignatorySaving) {
                        setSubmitSignatoryJobId(null);
                        setSubmitSignatorySampleId(null);
                        setSubmitSignatoryFormId(null);
                        setSubmitSignatoryError(null);
                    }
                }}
            >
                <DialogContent className="gap-0 overflow-hidden p-0 sm:max-w-xl">
                    {submitSignatoryConfig && (
                        <ResultSignatoryPanel
                            config={submitSignatoryConfig}
                            submitting={submitSignatorySaving}
                            error={submitSignatoryError}
                            confirmLabel={
                                submitSignatorySampleLabel
                                    ? `Send sample ${submitSignatorySampleLabel} to Head`
                                    : 'Send to Head'
                            }
                            onCancel={() => {
                                if (!submitSignatorySaving) {
                                    setSubmitSignatoryJobId(null);
                                    setSubmitSignatorySampleId(null);
                                    setSubmitSignatoryFormId(null);
                                    setSubmitSignatoryError(null);
                                }
                            }}
                            onConfirm={confirmSubmitWithSignatories}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <Dialog
                open={Boolean(editSignatoryJobId && editSignatoryConfig)}
                onOpenChange={(open) => {
                    if (!open && !editSignatorySaving) {
                        setEditSignatoryJobId(null);
                        setEditSignatoryError(null);
                    }
                }}
            >
                <DialogContent className="gap-0 overflow-hidden p-0 sm:max-w-xl">
                    {editSignatoryConfig && (
                        <ResultSignatoryPanel
                            config={editSignatoryConfig}
                            submitting={editSignatorySaving}
                            error={editSignatoryError}
                            confirmLabel="Save printed names"
                            onCancel={() => {
                                if (!editSignatorySaving) {
                                    setEditSignatoryJobId(null);
                                    setEditSignatoryError(null);
                                }
                            }}
                            onConfirm={confirmEditSignatories}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <ResultReportPreview
                open={Boolean(previewUrl)}
                onOpenChange={(open) => {
                    if (!open) {
                        setPreviewUrl(null);
                        if (!sampleCompleteProcessing) {
                            setSampleCompletePending(null);
                        }
                    }
                }}
                reportUrl={previewUrl}
                confirmCompleteLabel={
                    sampleCompletePending
                        ? 'Confirm & complete job order'
                        : undefined
                }
                confirmCompleteProcessing={sampleCompleteProcessing}
                onConfirmComplete={
                    sampleCompletePending ? confirmCompleteSample : undefined
                }
            />
        </>
    );
}

AnalystIndex.layout = {
    breadcrumbs: [{ title: 'Analyst', href: '/analyst' }],
};

