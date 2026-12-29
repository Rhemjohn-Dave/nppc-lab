<?php

namespace App\Support;

use App\Enums\AnalysisPackageReportLayout;
use App\Enums\ControlledFormFieldType;
use App\Models\AnalysisPackage;
use App\Models\AnalysisType;
use App\Models\ControlledForm;
use App\Models\ControlledFormRevision;
use App\Models\JobOrder;
use App\Models\JobOrderAnalysis;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class DynamicTestMatrix
{
    /**
     * Default matrix matches the Proximate Analysis Result Form
     * (LSP 7.8 F016): TEST | Control Number.
     *
     * @return array<string, mixed>
     */
    public static function defaultConfig(): array
    {
        return [
            'columns' => [
                [
                    'key' => 'test',
                    'label' => 'TEST',
                    'width_pct' => 55,
                    'align' => 'C',
                    'header_align' => 'C',
                ],
                [
                    'key' => 'result',
                    'label' => 'Control Number',
                    'sublabel' => "Sample Description:\nSS:",
                    'sublabel_align' => 'C',
                    'width_pct' => 45,
                    'align' => 'C',
                    'header_align' => 'C',
                ],
            ],
            'row_height_mm' => 9,
            'header_row' => true,
            'header_row_height_mm' => 14,
            'border' => true,
            'preview_rows' => 8,
            'test_name_bold' => true,
            'header_bold' => true,
            'method_font_size' => 7,
        ];
    }

    /**
     * Column/layout preset for a controlled form (package or form_code aware).
     *
     * @return array<string, mixed>
     */
    public static function configForForm(?ControlledForm $form): array
    {
        if ($form === null) {
            return self::defaultConfig();
        }

        $form->loadMissing('analysisPackage');

        return self::configForPackage($form->analysisPackage, $form->form_code);
    }

    /**
     * Column/layout preset for a bound analysis package (or form_code hint).
     *
     * @return array<string, mixed>
     */
    public static function configForPackage(?AnalysisPackage $package, ?string $formCode = null): array
    {
        $code = $package?->code;
        $resolvedFormCode = $formCode ?? $package?->form_code;

        if (
            $code === 'PKG-DW-PHYSICO'
            || $resolvedFormCode === 'LSP-7.8-FO37'
            || $resolvedFormCode === 'LSP-7.8-FO3'
        ) {
            return self::drinkingWaterPhysicoConfig();
        }

        if (in_array($resolvedFormCode, ['LSP-7.8-FO2', 'LSP-7.8-FO2R', 'LSP-7.8-FO2A', 'LSP-7.8-FO2B'], true)) {
            return self::wastewaterPhysicoConfig();
        }

        if ($resolvedFormCode === 'LSP-7.8-F016-WA') {
            return self::waterActivityConfig();
        }

        if ($resolvedFormCode === 'LSP-7.8-F016-CAP') {
            return self::chloramphenicolConfig();
        }

        if ($resolvedFormCode === 'LSP-7.8-F016-NO2') {
            return self::nitriteConfig();
        }

        return self::defaultConfig();
    }

    /**
     * FO2 Issue 18 matrix must stay TEST | METHOD | RESULTS (no Remarks).
     * Designer saves can otherwise reintroduce a stale Remarks column from an older session.
     *
     * @param  array<string, mixed>|null  $tableConfig
     * @return array<string, mixed>|null
     */
    public static function normalizeStoredTableConfig(
        string $fieldName,
        ?ControlledFormFieldType $fieldType,
        mixed $tableConfig,
        ?ControlledForm $form = null,
    ): mixed {
        $isMatrix = $fieldType === ControlledFormFieldType::DynamicTestMatrix
            || ($fieldType === null && is_array($tableConfig));

        if (! $isMatrix) {
            return $tableConfig;
        }

        if (is_array($tableConfig)
            && array_key_exists('method_font_size', $tableConfig)
            && (! is_numeric($tableConfig['method_font_size']) || (float) $tableConfig['method_font_size'] <= 0)
        ) {
            unset($tableConfig['method_font_size']);
        }

        $isFo2Matrix = in_array($fieldName, ['ww_fo2_matrix', 'ww_fo2a_matrix', 'ww_fo2b_matrix'], true)
            || in_array($form?->form_code, ['LSP-7.8-FO2', 'LSP-7.8-FO2R', 'LSP-7.8-FO2A', 'LSP-7.8-FO2B'], true);
        $isWaMatrix = $fieldName === 'water_activity_f016_matrix'
            || $form?->form_code === 'LSP-7.8-F016-WA';
        $isCapMatrix = $fieldName === 'chloramphenicol_f016_matrix'
            || $form?->form_code === 'LSP-7.8-F016-CAP';
        $isNo2Matrix = $fieldName === 'nitrite_f016_matrix'
            || $form?->form_code === 'LSP-7.8-F016-NO2';
        $isLockedResidueMatrix = $isWaMatrix || $isCapMatrix || $isNo2Matrix;

        if (! $isFo2Matrix && ! $isLockedResidueMatrix) {
            return $tableConfig;
        }

        $preset = match (true) {
            $isNo2Matrix => self::nitriteConfig(),
            $isCapMatrix => self::chloramphenicolConfig(),
            $isWaMatrix => self::waterActivityConfig(),
            default => self::wastewaterPhysicoConfig(),
        };
        if (! is_array($tableConfig)) {
            return $preset;
        }

        $storedByKey = [];
        foreach ($tableConfig['columns'] ?? [] as $column) {
            if (! is_array($column) || ! isset($column['key'])) {
                continue;
            }
            $key = (string) $column['key'];
            if ($key === 'remarks') {
                continue;
            }
            $storedByKey[$key] = $column;
        }

        $columns = [];
        foreach ($preset['columns'] as $presetColumn) {
            $key = (string) $presetColumn['key'];
            $stored = $storedByKey[$key] ?? [];

            if ($isLockedResidueMatrix) {
                // Hard-lock official headers; Milk-style result labels must not overwrite.
                $mergedColumn = array_merge($presetColumn, array_intersect_key($stored, array_flip([
                    'align',
                    'header_align',
                    'font_size',
                    'header_font_size',
                    'width_pct',
                ])));
                unset($mergedColumn['label_data_source'], $mergedColumn['sublabel_data_source']);
                $columns[] = $mergedColumn;

                continue;
            }

            // Keep designer alignment / fonts; force FO2 keys and default labels/widths.
            $columns[] = array_merge($presetColumn, array_intersect_key($stored, array_flip([
                'align',
                'header_align',
                'sublabel_align',
                'sublabel',
                'sublabels',
                'font_size',
                'header_font_size',
                'width_pct',
                'label',
            ])));
        }

        $merged = array_merge($tableConfig, [
            'columns' => $columns,
        ]);

        // Residue presets lock preview_rows; FO2 keeps the designer's Preview rows value.
        $storedPreviewRows = $tableConfig['preview_rows'] ?? null;
        if ($isLockedResidueMatrix && isset($preset['preview_rows'])) {
            $merged['preview_rows'] = $preset['preview_rows'];
        } elseif (is_numeric($storedPreviewRows) && (int) $storedPreviewRows > 0) {
            $merged['preview_rows'] = (int) $storedPreviewRows;
        } elseif (isset($preset['preview_rows'])) {
            $merged['preview_rows'] = $preset['preview_rows'];
        }

        // Residue sheets: keep official headers; do not force designer preview_data placeholders.
        if ($isLockedResidueMatrix && array_key_exists('stretch_body', $preset)) {
            $merged['stretch_body'] = $preset['stretch_body'];
        }

        // FO2 flowing footer (notes/signatories) anchors under natural matrix height.
        if ($isFo2Matrix && array_key_exists('stretch_body', $preset)) {
            $merged['stretch_body'] = $preset['stretch_body'];
        }

        if ($isLockedResidueMatrix) {
            unset($merged['preview_data']);
        }

        return $merged;
    }

    /**
     * Replace matrix column header labels/sublabels from fill-value data sources.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, mixed>  $values
     * @return list<array<string, mixed>>
     */
    public static function resolveHeaderSources(array $columns, array $values): array
    {
        return array_map(function (array $column) use ($values): array {
            $labelKey = isset($column['label_data_source']) ? trim((string) $column['label_data_source']) : '';
            if ($labelKey !== '' && array_key_exists($labelKey, $values)) {
                $resolved = trim((string) ($values[$labelKey] ?? ''));
                if ($resolved !== '') {
                    $column['label'] = $resolved;
                }
            }

            $sublabelKey = isset($column['sublabel_data_source']) ? trim((string) $column['sublabel_data_source']) : '';
            if ($sublabelKey !== '' && array_key_exists($sublabelKey, $values)) {
                $resolved = trim((string) ($values[$sublabelKey] ?? ''));
                if ($resolved !== '') {
                    $column['sublabel'] = $resolved;
                    unset($column['sublabels']);
                }
            }

            if (isset($column['sublabels']) && is_array($column['sublabels'])) {
                $column['sublabels'] = array_map(function ($line) use ($values) {
                    if (! is_array($line)) {
                        return $line;
                    }
                    $source = isset($line['data_source']) ? trim((string) $line['data_source']) : '';
                    if ($source === '' || ! array_key_exists($source, $values)) {
                        return $line;
                    }
                    $resolved = trim((string) ($values[$source] ?? ''));
                    if ($resolved === '') {
                        return $line;
                    }

                    return array_merge($line, ['text' => $resolved]);
                }, $column['sublabels']);
            }

            return $column;
        }, $columns);
    }

    /**
     * Designer / sample preview rows from the form's bound package or types.
     *
     * @return list<array{test: string, test_method?: string|null, method?: string|null, acceptable_values?: string|null, result?: string|null, sample_1?: string|null, sample_2?: string|null, remarks?: string|null}>
     */
    public static function previewRowsForForm(?ControlledForm $form): array
    {
        if ($form?->form_code === 'LSP-7.8-FO28') {
            return self::metalsFo28SampleRows();
        }

        if ($form?->form_code === 'LSP-7.8-FO2B') {
            return self::wastewaterPhysicoCoastalSampleRows();
        }

        if ($form === null) {
            return self::sampleRows();
        }

        $form->loadMissing(['analysisPackage.analysisTypes', 'analysisTypes']);

        if ($form->analysisPackage) {
            return self::previewRowsForPackage($form->analysisPackage);
        }

        return self::previewRowsForTypeIds($form->orderedTypeIds(), $form->analysisTypes);
    }

    /**
     * Same row set the Form Designer canvas uses (mirrors resources/js matrixPreviewData).
     * Keeps sample PDF preview height / anchored footers aligned with the designer.
     *
     * @param  array<string, mixed>  $config
     * @param  list<array<string, mixed>>  $baseRows  Catalog/package rows from previewRowsForForm
     * @return list<array<string, mixed>>
     */
    public static function previewRowsForDesignerConfig(array $config, array $baseRows): array
    {
        $stored = [];
        foreach (is_array($config['preview_data'] ?? null) ? $config['preview_data'] : [] as $row) {
            if (is_array($row)) {
                $stored[] = $row;
            }
        }

        $source = $baseRows !== [] ? $baseRows : self::sampleRows();
        // Designer "Preview rows" is a hard cap (e.g. 7 of 20 package members for spacing checks).
        $desired = isset($config['preview_rows']) && is_numeric($config['preview_rows']) && (int) $config['preview_rows'] > 0
            ? (int) $config['preview_rows']
            : max(count($source), count($stored));

        $count = min($desired, max(count($source), count($stored) > 0 ? count($stored) : count($source)));
        $preserveKeys = [
            'test',
            'test_method',
            'method',
            'acceptable_values',
            'test_detail',
            'row_span_group',
            'row_span_role',
        ];

        $rows = [];
        for ($index = 0; $index < $count; $index++) {
            $base = is_array($source[$index] ?? null) ? $source[$index] : [];
            $override = is_array($stored[$index] ?? null) ? $stored[$index] : [];
            $merged = $base;

            foreach ($override as $key => $value) {
                $key = (string) $key;
                $empty = $value === null || (is_string($value) && trim($value) === '');
                if ($empty && in_array($key, $preserveKeys, true)) {
                    continue;
                }
                $merged[$key] = $value === null ? '' : (is_scalar($value) ? (string) $value : $value);
            }

            $rows[] = self::sanitizeRawFinishAcceptableValues($merged);
        }

        return $rows;
    }

    /**
     * Whether a types-only form should render as a dynamic matrix (no package layout flag).
     */
    public static function formUsesMatrix(?ControlledForm $form, ?ControlledFormRevision $revision = null): bool
    {
        if ($form === null) {
            return false;
        }

        $form->loadMissing('analysisPackage');
        if (self::packageUsesMatrix($form->analysisPackage)) {
            return true;
        }

        $revision ??= $form->activeRevision();
        $revision?->loadMissing('fields');

        return $form->analysis_package_id === null
            && self::revisionUsesMatrix($revision);
    }

    /**
     * Selected job lines in the form's bound type print order (types-only matrix).
     *
     * @return Collection<int, JobOrderAnalysis>
     */
    public static function orderedSelectedAnalysesForForm(JobOrder $jobOrder, ControlledForm $form): Collection
    {
        $jobOrder->loadMissing(['analyses.analysisType', 'analyses.assignee']);
        $form->loadMissing('analysisPackage');

        if ($form->analysisPackage) {
            return self::orderedSelectedAnalyses($jobOrder, $form->analysisPackage);
        }

        $byType = $jobOrder->analyses->keyBy(
            fn (JobOrderAnalysis $line): int => (int) $line->analysis_type_id,
        );

        $typeIds = $form->orderedTypeIds();
        if (in_array((string) $form->form_code, ['LSP-7.8-FO2', 'LSP-7.8-FO2R', 'LSP-7.8-FO2A', 'LSP-7.8-FO2B'], true)) {
            $panelIds = $jobOrder->analyses
                ->filter(fn (JobOrderAnalysis $line): bool => OfficialAnalysisCatalog::isWastewaterPhysicoPanelCode(
                    $line->analysisType?->code,
                ))
                ->map(fn (JobOrderAnalysis $line): int => (int) $line->analysis_type_id)
                ->all();
            $typeIds = array_values(array_unique([...$typeIds, ...$panelIds]));
        }

        return collect($typeIds)
            ->map(fn (int $typeId) => $byType->get($typeId))
            ->filter(fn ($line): bool => $line instanceof JobOrderAnalysis && ! $line->isSamplePreparation())
            ->values();
    }

    /**
     * @param  list<int>  $orderedTypeIds
     * @param  Collection<int, AnalysisType>|iterable<int, AnalysisType>  $types
     * @return list<array{test: string, test_method?: string|null, method?: string|null, acceptable_values?: string|null, result?: string|null, sample_1?: string|null, sample_2?: string|null, remarks?: string|null}>
     */
    public static function previewRowsForTypeIds(array $orderedTypeIds, iterable $types): array
    {
        $byId = collect($types)->keyBy(
            fn (AnalysisType $type): int => (int) $type->id,
        );

        $rows = collect($orderedTypeIds)
            ->flatMap(function (int $typeId) use ($byId): array {
                $type = $byId->get($typeId);
                if (! $type instanceof AnalysisType || $type->isSamplePreparation()) {
                    return [];
                }

                return self::previewRowsForAnalysisType($type);
            })
            ->values()
            ->all();

        return $rows !== [] ? $rows : self::sampleRows();
    }

    /**
     * @return list<array{test: string, test_method?: string|null, method?: string|null, acceptable_values?: string|null, result?: string|null, sample_1?: string|null, sample_2?: string|null, remarks?: string|null}>
     */
    private static function previewRowsForAnalysisType(AnalysisType $type): array
    {
        $method = self::methodForAnalysisType($type);
        $detail = self::testDetailForType($type);

        if (OfficialAnalysisCatalog::usesRawFinishResults($type->code)) {
            return self::previewVariantRows(
                (string) $type->code,
                (string) $type->name,
                $method,
                $detail,
                ['raw', 'finish'],
            );
        }

        if (OfficialAnalysisCatalog::usesResidualChlorineResults($type->code)) {
            return self::previewVariantRows(
                (string) $type->code,
                (string) $type->name,
                $method,
                $detail,
                ['finish', 'chlorinated', 'raw'],
                rawResultDash: true,
            );
        }

        $testName = (string) $type->name;
        $code = (string) ($type->code ?? '');
        if (str_starts_with($code, 'MT-') && $code !== 'MT-17' && ! str_contains($testName, '(ppm)')) {
            $testName .= ' (ppm)';
        }
        if (OfficialAnalysisCatalog::isWastewaterPhysicoPanelCode($type->code)) {
            $testName = OfficialAnalysisCatalog::wastewaterTestLabelWithFootnote(
                $testName,
                OfficialAnalysisCatalog::wastewaterAccreditationFootnoteTier($type->code),
            );
        }

        return [[
            'test' => $testName,
            'test_method' => $method,
            'test_detail' => $detail,
            'method' => $method,
            'acceptable_values' => self::acceptableValuesForAnalysisType($type),
            'result' => '',
            'sample_1' => '',
            'sample_2' => null,
            'remarks' => null,
        ]];
    }

    /**
     * @param  list<string>  $variants
     * @return list<array<string, mixed>>
     */
    private static function previewVariantRows(
        string $code,
        string $baseName,
        ?string $method,
        ?string $detail,
        array $variants,
        bool $rawResultDash = false,
    ): array {
        $group = 'preview-'.strtolower($code);
        $rows = [];
        foreach ($variants as $index => $key) {
            $isStart = $index === 0;
            $isRawDash = $rawResultDash && $key === 'raw';
            $rows[] = [
                'test' => $baseName,
                'test_method' => $method,
                'test_detail' => $isStart ? $detail : null,
                'method' => $method,
                'acceptable_values' => OfficialAnalysisCatalog::acceptableValuesForCodeVariant($code, $key),
                'result' => $isRawDash ? '-' : '',
                'sample_1' => $isRawDash ? '-' : '',
                'sample_2' => null,
                'remarks' => null,
                'row_span_group' => $group,
                'row_span_role' => $isStart ? 'start' : 'continue',
                'row_variant' => $key,
            ];
        }

        return $rows;
    }

    /**
     * Columns that visually rowspan across a Raw/Finish pair (no mid horizontal rule).
     *
     * @return list<string>
     */
    public static function rowSpanColumnKeys(): array
    {
        // Results + Acceptable Values + Remarks stay split (Raw / Finish); Test/Method rowspan.
        return ['test', 'method'];
    }

    public static function isRowSpanColumnKey(string $key): bool
    {
        return in_array($key, self::rowSpanColumnKeys(), true);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function rowSpanGroup(array $row): ?string
    {
        $group = trim((string) ($row['row_span_group'] ?? ''));

        return $group !== '' ? $group : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function rowSpanRole(array $row): ?string
    {
        $role = strtolower(trim((string) ($row['row_span_role'] ?? '')));

        return in_array($role, ['start', 'continue'], true) ? $role : null;
    }

    /**
     * @param  array<string, mixed>  $start
     * @param  array<string, mixed>  $continue
     */
    public static function rowsFormSpanPair(array $start, array $continue): bool
    {
        return self::rowContinuesSpan($start, $continue);
    }

    /**
     * Whether $next is a continue row in the same span group as $start.
     *
     * @param  array<string, mixed>  $start
     * @param  array<string, mixed>  $next
     */
    public static function rowContinuesSpan(array $start, array $next): bool
    {
        $group = self::rowSpanGroup($start);

        return $group !== null
            && self::rowSpanRole($start) === 'start'
            && self::rowSpanGroup($next) === $group
            && self::rowSpanRole($next) === 'continue';
    }

    /**
     * Number of consecutive span rows starting at $startIndex (1 when not a span start).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function spanGroupLength(array $rows, int $startIndex): int
    {
        $start = $rows[$startIndex] ?? null;
        if (! is_array($start) || self::rowSpanRole($start) !== 'start') {
            return 1;
        }

        $length = 1;
        for ($i = $startIndex + 1; $i < count($rows); $i++) {
            $next = $rows[$i] ?? null;
            if (! is_array($next) || ! self::rowContinuesSpan($start, $next)) {
                break;
            }
            $length++;
        }

        return $length;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function rowVariant(array $row): ?string
    {
        $variant = strtolower(trim((string) ($row['row_variant'] ?? '')));

        return $variant !== '' ? $variant : null;
    }

    /**
     * Key under which a body row's height override is stored in table_config.row_heights_mm.
     *
     * @param  array<string, mixed>  $row
     */
    public static function rowHeightKey(array $row): string
    {
        return mb_strtolower(trim((string) ($row['test'] ?? '')));
    }

    /**
     * Designer text-edit match key (test name + optional Raw/Finish role).
     *
     * @param  array<string, mixed>  $row
     */
    public static function rowEditKey(array $row): string
    {
        $base = self::rowHeightKey($row);
        $variant = self::rowVariant($row);
        if ($variant !== null) {
            return $base.'|'.$variant;
        }
        $role = self::rowSpanRole($row);

        return $role !== null ? $base.'|'.$role : $base;
    }

    /**
     * Minimum height for one body row: a designer per-row override when set, else the table row height.
     * Text that needs more room still grows the row.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $row
     */
    public static function rowMinHeightMm(array $config, array $row, float $base): float
    {
        $overrides = $config['row_heights_mm'] ?? null;
        $key = self::rowHeightKey($row);
        if (! is_array($overrides) || $key === '' || ! isset($overrides[$key]) || ! is_numeric($overrides[$key])) {
            return $base;
        }

        return max(1.0, (float) $overrides[$key]);
    }

    /**
     * Apply text edited on the designer canvas (`preview_data`) to printed rows, matched by test name.
     * Only descriptive columns are replaced; job data such as results is never overridden.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $config
     * @return list<array<string, mixed>>
     */
    public static function applyDesignerTextEdits(array $rows, array $config): array
    {
        $edits = [];
        foreach (is_array($config['preview_data'] ?? null) ? $config['preview_data'] : [] as $edit) {
            if (! is_array($edit)) {
                continue;
            }
            $key = self::rowEditKey($edit);
            if ($key === '' || $key === '|start' || $key === '|continue') {
                continue;
            }
            $edits[$key] ??= $edit;
        }

        if ($edits === []) {
            return $rows;
        }

        return array_map(function ($row) use ($edits) {
            if (! is_array($row)) {
                return $row;
            }

            $key = self::rowEditKey($row);
            $usedBaseFallback = false;
            if (! isset($edits[$key])) {
                // Span pairs without role on an edit still match by base test name for shared columns.
                $base = self::rowHeightKey($row);
                if ($base === '' || ! isset($edits[$base])) {
                    return $row;
                }
                $edit = $edits[$base];
                $usedBaseFallback = true;
            } else {
                $edit = $edits[$key];
            }

            foreach (['test_method', 'method', 'acceptable_values', 'test_detail'] as $column) {
                // Raw/Finish keep distinct limits; do not copy Acceptable Values via base-name fallback.
                if ($usedBaseFallback && $column === 'acceptable_values' && self::rowSpanRole($row) !== null) {
                    continue;
                }
                $value = $edit[$column] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $row[$column] = $value;
                }
            }

            return self::sanitizeRawFinishAcceptableValues($row);
        }, $rows);
    }

    /**
     * Ensure Raw does not keep the Finish limit text (and vice versa) when both were stored together.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function sanitizeRawFinishAcceptableValues(array $row): array
    {
        $role = self::rowSpanRole($row);
        if ($role === null) {
            return $row;
        }

        $code = self::rawFinishCodeFromTestName((string) ($row['test'] ?? ''));
        if ($code === null) {
            return $row;
        }

        $row['acceptable_values'] = OfficialAnalysisCatalog::acceptableValuesForCodeRole(
            $code,
            $role,
            isset($row['acceptable_values']) ? (string) $row['acceptable_values'] : null,
            self::rowVariant($row),
        );

        return $row;
    }

    /**
     * Infer variant-matrix catalog code from matrix test label when analysis type is absent.
     */
    public static function rawFinishCodeFromTestName(string $test): ?string
    {
        $test = mb_strtolower(trim($test));
        if ($test === '') {
            return null;
        }
        if (str_contains($test, 'total dissolved solids')) {
            return 'DW-03';
        }
        // Exact "ph" or labels that start with "ph" (e.g. "pH") — avoid matching "phosphate".
        if ($test === 'ph' || str_starts_with($test, 'ph ') || str_starts_with($test, 'ph(')) {
            return 'DW-02';
        }
        if (str_contains($test, 'residual chlorine')) {
            return 'DW-05';
        }

        return null;
    }

    /**
     * Extra spacing (mm) added to every body row (designer "drag the table's last line").
     *
     * @param  array<string, mixed>  $config
     */
    public static function rowExtraMm(array $config): float
    {
        $extra = $config['row_extra_mm'] ?? 0;

        return is_numeric($extra) ? max(0.0, (float) $extra) : 0.0;
    }

    /**
     * Distribute leftover field-box body height across drawn rows (Designer WYSIWYG).
     * Does not invent empty rows — only stretches rows that will print.
     *
     * @param  list<float>  $naturalHeightsMm
     * @return list<float>
     */
    public static function stretchBodyRowHeights(array $naturalHeightsMm, float $availableBodyMm): array
    {
        $count = count($naturalHeightsMm);
        if ($count === 0) {
            return [];
        }

        $naturalTotal = array_sum($naturalHeightsMm);
        if ($availableBodyMm <= 0 || $naturalTotal <= 0) {
            return array_values($naturalHeightsMm);
        }

        if ($naturalTotal >= $availableBodyMm - 0.05) {
            return array_values($naturalHeightsMm);
        }

        $extraEach = ($availableBodyMm - $naturalTotal) / $count;

        return array_map(
            static fn (float $natural): float => $natural + $extraEach,
            array_values($naturalHeightsMm),
        );
    }

    /**
     * Normalize column width_pct values so they sum to 100.
     * Designer HTML tables always fill the field box; PDF must do the same
     * even when stored percentages are incomplete (e.g. 41+45=86).
     *
     * @param  list<array<string, mixed>>  $columns
     * @return list<float>
     */
    public static function normalizedWidthPercentages(array $columns): array
    {
        $count = count($columns);
        if ($count === 0) {
            return [];
        }

        $raw = [];
        $sum = 0.0;
        foreach ($columns as $index => $column) {
            $pct = is_array($column) ? (float) ($column['width_pct'] ?? 0) : 0.0;
            $raw[$index] = $pct > 0 ? $pct : 0.0;
            $sum += $raw[$index];
        }

        if ($sum <= 0) {
            $equal = 100 / $count;

            return array_fill(0, $count, $equal);
        }

        $normalized = [];
        $running = 0.0;
        $lastPositiveIndex = null;
        foreach ($raw as $index => $pct) {
            if ($pct <= 0) {
                $normalized[$index] = 0.0;

                continue;
            }

            $lastPositiveIndex = $index;
            $value = 100 * ($pct / $sum);
            $normalized[$index] = $value;
            $running += $value;
        }

        if ($lastPositiveIndex !== null) {
            $normalized[$lastPositiveIndex] += 100 - $running;
        }

        return array_values($normalized);
    }

    /**
     * Absolute column widths in the same unit as $totalWidth (typically mm).
     *
     * @param  list<array<string, mixed>>  $columns
     * @return list<float>
     */
    public static function normalizedColumnWidths(array $columns, float $totalWidth): array
    {
        $percentages = self::normalizedWidthPercentages($columns);
        $count = count($percentages);
        if ($count === 0 || $totalWidth <= 0) {
            return array_fill(0, $count, 0.0);
        }

        $widths = [];
        $running = 0.0;
        $lastPositiveIndex = null;
        foreach ($percentages as $index => $pct) {
            if ($pct <= 0) {
                $widths[$index] = 0.0;

                continue;
            }

            $lastPositiveIndex = $index;
            $width = $totalWidth * ($pct / 100);
            $widths[$index] = $width;
            $running += $width;
        }

        if ($lastPositiveIndex !== null) {
            $widths[$lastPositiveIndex] += $totalWidth - $running;
        }

        return array_values($widths);
    }

    public static function revisionUsesMatrix(ControlledFormRevision $revision): bool
    {
        $revision->loadMissing('fields');

        return $revision->fields->contains(
            fn ($field) => $field->field_type === ControlledFormFieldType::DynamicTestMatrix,
        );
    }

    public static function packageUsesMatrix(?AnalysisPackage $package): bool
    {
        return $package !== null
            && $package->report_layout === AnalysisPackageReportLayout::DynamicMatrix;
    }

    /**
     * @return Collection<int, JobOrderAnalysis>
     */
    public static function orderedSelectedAnalyses(JobOrder $jobOrder, AnalysisPackage $package): Collection
    {
        $jobOrder->loadMissing(['analyses.analysisType', 'analyses.assignee']);

        $byType = $jobOrder->analyses->keyBy(
            fn (JobOrderAnalysis $line): int => (int) $line->analysis_type_id,
        );

        return collect($package->orderedTypeIds())
            ->map(fn (int $typeId) => $byType->get($typeId))
            ->filter(fn ($line): bool => $line instanceof JobOrderAnalysis && ! $line->isSamplePreparation())
            ->values();
    }

    public static function methodForAnalysisType(?AnalysisType $type): ?string
    {
        if ($type === null) {
            return null;
        }

        $stored = trim((string) ($type->method ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        return OfficialAnalysisCatalog::methodForCode($type->code);
    }

    /**
     * Printed Result cell: measured value (+ unit) and Pass/Fail when both exist.
     */
    public static function formatPrintedResult(
        ?string $measured,
        ?string $unit = null,
        ?string $passFail = null,
    ): ?string {
        $value = trim((string) ($measured ?? ''));
        if ($value !== '' && filled($unit)) {
            $value = trim($value.' '.trim((string) $unit));
        }

        $outcome = trim((string) ($passFail ?? ''));
        if ($value !== '' && $outcome !== '') {
            return $value.' ('.$outcome.')';
        }
        if ($value !== '') {
            return $value;
        }
        if ($outcome !== '') {
            return $outcome;
        }

        return null;
    }

    /**
     * @param  Collection<int, JobOrderAnalysis>  $ordered
     * @return list<array{test: string, test_method?: string|null, method?: string|null, acceptable_values?: string|null, result?: string|null, pass_fail?: string|null, sample_1?: string|null, sample_2?: string|null, remarks?: string|null}>
     */
    public static function buildRows(Collection $ordered): array
    {
        $rows = [];
        foreach ($ordered as $line) {
            if (! $line instanceof JobOrderAnalysis) {
                continue;
            }

            $code = $line->analysisType?->code;
            if (OfficialAnalysisCatalog::usesRawFinishResults($code)) {
                foreach (self::buildRawFinishRows($line) as $row) {
                    $rows[] = $row;
                }

                continue;
            }

            if (OfficialAnalysisCatalog::usesResidualChlorineResults($code)) {
                foreach (self::buildResidualChlorineRows($line) as $row) {
                    $rows[] = $row;
                }

                continue;
            }

            $rows[] = self::buildSingleRow($line);
        }

        return $rows;
    }

    /**
     * @return array{test: string, test_method?: string|null, method?: string|null, acceptable_values?: string|null, result?: string|null, pass_fail?: string|null, sample_1?: string|null, sample_2?: string|null, remarks?: string|null}
     */
    private static function buildSingleRow(JobOrderAnalysis $line): array
    {
        $requiresPassFail = (bool) ($line->analysisType?->requires_pass_fail);
        $passFail = $requiresPassFail && filled($line->result_pass_fail)
            ? (string) $line->result_pass_fail
            : null;
        $value = self::formatPrintedResult(
            $line->result_value,
            $line->result_unit,
            $passFail,
        );
        $measuredOnly = self::formatPrintedResult(
            $line->result_value,
            $line->result_unit,
        );
        $method = filled($line->result_method)
            ? (string) $line->result_method
            : self::methodForAnalysisType($line->analysisType);
        $acceptable = self::acceptableValuesForAnalysisType($line->analysisType);

        $code = $line->analysisType?->code;
        $testName = (string) $line->name;
        if (is_string($code) && str_starts_with($code, 'MT-') && $code !== 'MT-17' && ! str_contains($testName, '(ppm)')) {
            $testName .= ' (ppm)';
        }
        if (OfficialAnalysisCatalog::isWastewaterPhysicoPanelCode($code)) {
            $testName = OfficialAnalysisCatalog::wastewaterTestLabelWithFootnote(
                $testName,
                OfficialAnalysisCatalog::resolveWastewaterAccreditationFootnote(
                    $line->accreditation_footnote,
                    $code,
                ),
            );
        }

        $remarks = filled($line->result_remarks) ? (string) $line->result_remarks : null;
        // Formal Pass/Fail owns the Remarks outcome; drop redundant shortcut copies.
        if ($passFail !== null && $remarks !== null && strcasecmp(trim($remarks), $passFail) === 0) {
            $remarks = null;
        }

        return [
            'test' => $testName,
            'test_method' => $method,
            'test_detail' => self::testDetailForAnalysis($line),
            'method' => $method,
            'acceptable_values' => $acceptable,
            'result' => $value,
            'result_value' => $measuredOnly,
            'pass_fail' => $passFail,
            'sample_1' => $value,
            'sample_2' => null,
            'remarks' => $remarks,
        ];
    }

    /**
     * DW-02 / DW-03 Raw/Finish assays: two sub-rows; Test/Method rowspan on print.
     *
     * @return list<array<string, mixed>>
     */
    private static function buildRawFinishRows(JobOrderAnalysis $line): array
    {
        $code = (string) ($line->analysisType?->code ?? '');
        $method = filled($line->result_method)
            ? (string) $line->result_method
            : self::methodForAnalysisType($line->analysisType);
        $baseName = (string) $line->name;
        $detail = self::testDetailForAnalysis($line);
        $unit = $line->result_unit;
        $group = 'rawfinish-'.strtolower($code !== '' ? $code : 'x').'-'.(string) ($line->id ?? '0');
        $remarksRaw = filled($line->result_remarks_raw)
            ? (string) $line->result_remarks_raw
            : (filled($line->result_remarks) ? (string) $line->result_remarks : null);
        $remarksFinish = filled($line->result_remarks_finish)
            ? (string) $line->result_remarks_finish
            : null;
        $requiresPassFail = (bool) ($line->analysisType?->requires_pass_fail);
        $passFail = $requiresPassFail && filled($line->result_pass_fail)
            ? (string) $line->result_pass_fail
            : null;

        $variants = [
            [
                'key' => 'raw',
                'role' => 'start',
                'measured' => $line->result_raw,
                'remarks' => $remarksRaw,
            ],
            [
                'key' => 'finish',
                'role' => 'continue',
                'measured' => $line->result_finish,
                'remarks' => $remarksFinish,
            ],
        ];

        $rows = [];
        foreach ($variants as $variant) {
            $measuredOnly = self::formatPrintedResult($variant['measured'], $unit);
            // Never fall back to the combined catalog blob (Raw+Finish on one line).
            $acceptable = OfficialAnalysisCatalog::acceptableValuesForCodeVariant($code, $variant['key']);
            $isStart = $variant['role'] === 'start';
            $hasMeasured = filled($variant['measured']);

            $rows[] = [
                'test' => $baseName,
                'test_method' => $method,
                'test_detail' => $isStart ? $detail : null,
                'method' => $method,
                'acceptable_values' => $acceptable,
                'result' => $measuredOnly,
                'result_value' => $measuredOnly,
                'pass_fail' => $hasMeasured ? $passFail : null,
                'sample_1' => $measuredOnly,
                'sample_2' => null,
                'remarks' => $variant['remarks'],
                'row_span_group' => $group,
                'row_span_role' => $variant['role'],
                'row_variant' => $variant['key'],
            ];
        }

        return $rows;
    }

    /**
     * DW-05 Residual Chlorine: exclusive Finish | Chlorinated | Raw (dash only in Raw mode).
     *
     * @return list<array<string, mixed>>
     */
    private static function buildResidualChlorineRows(JobOrderAnalysis $line): array
    {
        $code = (string) ($line->analysisType?->code ?? 'DW-05');
        $method = filled($line->result_method)
            ? (string) $line->result_method
            : self::methodForAnalysisType($line->analysisType);
        $baseName = (string) $line->name;
        $detail = self::testDetailForAnalysis($line);
        $unit = $line->result_unit;
        $group = 'cl-'.strtolower($code !== '' ? $code : 'dw-05').'-'.(string) ($line->id ?? '0');
        $requiresPassFail = (bool) ($line->analysisType?->requires_pass_fail);
        $passFail = $requiresPassFail && filled($line->result_pass_fail)
            ? (string) $line->result_pass_fail
            : null;

        [$rawMode, $finishValue, $chlorinatedValue] = OfficialAnalysisCatalog::normalizeResidualChlorineEncode(
            $line->result_raw,
            $line->result_finish,
            $line->result_chlorinated,
        );
        $isRawMode = $rawMode !== null;
        $isFinishMode = ! $isRawMode && $finishValue !== null;
        $isChlorinatedMode = ! $isRawMode && ! $isFinishMode && $chlorinatedValue !== null;

        $finishRemarks = $isFinishMode
            ? (filled($line->result_remarks_finish)
                ? (string) $line->result_remarks_finish
                : (filled($line->result_remarks) ? (string) $line->result_remarks : null))
            : null;
        $chlorinatedRemarks = $isChlorinatedMode && filled($line->result_remarks_chlorinated)
            ? (string) $line->result_remarks_chlorinated
            : null;

        $variants = [
            [
                'key' => 'finish',
                'role' => 'start',
                'measured' => $isFinishMode ? $finishValue : null,
                'remarks' => $finishRemarks,
                'fixed' => null,
            ],
            [
                'key' => 'chlorinated',
                'role' => 'continue',
                'measured' => $isChlorinatedMode ? $chlorinatedValue : null,
                'remarks' => $chlorinatedRemarks,
                'fixed' => null,
            ],
            [
                'key' => 'raw',
                'role' => 'continue',
                'measured' => null,
                'remarks' => null,
                'fixed' => $isRawMode ? OfficialAnalysisCatalog::RESIDUAL_CHLORINE_RAW_SENTINEL : null,
            ],
        ];

        $rows = [];
        foreach ($variants as $variant) {
            $measuredOnly = $variant['fixed']
                ?? (self::formatPrintedResult($variant['measured'], $unit) ?? '');
            $acceptable = OfficialAnalysisCatalog::acceptableValuesForCodeVariant($code, $variant['key']);
            $isStart = $variant['role'] === 'start';
            $hasMeasured = filled($variant['measured']) || filled($variant['fixed']);

            $rows[] = [
                'test' => $baseName,
                'test_method' => $method,
                'test_detail' => $isStart ? $detail : null,
                'method' => $method,
                'acceptable_values' => $acceptable,
                'result' => $measuredOnly,
                'result_value' => $measuredOnly,
                'pass_fail' => $hasMeasured ? $passFail : null,
                'sample_1' => $measuredOnly,
                'sample_2' => null,
                'remarks' => $variant['remarks'],
                'row_span_group' => $group,
                'row_span_role' => $variant['role'],
                'row_variant' => $variant['key'],
            ];
        }

        return $rows;
    }

    /**
     * Sheets with a Remarks column print Pass/Fail there instead of after the Result value.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $columns
     * @return list<array<string, mixed>>
     */
    public static function placeOutcomeForColumns(array $rows, array $columns): array
    {
        $hasRemarks = false;
        foreach ($columns as $column) {
            if (is_array($column) && ($column['key'] ?? null) === 'remarks') {
                $hasRemarks = true;
                break;
            }
        }

        if (! $hasRemarks) {
            return $rows;
        }

        return array_map(function ($row) {
            if (! is_array($row)) {
                return $row;
            }

            $outcome = trim((string) ($row['pass_fail'] ?? ''));
            if ($outcome === '' || ! array_key_exists('result_value', $row)) {
                return $row;
            }

            if (($row['sample_1'] ?? null) === ($row['result'] ?? null)) {
                $row['sample_1'] = $row['result_value'];
            }
            $row['result'] = $row['result_value'];

            $existing = trim((string) ($row['remarks'] ?? ''));
            $row['remarks'] = self::mergeOutcomeIntoRemarks($outcome, $existing);

            return $row;
        }, $rows);
    }

    /**
     * Prefixed Pass/Fail into Remarks without duplicating when remarks already hold the same outcome
     * (e.g. legacy Remarks-shortcut "Passed" + formal result_pass_fail "Passed").
     */
    public static function mergeOutcomeIntoRemarks(string $outcome, string $existingRemarks): string
    {
        $outcome = trim($outcome);
        if ($outcome === '') {
            return trim($existingRemarks);
        }

        $existing = trim($existingRemarks);
        if ($existing === '') {
            return $outcome;
        }

        $parts = array_values(array_filter(
            array_map('trim', explode(';', $existing)),
            static fn (string $part): bool => $part !== '',
        ));

        while ($parts !== [] && strcasecmp($parts[0], $outcome) === 0) {
            array_shift($parts);
        }

        $rest = implode('; ', $parts);

        return $rest !== '' ? $outcome.'; '.$rest : $outcome;
    }

    /**
     * Every bound form test in slot order: requested lines print results, the rest print "-".
     *
     * @param  Collection<int, JobOrderAnalysis>  $ordered
     * @return list<array<string, mixed>>
     */
    public static function fullFormRowsWithDashes(Collection $ordered, ControlledForm $form): array
    {
        $form->loadMissing('analysisTypes');
        $prepTypeIds = $form->analysisTypes
            ->filter(fn (AnalysisType $type): bool => $type->isSamplePreparation())
            ->map(fn (AnalysisType $type): int => (int) $type->id)
            ->all();
        $typeIds = array_values(array_diff($form->orderedTypeIds(), $prepTypeIds));
        $typesById = $form->analysisTypes->keyBy(fn (AnalysisType $type): int => (int) $type->id);
        $byType = $ordered->keyBy(fn (JobOrderAnalysis $line): int => (int) $line->analysis_type_id);

        $rows = [];
        foreach ($typeIds as $typeId) {
            $line = $byType->get($typeId);
            if ($line instanceof JobOrderAnalysis) {
                // Raw/Finish assays expand to multiple matrix rows.
                foreach (self::buildRows(collect([$line])) as $row) {
                    $rows[] = $row;
                }

                continue;
            }

            $type = $typesById->get($typeId);
            if (! $type instanceof AnalysisType) {
                continue;
            }

            foreach (self::previewRowsForAnalysisType($type) as $catalog) {
                // Residual Chlorine: only Raw sub-row is dashed when the test is waived.
                if (OfficialAnalysisCatalog::usesResidualChlorineResults($type->code)) {
                    $isRawVariant = ($catalog['row_variant'] ?? null) === 'raw';
                    $dashOrBlank = $isRawVariant ? '-' : '';
                    $rows[] = array_merge($catalog, [
                        'result' => $dashOrBlank,
                        'result_value' => $dashOrBlank,
                        'pass_fail' => null,
                        'sample_1' => $dashOrBlank,
                        'remarks' => null,
                    ]);

                    continue;
                }

                $rows[] = array_merge($catalog, [
                    'result' => '-',
                    'result_value' => '-',
                    'pass_fail' => null,
                    'sample_1' => '-',
                    'remarks' => '-',
                ]);
            }
        }

        return $rows;
    }

    /**
     * Residue sheets (e.g. F016-NO2) print one matrix row per JO sample.
     * Control numbers follow SampleControlNumber; result comes from the bound analysis line.
     *
     * @param  Collection<int, JobOrderAnalysis>  $ordered
     * @return list<array<string, mixed>>
     */
    public static function buildSampleResidueRows(JobOrder $jobOrder, Collection $ordered): array
    {
        // Same rule as other dynamic matrices: no selected parameter → no matrix rows.
        if ($ordered->isEmpty()) {
            return [];
        }

        $jobOrder->loadMissing('samples');
        $samples = $jobOrder->samples->values();
        $template = self::buildRows($ordered)[0] ?? [
            'test' => '',
            'test_method' => null,
            'result' => null,
            'pass_fail' => null,
            'sample_1' => null,
            'sample_2' => null,
            'remarks' => null,
        ];

        $referenceNo = trim((string) ($jobOrder->reference_no ?? ''));
        $count = $samples->count();

        // No sample lines: one control-number row from the JO reference (single sample).
        if ($count === 0) {
            return [[
                ...$template,
                'control_no' => $referenceNo,
                'sample_description' => '',
            ]];
        }

        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $sample = $samples->get($i);
            $rows[] = [
                ...$template,
                'control_no' => SampleControlNumber::forIndex($referenceNo, $i, $count) ?? $referenceNo,
                'sample_description' => self::printedSampleDescription($sample) ?? '',
            ];
        }

        return $rows;
    }

    /**
     * Text for a result-sheet Sample Description: the saved description, or the
     * sample code when the customer left the description blank.
     */
    public static function printedSampleDescription(mixed $sample): ?string
    {
        if ($sample === null) {
            return null;
        }

        $description = trim((string) ($sample->description ?? ''));
        if ($description !== '') {
            return $description;
        }

        $code = trim((string) ($sample->sample_code ?? ''));

        return $code === '' ? null : $code;
    }

    /**
     * Optional second line under the test name (e.g. FO2 Time/Date of Analysis).
     */
    public static function testDetailForAnalysis(JobOrderAnalysis $line): ?string
    {
        $code = $line->analysisType?->code;
        $line->loadMissing('sample');
        $caption = OfficialAnalysisCatalog::wastewaterPhysicoAnalysisCaption(
            $code,
            $line->sample?->description,
        );
        if ($caption === null) {
            return null;
        }

        $stamp = self::formatAnalysisStamp($line->performed_at, $caption);

        return $stamp !== null ? "{$caption}: {$stamp}" : "{$caption}:";
    }

    public static function testDetailForType(?AnalysisType $type, ?string $sampleDescription = null): ?string
    {
        $caption = OfficialAnalysisCatalog::wastewaterPhysicoAnalysisCaption(
            $type?->code,
            $sampleDescription,
        );
        if ($caption === null) {
            return null;
        }

        return "{$caption}:";
    }

    public static function formatAnalysisStamp(mixed $completedAt, string $caption): ?string
    {
        if ($completedAt === null) {
            return null;
        }

        $carbon = $completedAt instanceof Carbon
            ? $completedAt
            : Carbon::parse($completedAt);

        $carbon = $carbon->timezone(config('app.lab_timezone', config('app.timezone', 'Asia/Manila')));

        if (str_starts_with($caption, 'Date/Time')) {
            return $carbon->format('F j, Y (g:iA)');
        }

        return $carbon->format('g:iA');
    }

    public static function acceptableValuesForAnalysisType(?AnalysisType $type): ?string
    {
        if ($type === null) {
            return null;
        }

        $stored = trim((string) ($type->acceptable_values ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        return OfficialAnalysisCatalog::acceptableValuesForCode($type->code);
    }

    /**
     * Designer / empty-preview rows from the bound package members (print order).
     *
     * @return list<array{test: string, test_method?: string|null, method?: string|null, acceptable_values?: string|null, result?: string|null, sample_1?: string|null, sample_2?: string|null, remarks?: string|null}>
     */
    public static function previewRowsForPackage(?AnalysisPackage $package): array
    {
        if ($package === null) {
            return self::sampleRows();
        }

        $package->loadMissing('analysisTypes');

        $byId = $package->analysisTypes->keyBy(
            fn (AnalysisType $type): int => (int) $type->id,
        );

        $rows = collect($package->orderedTypeIds())
            ->flatMap(function (int $typeId) use ($byId): array {
                $type = $byId->get($typeId);
                if (! $type instanceof AnalysisType || $type->isSamplePreparation()) {
                    return [];
                }

                return self::previewRowsForAnalysisType($type);
            })
            ->values()
            ->all();

        return $rows !== [] ? $rows : self::sampleRows();
    }

    /**
     * Default column set for Drinking Water Physico-Chemical style sheets.
     *
     * @return list<array<string, mixed>>
     */
    public static function drinkingWaterPhysicoColumns(): array
    {
        return [
            [
                'key' => 'test',
                'label' => 'Tests Performed',
                'width_pct' => 23,
                'align' => 'L',
                'header_align' => 'C',
            ],
            [
                'key' => 'method',
                'label' => 'Method',
                'width_pct' => 33,
                'align' => 'L',
                'header_align' => 'C',
            ],
            [
                'key' => 'result',
                'label' => 'Results',
                'width_pct' => 10,
                'align' => 'C',
                'header_align' => 'C',
            ],
            [
                'key' => 'acceptable_values',
                'label' => 'Acceptable Values',
                'width_pct' => 23,
                'align' => 'L',
                'header_align' => 'C',
            ],
            [
                'key' => 'remarks',
                'label' => 'Remarks',
                'width_pct' => 11,
                'align' => 'C',
                'header_align' => 'C',
            ],
        ];
    }

    /**
     * Matrix config for LSP 7.8 F016-NO2 nitrite blank shell.
     * Columns: Control Number | Sample Description | Nitrite (mg/kg).
     *
     * @return array<string, mixed>
     */
    public static function nitriteConfig(): array
    {
        return [
            'columns' => self::nitriteColumns(),
            'row_height_mm' => 12,
            'header_row' => true,
            'header_row_height_mm' => 15,
            'border' => true,
            // Same idea as other dynamic matrices: designer shows bound types only (1).
            // Runtime PDF rows come from JO samples (1 sample → 1 row, N → N).
            'preview_rows' => 1,
            'stretch_body' => false,
            'test_name_bold' => true,
            'header_bold' => true,
            'method_font_size' => 9,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function nitriteColumns(): array
    {
        return [
            [
                'key' => 'control_no',
                'label' => 'Control Number',
                'width_pct' => 28,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
            [
                'key' => 'sample_description',
                'label' => 'Sample Description',
                'width_pct' => 36,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
            [
                'key' => 'result',
                'label' => 'Nitrite (mg/kg)',
                'sublabel' => 'Spectrophotometric Method',
                'sublabel_align' => 'C',
                'width_pct' => 36,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
        ];
    }

    /**
     * Matrix config for LSP 7.8 F016-CAP chloramphenicol blank shell.
     * Columns: Control Number | Sample Description | Results (ppb).
     *
     * @return array<string, mixed>
     */
    public static function chloramphenicolConfig(): array
    {
        return [
            'columns' => self::chloramphenicolColumns(),
            'row_height_mm' => 12,
            'header_row' => true,
            'header_row_height_mm' => 14,
            'border' => true,
            'preview_rows' => 1,
            'test_name_bold' => true,
            'header_bold' => true,
            'method_font_size' => 9,
            'preview_data' => [
                [
                    'control_no' => 'CAP-2026-001',
                    'sample_description' => 'Prawn sample',
                    'result' => null,
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function chloramphenicolColumns(): array
    {
        return [
            [
                'key' => 'control_no',
                'label' => 'Control Number',
                'width_pct' => 30,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
            [
                'key' => 'sample_description',
                'label' => 'Sample Description',
                'width_pct' => 40,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
            [
                'key' => 'result',
                'label' => 'Results',
                'sublabel' => '(ppb)',
                'sublabel_align' => 'C',
                'width_pct' => 30,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
        ];
    }

    /**
     * Matrix config for LSP 7.8 F016-WA water activity blank shell.
     * Columns: Control Number | Sample Description | Water Activity, Aw.
     *
     * @return array<string, mixed>
     */
    public static function waterActivityConfig(): array
    {
        return [
            'columns' => self::waterActivityColumns(),
            'row_height_mm' => 12,
            'header_row' => true,
            'header_row_height_mm' => 15,
            'border' => true,
            'preview_rows' => 1,
            'test_name_bold' => true,
            'header_bold' => true,
            'method_font_size' => 9,
            'preview_data' => [
                [
                    'control_no' => 'WA-2026-001',
                    'sample_description' => 'Dried fruit',
                    'result' => null,
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function waterActivityColumns(): array
    {
        return [
            [
                'key' => 'control_no',
                'label' => 'Control Number',
                'width_pct' => 28,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
            [
                'key' => 'sample_description',
                'label' => 'Sample Description',
                'width_pct' => 36,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
            [
                'key' => 'result',
                'label' => 'Water Activity, Aw',
                'sublabel' => 'Water Activity Meter',
                'sublabel_align' => 'C',
                'width_pct' => 36,
                'align' => 'C',
                'header_align' => 'C',
                'font_size' => 11,
            ],
        ];
    }

    /**
     * Matrix config for LSP 7.8 FO2 Issue 18 wastewater blank shell.
     * Columns: Test (name + Time/Date of Analysis) | Method | Results.
     *
     * @return array<string, mixed>
     */
    public static function wastewaterPhysicoConfig(): array
    {
        return [
            'columns' => self::wastewaterPhysicoColumns(),
            'row_height_mm' => 5,
            'header_row' => true,
            'header_row_height_mm' => 5,
            'border' => true,
            'preview_rows' => 20,
            'test_name_bold' => true,
            'header_bold' => true,
            'method_font_size' => 6,
            'header_font_size' => 8,
            // Short panels (e.g. Abstracted water) leave a gap unless footer fields anchor below.
            'stretch_body' => false,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function wastewaterPhysicoColumns(): array
    {
        return [
            [
                'key' => 'test',
                'label' => 'TEST',
                'width_pct' => 34,
                'align' => 'C',
                'header_align' => 'C',
            ],
            [
                'key' => 'method',
                'label' => 'METHOD',
                'width_pct' => 48,
                'align' => 'C',
                'header_align' => 'C',
            ],
            [
                'key' => 'result',
                'label' => 'RESULTS',
                'width_pct' => 18,
                'align' => 'C',
                'header_align' => 'C',
            ],
        ];
    }

    /**
     * Matrix config for LSP 7.8 FO37 Issue 7 blank shell (matrix draws headers + grid).
     *
     * @return array<string, mixed>
     */
    public static function drinkingWaterPhysicoConfig(): array
    {
        return [
            'columns' => self::drinkingWaterPhysicoColumns(),
            'row_height_mm' => 10,
            'header_row' => true,
            'header_row_height_mm' => 8,
            'border' => true,
            'preview_rows' => 9,
            'test_name_bold' => true,
            'header_bold' => true,
            'method_font_size' => 7,
            'header_font_size' => 8,
        ];
    }

    /**
     * Official LSP 7.8 FO28 sample: test name only, method in its own column.
     *
     * @return list<array{test: string, test_method: string, method: string, result: string}>
     */
    public static function metalsFo28SampleRows(): array
    {
        $rows = [
            ['Arsenic (ppm)', 'HVG-Flame – AAS Method', '0.0008'],
            ['Lead (ppm)', 'Flame – AAS Method', '<0.003'],
            ['Cadmium (ppm)', 'Flame – AAS Method', '<0.002'],
            ['Mercury (ppm)', 'Cold Vapor HVG AAS Method', '<2.0 x 10-4'],
            ['Copper (ppm)', 'Flame – AAS Method', '<0.01'],
            ['Magnesium (ppm)', 'Flame – AAS Method', '15.033'],
            ['Manganese (ppm)', 'Flame – AAS Method', '0.223'],
            ['Chromium (ppm)', 'Flame – AAS Method', '<0.01'],
            ['Nickel (ppm)', 'Flame – AAS Method', '<0.02'],
            ['Iron (ppm)', 'Flame – AAS Method', '0.05'],
        ];

        return array_map(static fn (array $row): array => [
            'test' => $row[0],
            'test_method' => $row[1],
            'method' => $row[1],
            'result' => $row[2],
        ], $rows);
    }

    /**
     * FO2B Form Designer sample: Coastal Water preset only (not the full WW panel).
     *
     * @return list<array{test: string, test_method: string, method: string, test_detail: string, result: string, sample_1: string, sample_2: null, remarks: null}>
     */
    public static function wastewaterPhysicoCoastalSampleRows(): array
    {
        $rows = [
            ['Lab pH', '4500-H+ B – Electrometric Method', 'Time of Analysis:1:30 PM', '8.12'],
            ['Lab Dissolved Oxygen (mg/L)', '4500-O C – Azide Modification', 'Time of Analysis:1:30  PM', '7.3'],
            ['Biochemical Oxygen Demand (mg/L)', '5210 B 5-Day BOD Test', 'Time of Analysis:1:30  PM', '4'],
            ['Total Suspended Solids (mg/L)', '2540 D – Total Suspended Solids Dried at 103-105°C', 'Date/Time of Analysis:09-11-2026/10:00 AM', '23'],
            ['*Nitrite (mg/L)', 'Diazotization Method', 'Time of Analysis:5:00 PM', '0.01'],
            ['Ammonia as NH3-N (mg/L)', '4500-NH3 F – Phenate Method', 'Time of Analysis:5:00 PM', '0.07'],
        ];

        return array_map(static fn (array $row): array => [
            'test' => $row[0],
            'test_method' => $row[1],
            'method' => $row[1],
            'test_detail' => $row[2],
            'result' => $row[3],
            'sample_1' => $row[3],
            'sample_2' => null,
            'remarks' => null,
        ], $rows);
    }

    /**
     * @return list<array{test: string, test_method?: string|null, method?: string|null, acceptable_values?: string|null, result?: string|null, sample_1?: string|null, sample_2?: string|null, remarks?: string|null}>
     */
    public static function sampleRows(): array
    {
        return [
            ['test' => '% Fat', 'test_method' => 'Soxhlet Extraction Method', 'method' => 'Soxhlet Extraction Method', 'result' => '0.68'],
            ['test' => '% Protein', 'test_method' => 'Kjeldahl Method', 'method' => 'Kjeldahl Method', 'result' => '18.2'],
            ['test' => '% Moisture', 'test_method' => 'Gravimetric Oven Drying at 105°C', 'method' => 'Gravimetric Oven Drying at 105°C', 'result' => '65.0'],
            ['test' => '% Fiber', 'test_method' => 'Weende Method', 'method' => 'Weende Method', 'result' => '2.1'],
            ['test' => '% Carbohydrates', 'test_method' => 'Phenol Sulfuric Acid Method', 'method' => 'Phenol Sulfuric Acid Method', 'result' => '12.4'],
            ['test' => '% Ash', 'test_method' => 'Oxidation at 550°C', 'method' => 'Oxidation at 550°C', 'result' => '1.2'],
            ['test' => '% Sodium', 'test_method' => 'FLAME-AES', 'method' => 'FLAME-AES', 'result' => '0.45'],
            ['test' => 'Sugar, Bx', 'test_method' => 'Refractometer', 'method' => 'Refractometer', 'result' => '4.5'],
        ];
    }
}
