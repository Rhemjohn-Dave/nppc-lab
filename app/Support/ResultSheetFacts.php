<?php

namespace App\Support;

use App\Models\ControlledFormRevision;
use App\Models\JobOrder;
use App\Models\Sample;

/**
 * Intake facts an analyst may correct when the open result form plots them.
 */
class ResultSheetFacts
{
    /**
     * @var array<string, array{keys: list<string>, type: 'text'|'datetime'}>
     */
    private const GROUPS = [
        'wastewater_source' => [
            'keys' => ['results.water_supply'],
            'type' => 'text',
        ],
        'sampling_point' => [
            'keys' => ['results.sampling_point'],
            'type' => 'text',
        ],
        'customer_address' => [
            'keys' => ['results.address', 'job_orders.customer_address'],
            'type' => 'text',
        ],
        'sampling_site' => [
            'keys' => ['job_orders.sampling_site', 'sampling_site'],
            'type' => 'text',
        ],
        'specimen' => [
            'keys' => ['results.specimen'],
            'type' => 'text',
        ],
        'sample_collected_by' => [
            'keys' => ['results.collected_by'],
            'type' => 'text',
        ],
        'sampling_datetime' => [
            'keys' => ['results.sampling_datetime', 'results.collection_datetime'],
            'type' => 'datetime',
        ],
    ];

    /**
     * Receiving-bulk location, sample point, and time stay on the open sample.
     *
     * @var array<string, array{keys: list<string>, type: 'text'|'time'}>
     */
    private const BULK_SAMPLE_GROUPS = [
        'location' => [
            'keys' => ['results.water_supply'],
            'type' => 'text',
        ],
        'sample_point' => [
            'keys' => ['results.sampling_point'],
            'type' => 'text',
        ],
        'collected_time' => [
            'keys' => ['results.sampling_datetime', 'results.collection_datetime'],
            'type' => 'time',
        ],
    ];

    /**
     * @var list<string>
     */
    private const BULK_REPLACED_KEYS = [
        'wastewater_source',
        'sampling_point',
        'sampling_datetime',
    ];

    /**
     * @return list<array{key: string, label: string, type: string, value: string, time: string|null}>
     */
    public static function forReport(AnalysisResultReport $report): array
    {
        $revision = $report->controlledRevision;
        if (! $revision instanceof ControlledFormRevision) {
            return [];
        }

        $revision->loadMissing('fields');
        $labelsByName = [];
        foreach ($revision->fields as $field) {
            $label = trim((string) ($field->label ?: $field->name));
            if ($label === '') {
                continue;
            }
            $name = (string) $field->name;
            $labelsByName[$name] = $label;
            $dataSource = trim((string) ($field->data_source_key ?? ''));
            if ($dataSource !== '' && ! isset($labelsByName[$dataSource])) {
                $labelsByName[$dataSource] = $label;
            }
        }

        $sample = self::reportSample($report);
        $bulk = (bool) $report->jobOrder->is_receiving_bulk && $sample instanceof Sample;
        $formCode = self::formCode($report);
        $groups = self::GROUPS;
        if ($bulk) {
            foreach (self::BULK_REPLACED_KEYS as $replaced) {
                unset($groups[$replaced]);
            }
            $groups = self::BULK_SAMPLE_GROUPS + $groups;
        }

        $facts = [];
        foreach ($groups as $key => $group) {
            $label = null;
            foreach ($group['keys'] as $fieldName) {
                if (isset($labelsByName[$fieldName]) && $labelsByName[$fieldName] !== '') {
                    $label = $labelsByName[$fieldName];
                    break;
                }
            }
            if ($label === null) {
                continue;
            }

            $facts[] = self::present($key, $group['type'], $label, $report->jobOrder, $bulk ? $sample : null, $formCode);
        }

        return $facts;
    }

    private static function reportSample(AnalysisResultReport $report): ?Sample
    {
        if ($report->sampleId === null) {
            return null;
        }

        $report->jobOrder->loadMissing('samples');

        $sample = $report->jobOrder->samples->first(
            fn ($row) => (int) $row->id === (int) $report->sampleId,
        );

        return $sample instanceof Sample ? $sample : null;
    }

    private static function formCode(AnalysisResultReport $report): ?string
    {
        $form = $report->controlledForm;
        if (is_object($form) && isset($form->form_code)) {
            $code = trim((string) $form->form_code);

            return $code !== '' ? $code : null;
        }

        $revision = $report->controlledRevision;
        if ($revision instanceof ControlledFormRevision) {
            $revision->loadMissing('form');
            $code = trim((string) ($revision->form?->form_code ?? ''));

            return $code !== '' ? $code : null;
        }

        return null;
    }

    /**
     * @return array{key: string, label: string, type: string, value: string, time: string|null}
     */
    private static function present(string $key, string $type, string $label, JobOrder $jobOrder, ?Sample $sample, ?string $formCode): array
    {
        if ($type === 'time' && $sample instanceof Sample) {
            $parsed = BulkSampleRemarks::parse($sample->remarks);

            return [
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'value' => BulkSampleRemarks::timeForInput($parsed['collected_time']),
                'time' => null,
            ];
        }

        if ($type === 'datetime') {
            $time = trim((string) ($jobOrder->sampling_time ?? ''));

            return [
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'value' => $jobOrder->sampling_date?->format('Y-m-d') ?? '',
                'time' => $time === '' ? '' : substr($time, 0, 5),
            ];
        }

        if ($sample instanceof Sample && in_array($key, ['location', 'sample_point'], true)) {
            $parsed = BulkSampleRemarks::parse($sample->remarks);
            $value = $parsed[$key];
            if ($key === 'sample_point' && $value === '' && $formCode === 'LSP-7.8-FO5') {
                $value = 'Faucet';
            }

            return [
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'value' => $value,
                'time' => null,
            ];
        }

        $stored = match ($key) {
            'wastewater_source' => $jobOrder->wastewater_source,
            'sampling_point' => $jobOrder->sampling_point,
            'customer_address' => $jobOrder->customer_address,
            'sampling_site' => $jobOrder->sampling_site,
            'specimen' => $jobOrder->specimen,
            'sample_collected_by' => $jobOrder->sample_collected_by,
            default => null,
        };

        $value = self::printedText($stored);
        if ($key === 'sampling_point' && $value === '' && $formCode === 'LSP-7.8-FO5') {
            $value = 'Faucet';
        }

        return [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'value' => $value,
            'time' => null,
        ];
    }

    private static function printedText(mixed $value): string
    {
        $trimmed = trim((string) $value);
        if (preg_match('/^others\s*:\s*(.+)$/i', $trimmed, $matches) === 1) {
            return trim($matches[1]);
        }

        return $trimmed;
    }
}
