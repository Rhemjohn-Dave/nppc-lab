<?php

namespace Tests\Feature;

use App\Enums\ControlledFormCategory;
use App\Models\AnalysisPackage;
use App\Models\ControlledForm;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\FieldValueResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ResultSheetHeaderFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_analysis_result_catalog_lists_official_header_fields(): void
    {
        $this->seed();

        $keys = collect(FieldValueResolver::catalog(ControlledFormCategory::AnalysisResult->value))
            ->pluck('key');

        $this->assertTrue($keys->contains('chrome.nppc_logo'));
        $this->assertTrue($keys->contains('chrome.nppc_header'));
        $this->assertTrue($keys->contains('chrome.nppc_pab'));
        $this->assertTrue($keys->contains('chrome.nppc_letterhead'));
        $this->assertTrue($keys->contains('results.sample_received_at'));
        $this->assertTrue($keys->contains('results.sampling_datetime'));
        $this->assertTrue($keys->contains('results.analysis_datetime'));
        $this->assertTrue($keys->contains('results.release_date'));
        $this->assertTrue($keys->contains('results.customer'));
        $this->assertTrue($keys->contains('results.collected_by'));
        $this->assertTrue($keys->contains('results.receipt_at'));
        $this->assertTrue($keys->contains('results.ref_no'));
        $this->assertTrue($keys->contains('results.control_no'));
        $this->assertTrue($keys->contains('results.sample_code'));
        $this->assertTrue($keys->contains('results.collection_datetime'));
        $this->assertTrue($keys->contains('results.examination_datetime'));
        $this->assertTrue($keys->contains('results.report_date'));
        $this->assertTrue($keys->contains('results.water_supply'));
        $this->assertTrue($keys->contains('results.sampling_point'));
        $this->assertTrue($keys->contains('results.classification'));
        $this->assertTrue($keys->contains('results.test_requested'));
        $this->assertTrue($keys->contains('results.test_methods_references'));
    }

    public function test_water_activity_types_only_form_prints_test_requested_name(): void
    {
        $this->seed();

        $this->assertDatabaseMissing('analysis_packages', ['code' => 'PKG-WATER-ACTIVITY']);

        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-F016-WA')->firstOrFail();
        $this->assertNull($form->analysis_package_id);

        $typeIds = $form->orderedTypeIds();
        $this->assertNotEmpty($typeIds);

        $this->post('/intake/job-orders', [
            'customer_name' => 'WA Customer',
            'customer_email' => 'wa@example.com',
            'classification' => 'Agriculture',
            'samples' => [
                ['description' => 'Dried fruit', 'matrix' => 'Solid'],
            ],
            'package_ids' => [],
            'analysis_type_ids' => $typeIds,
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $revision = $form->activeRevision()
            ?? $form->revisions()->first()
            ?? $form->revisions()->create([
                'revision' => '01',
                'status' => 'draft',
                'fill_mode' => 'overlay',
                'created_by' => User::where('email', 'admin@nppc.local')->value('id'),
            ]);

        $bag = app(FieldValueResolver::class)->forResult($revision, $job->fresh(['analyses.analysisType']), null, $form);

        // Types-only F016-WA: Control Number | Sample Description | Water Activity, Aw.
        $matrix = $bag['water_activity_f016_matrix'] ?? [];
        $this->assertIsArray($matrix);
        $this->assertNotEmpty($matrix[0]['control_no'] ?? null);
        $this->assertSame('Dried fruit', $matrix[0]['sample_description'] ?? null);
        $this->assertArrayHasKey('result', $matrix[0] ?? []);
    }

    public function test_fo26_prints_panel_title_as_test_requested(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO26')->firstOrFail();
        $typeIds = array_slice($form->orderedTypeIds(), 0, 3);
        $this->assertNotEmpty($typeIds);

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO26 Header Customer',
                'customer_email' => 'fo26-header@example.com',
                'classification' => 'Others: Food Products - Microbiological Test',
                'samples' => [
                    ['description' => 'Meat product', 'matrix' => 'Solid'],
                ],
                'package_ids' => [],
                'analysis_type_ids' => $typeIds,
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $revision = $form->activeRevision()
            ?? $form->revisions()->first()
            ?? $form->revisions()->create([
                'revision' => '01',
                'status' => 'draft',
                'fill_mode' => 'overlay',
                'created_by' => User::where('email', 'admin@nppc.local')->value('id'),
            ]);

        $bag = app(FieldValueResolver::class)->forResult(
            $revision,
            $job->fresh(['analyses.analysisType']),
            null,
            $form,
        );

        $this->assertSame('Microbiological Food Test', $bag['results.test_requested']);

        $sample = app(FieldValueResolver::class)->sampleValues($revision->fresh(['form', 'fields']));
        $this->assertSame('Microbiological Food Test', $sample['results.test_requested']);
    }

    public function test_fo26_test_methods_field_prefers_static_text_over_mapped_bag(): void
    {
        $this->seed();

        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO26')->firstOrFail();
        $revision = $form->activeRevision() ?? $form->revisions()->firstOrFail();

        $methodsField = $revision->fields()
            ->where('name', 'results.test_methods_references')
            ->first();
        $this->assertNotNull($methodsField);
        $this->assertTrue((bool) (($methodsField->options['prefer_static'] ?? false)));
        $this->assertTrue((bool) (($methodsField->options['cover'] ?? false)));
        $this->assertNull($methodsField->data_source_key);

        $static = (string) (($methodsField->options['static_text'] ?? ''));
        $this->assertStringContainsString('Test Methods and References', $static);
        $this->assertStringContainsString('Pour Plate', $static);

        $overlay = $methodsField->toOverlayArray();
        $overlay['font_family'] = 'helvetica';
        $filler = app(\App\Services\ControlledPdfFiller::class);
        $pdf = new \setasign\Fpdi\Tcpdf\Fpdi('P', 'mm', [215.9, 279.4], true, 'UTF-8', false);
        $pdf->setCompression(false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->AddPage();

        $write = new \ReflectionMethod($filler, 'writeField');
        $write->setAccessible(true);
        $write->invoke(
            $filler,
            $pdf,
            $overlay,
            "Aerobic Plate Count — Custom Analyst Method XYZ\nTotal Coliform — Mapped Only",
            [],
        );

        $raw = $pdf->Output('', 'S');
        $this->assertStringContainsString('(Pour )', $raw);
        $this->assertStringContainsString('(Plate )', $raw);
        $this->assertStringContainsString('Helvetica-Bold', $raw);
        $this->assertStringNotContainsString('Custom Analyst Method XYZ', $raw);
        $this->assertStringNotContainsString('Mapped Only', $raw);
        $this->assertStringNotContainsString('**', $raw);
    }

    public function test_fo26_preview_pdf_nests_methods_under_tests_even_when_method_font_size_is_zero(): void
    {
        $this->seed();

        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO26')->firstOrFail();
        $revision = $form->activeRevision();
        $this->assertNotNull($revision);

        $matrix = $revision->fields()
            ->where('name', 'food_micro_fo26_matrix')
            ->firstOrFail();
        $config = is_array($matrix->table_config) ? $matrix->table_config : [];
        $config['method_font_size'] = 0;
        $matrix->update(['table_config' => $config]);

        $normalized = $matrix->fresh()->toOverlayArray()['table_config'] ?? [];
        $this->assertTrue(
            ! array_key_exists('method_font_size', $normalized)
            || (float) $normalized['method_font_size'] > 0,
        );

        $rows = app(FieldValueResolver::class)
            ->sampleValues($revision->fresh(['fields', 'form.analysisTypes']));
        $matrixRows = $rows['food_micro_fo26_matrix'] ?? [];
        $this->assertNotEmpty($matrixRows);
        $this->assertSame(
            "Pour Plate Method, Plate Count Agar (PCA); BAM Online Chapter 3\n"
            ."AOAC International Official Method of Analysis – Method 990.12\n"
            .'3M PetrifilmTM Rapid Aerobic Count Plates, AOAC Certificate Number 121403',
            $matrixRows[0]['test_method'] ?? null,
        );

        $overlay = $matrix->fresh()->toOverlayArray();
        $filler = app(\App\Services\ControlledPdfFiller::class);
        $pdf = new \setasign\Fpdi\Tcpdf\Fpdi('P', 'mm', [215.9, 279.4], true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->AddPage();

        $measure = new \ReflectionMethod($filler, 'measureMatrixBodyRowHeight');
        $base = (float) ($normalized['row_height_mm'] ?? 6);
        $fontSize = (float) $overlay['font_size'];
        $methodFont = max(6, $fontSize - 1);
        $height = $measure->invoke(
            $filler,
            $pdf,
            $matrixRows[0],
            $normalized['columns'] ?? [],
            (float) $overlay['w'],
            $base,
            $fontSize,
            $methodFont,
            (string) $overlay['font_family'],
            true,
        );

        $this->assertGreaterThan($base, $height);
    }

    public function test_fo27_prints_panel_title_as_test_requested(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO27')->firstOrFail();
        $typeIds = array_slice($form->orderedTypeIds(), 0, 4);
        $this->assertNotEmpty($typeIds);

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO27 Header Customer',
                'customer_email' => 'fo27-header@example.com',
                'classification' => 'Others: Food Products - Microbiological Test',
                'samples' => [
                    ['description' => 'Raw sugar', 'matrix' => 'Solid'],
                ],
                'package_ids' => [],
                'analysis_type_ids' => $typeIds,
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $revision = $form->activeRevision()
            ?? $form->revisions()->first()
            ?? $form->revisions()->create([
                'revision' => '01',
                'status' => 'draft',
                'fill_mode' => 'overlay',
                'created_by' => User::where('email', 'admin@nppc.local')->value('id'),
            ]);

        $bag = app(FieldValueResolver::class)->forResult(
            $revision,
            $job->fresh(['analyses.analysisType']),
            null,
            $form,
        );

        $this->assertSame('Food Micro Sugar Test', $bag['results.test_requested']);
    }

    public function test_types_only_catalog_exposes_test_name_slots(): void
    {
        $this->seed();

        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-F016-WA')->firstOrFail();
        $this->assertNull($form->analysis_package_id);

        $keys = collect(FieldValueResolver::catalog(ControlledFormCategory::AnalysisResult->value, $form))
            ->pluck('key');

        $this->assertTrue($keys->contains('results.test_requested'));
        $this->assertTrue($keys->contains('test_1_name'));
    }

    public function test_sample_received_uses_kiosk_submit_datetime_format(): void
    {
        $this->seed();

        $this->travelTo(Carbon::parse('2026-07-29 15:00:00', 'Asia/Manila'));

        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Coastal Farms',
            'customer_email' => 'coastal@example.com',
            'customer_address' => 'Bacolod City',
            'classification' => 'Wastewater',
            'sampling_date' => '2026-07-20',
            'sampling_time' => '09:30',
            'sample_collected_by' => 'Juan Cruz',
            'wastewater_source' => 'Faucet',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $bag = app(FieldValueResolver::class)->jobOrderBag($job, true);

        $this->assertSame('Coastal Farms', $bag['results.customer']);
        $this->assertSame('Coastal Farms', $bag['job_orders.client_display_name']);
        $this->assertSame('Coastal Farms', $bag['job_orders.customer_name']);
        $this->assertSame('Bacolod City', $bag['results.address']);
        $this->assertSame('July 29, 2026 (3:00PM)', $bag['results.sample_received_at']);
        $this->assertSame('Wastewater', $bag['results.sample_code']);
        $this->assertNull($bag['results.sample_description']);
        $this->assertSame('July 20, 2026 (9:30AM)', $bag['results.sampling_datetime']);
        $this->assertSame('Juan Cruz', $bag['results.collected_by']);
        $this->assertSame($job->reference_no, $bag['results.ref_no']);
        $this->assertSame($job->reference_no, $bag['results.control_no']);
        $this->assertSame($job->reference_no, $bag['control_number_1']);
        $this->assertSame('July 20, 2026 (9:30AM)', $bag['results.collection_datetime']);
        $this->assertSame($bag['results.sampling_datetime'], $bag['results.collection_datetime']);
        $this->assertSame('Faucet', $bag['results.water_supply']);
        $this->assertSame('Faucet', $bag['results.sampling_point']);
        $this->assertNull($bag['results.analysis_datetime']);
        $this->assertNull($bag['results.release_date']);
        $this->assertNull($bag['results.report_date']);
    }

    public function test_result_customer_prefers_company_name_over_requestor(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Juan Deliverer',
            'company_name' => 'Coastal Farms Inc',
            'customer_email' => 'coastal-co@example.com',
            'customer_address' => 'Bacolod City',
            'classification' => 'Wastewater',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $bag = app(FieldValueResolver::class)->jobOrderBag($job, true);

        $this->assertSame('Coastal Farms Inc', $bag['results.customer']);
        $this->assertSame('Coastal Farms Inc', $bag['job_orders.client_display_name']);
        $this->assertSame('Juan Deliverer', $bag['job_orders.customer_name']);
        $this->assertSame('Juan Deliverer', $bag['conforme_name']);
        $this->assertSame('Coastal Farms Inc', $bag['job_orders.company_name']);
    }

    public function test_others_specified_source_and_classification_print_on_result_header(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Other Source Customer',
            'customer_email' => 'other-source@example.com',
            'classification' => 'Others: Irrigation canal',
            'wastewater_source' => 'Others: Spring box',
            'samples' => [
                ['description' => 'Spring water', 'matrix' => 'Liquid'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $bag = app(FieldValueResolver::class)->jobOrderBag($job, true);

        $this->assertSame('Irrigation canal', $bag['results.classification']);
        $this->assertSame('Spring box', $bag['results.sampling_point']);
        $this->assertSame('Spring box', $bag['results.water_supply']);
    }

    public function test_analysis_datetime_uses_first_performed_result(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Coastal Farms',
            'customer_email' => 'coastal-analysis@example.com',
            'classification' => 'Wastewater',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $lines = $job->analyses()->get();

        $this->travelTo(Carbon::parse('2026-07-21 10:00:00', 'Asia/Manila'));

        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => $lines->map(fn ($line) => [
                    'id' => $line->id,
                    'unit_price' => 225,
                    'quantity' => 1,
                ])->all(),
            ])
            ->assertRedirect();

        $this->approveJobOrder($job);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $this->travelTo(Carbon::parse('2026-07-29 15:00:00', 'Asia/Manila'));

        $first = $job->analyses()->firstOrFail();
        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$first->id}/complete", $this->completeResultPayload([
                'performed_at' => '2026-07-29T15:00',
                'result_value' => 'ND',
            ]))
            ->assertRedirect();

        $bag = app(FieldValueResolver::class)->jobOrderBag($job->fresh(['analyses']), true);

        $this->assertSame('July 21, 2026 (10:00AM)', $bag['results.receipt_at']);
        $this->assertSame('July 29, 2026 (3:00PM)', $bag['results.analysis_datetime']);
        $this->assertSame($bag['results.analysis_datetime'], $bag['results.examination_datetime']);
        // jobOrderBag has no sheet context → default +7 calendar days from received_at.
        $this->assertSame('July 28, 2026', $bag['results.release_date']);
        $this->assertSame('July 28, 2026', $bag['results.report_date']);

        // FO2 family header prints the analysis date only (no time).
        $fo2 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $fo2Revision = $fo2->activeRevision() ?? $fo2->revisions()->latest('id')->firstOrFail();
        $fo2Bag = app(FieldValueResolver::class)->forResult(
            $fo2Revision->load('fields'),
            $job->fresh(['samples', 'analyses.analysisType']),
            null,
            $fo2->fresh(['analysisPackage', 'analysisTypes']),
        );
        $this->assertSame('July 29, 2026', $fo2Bag['results.analysis_datetime']);
    }

    public function test_receipt_and_examination_print_manila_time_not_utc(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Timezone Customer',
            'customer_email' => 'timezone@example.com',
            'classification' => 'Potability',
            'sampling_date' => '2026-08-20',
            'sampling_time' => '00:05',
            'samples' => [
                ['description' => 'Kitchen faucet', 'matrix' => 'Liquid'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $lines = $job->analyses()->get();

        $this->travelTo(Carbon::parse('2026-08-19 16:51:00', 'UTC'));

        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => $lines->map(fn ($line) => [
                    'id' => $line->id,
                    'unit_price' => 100,
                    'quantity' => 1,
                ])->all(),
            ])
            ->assertRedirect();

        $this->approveJobOrder($job);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $first = $job->analyses()->firstOrFail();
        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$first->id}/complete", [
                    'performed_at' => '2026-08-20T00:51',
                    'result_value' => 'ND',
                    'result_pass_fail' => 'Passed',
                    'result_method' => 'Standard Method'
                ])
            ->assertRedirect();

        $bag = app(FieldValueResolver::class)->jobOrderBag($job->fresh(['analyses']), true);

        $this->assertSame('August 20, 2026 (12:05AM)', $bag['results.collection_datetime']);
        $this->assertSame('August 20, 2026 (12:51AM)', $bag['results.receipt_at']);
        $this->assertSame('August 20, 2026 (12:51AM)', $bag['results.examination_datetime']);
        // jobOrderBag has no sheet context → default +7 calendar days from received_at.
        $this->assertSame('August 27, 2026', $bag['results.report_date']);
        $this->assertSame('August 27, 2026', $bag['results.release_date']);
    }

    public function test_sterile_bottle_field_data_prints_as_sample_description(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Potability Customer',
            'customer_email' => 'potability@example.com',
            'classification' => 'Potability',
            'field_data' => 'Water in sterile bottle',
            'samples' => [
                [
                    'sample_code' => 'DW-12',
                    'description' => 'Kitchen faucet',
                    'matrix' => 'Liquid',
                ],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $bag = app(FieldValueResolver::class)->jobOrderBag($job, true);

        $this->assertTrue($bag['potability_sterile']);
        $this->assertSame('DW-12', $bag['results.sample_code']);
        $this->assertSame('Water in sterile bottle', $bag['results.sample_description']);
        $this->assertSame($job->reference_no, $bag['results.control_no']);
    }

    public function test_fo5_sample_code_never_uses_sterile_bottle_and_description_is_editable(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();
        $revision = $form->activeRevision()->firstOrFail();
        $revision->setRelation('fields', collect());

        $this->post('/intake/job-orders', [
            'customer_name' => 'FO5 Potability Customer',
            'customer_email' => 'fo5-potability@example.com',
            'classification' => 'Potability',
            'field_data' => 'Water in sterile bottle',
            'samples' => [
                [
                    'sample_code' => 'DW-12',
                    'description' => '',
                    'matrix' => 'Liquid',
                ],
                [
                    'sample_code' => '',
                    'description' => 'Water in sterile bottle',
                    'matrix' => 'Liquid',
                ],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->with(['samples', 'analyses.analysisType'])->latest('id')->firstOrFail();
        $firstSample = $job->samples[0];
        $secondSample = $job->samples[1];
        $resolver = app(FieldValueResolver::class);

        // Sample with sample_code and blank description: code stays DW-12, description defaults to Water in sterile bottle.
        $bag1 = $resolver->forResult($revision, $job, null, $form, $firstSample);
        $this->assertSame('DW-12', $bag1['results.sample_code']);
        $this->assertSame('Water in sterile bottle', $bag1['results.sample_description']);

        // Sample with blank sample_code and "Water in sterile bottle" description: sample_code stays null, not sterile bottle text.
        $bag2 = $resolver->forResult($revision, $job, null, $form, $secondSample);
        $this->assertNull($bag2['results.sample_code']);
        $this->assertSame('Water in sterile bottle', $bag2['results.sample_description']);

        // Analyst edits the sample description: FO5 Sample Description prints the edited value, Sample Code stays DW-12.
        $firstSample->update(['description' => 'Water in sterile bottle (chilled)']);
        $bag1Edited = $resolver->forResult($revision, $job->fresh(['samples', 'analyses.analysisType']), null, $form, $firstSample->fresh());
        $this->assertSame('DW-12', $bag1Edited['results.sample_code']);
        $this->assertSame('Water in sterile bottle (chilled)', $bag1Edited['results.sample_description']);
    }

    public function test_fo5_defaults_sampling_point_and_sample_description_when_blank(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();
        $revision = $form->activeRevision()->firstOrFail();
        $revision->setRelation('fields', collect());

        $this->post('/intake/job-orders', [
            'customer_name' => 'FO5 Default Customer',
            'customer_email' => 'fo5-defaults@example.com',
            'classification' => 'Potability',
            'wastewater_source' => 'Deepwell',
            'samples' => [
                [
                    'sample_code' => 'DW-20',
                    'description' => '',
                    'matrix' => 'Liquid',
                ],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->with(['samples', 'analyses.analysisType'])->latest('id')->firstOrFail();
        $this->assertNull($job->sampling_point);
        $this->assertSame('Deepwell', $job->wastewater_source);

        $sample = $job->samples->firstOrFail();
        $bag = app(FieldValueResolver::class)->forResult($revision, $job, null, $form, $sample);

        $this->assertSame('Faucet', $bag['results.sampling_point']);
        $this->assertSame('Deepwell', $bag['results.water_supply']);
        $this->assertSame('Water in sterile bottle', $bag['results.sample_description']);

        $job->update(['sampling_point' => 'Kitchen tap']);
        $sample->update(['description' => 'Chilled bottle']);
        $edited = app(FieldValueResolver::class)->forResult(
            $revision,
            $job->fresh(['samples', 'analyses.analysisType']),
            null,
            $form,
            $sample->fresh(),
        );

        $this->assertSame('Kitchen tap', $edited['results.sampling_point']);
        $this->assertSame('Chilled bottle', $edited['results.sample_description']);
    }

    public function test_fo4_sample_description_prints_classification(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO4')->firstOrFail();
        $form->forceFill(['analysis_package_id' => $package->id])->save();

        $this->post('/intake/job-orders', [
            'customer_name' => 'FO4 Classification Customer',
            'customer_email' => 'fo4-class@example.com',
            'classification' => 'Wastewater',
            'samples' => [
                [
                    'sample_code' => 'PLANT-1',
                    'description' => 'Wastewater',
                    'matrix' => 'Liquid',
                ],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $job->samples->first()->update(['description' => 'Plant effluent']);
        $revision = $form->fresh()->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());

        $bag = app(FieldValueResolver::class)->forResult(
            $revision,
            $job->fresh(['analyses', 'packages', 'samples']),
            null,
            $form->fresh(['analysisPackage']),
        );

        $this->assertSame('Wastewater', $bag['results.sample_description']);
        $this->assertSame('Wastewater', $bag['results.classification']);
    }

    public function test_blank_sample_description_prints_the_sample_code(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();
        $revision = $form->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());
        $resolver = app(FieldValueResolver::class);

        $this->post('/intake/job-orders', [
            'customer_name' => 'Code Only Customer',
            'customer_email' => 'code-only@example.com',
            'classification' => 'Potability',
            'samples' => [
                ['sample_code' => 'LEAF-1', 'matrix' => 'Liquid'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $codeOnly = JobOrder::query()->latest('id')->firstOrFail()->fresh(['analyses', 'packages', 'samples']);
        $codeOnlySample = $codeOnly->samples->firstOrFail();
        $codeOnlyBag = $resolver->forResult($revision, $codeOnly, null, $form, $codeOnlySample);

        $this->assertSame('Water in sterile bottle', $codeOnlyBag['results.sample_description']);
        $this->assertSame('LEAF-1', $codeOnlyBag['sample_description_1']);

        $this->post('/intake/job-orders', [
            'customer_name' => 'Described Customer',
            'customer_email' => 'described@example.com',
            'classification' => 'Potability',
            'samples' => [
                [
                    'sample_code' => 'LEAF-2',
                    'description' => 'Dried leaves',
                    'matrix' => 'Solid',
                ],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $described = JobOrder::query()->latest('id')->firstOrFail()->fresh(['analyses', 'packages', 'samples']);
        $describedSample = $described->samples->firstOrFail();
        $describedBag = $resolver->forResult($revision, $described, null, $form, $describedSample);

        $this->assertSame('Dried leaves', $describedBag['results.sample_description']);
        $this->assertSame('Dried leaves', $describedBag['sample_description_1']);
    }

    public function test_per_sample_result_customer_uses_encoded_sample_name(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $type = \App\Models\AnalysisType::query()
            ->where('is_active', true)
            ->where('show_on_kiosk', true)
            ->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();

        $this->actingAs($receiving)
            ->post('/receiving/bulk-orders', [
                'customer_name' => 'Juan Requestor',
                'company_name' => 'Bayawan Water District',
                'classification' => 'Potability',
                'analysis_type_ids' => [$type->id],
                'samples' => [
                    ['description' => 'SOURCE A', 'matrix' => 'Water'],
                    ['description' => 'SOURCE B', 'matrix' => 'Water'],
                    ['description' => '', 'matrix' => 'Water'],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail()->fresh(['analyses', 'packages', 'samples']);
        $this->assertCount(3, $job->samples);

        $revision = $form->fresh()->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());
        $resolver = app(FieldValueResolver::class);
        $formFresh = $form->fresh(['analysisPackage']);

        $sampleA = $job->samples[0];
        $sampleB = $job->samples[1];
        $sampleBlank = $job->samples[2];

        $bagA = $resolver->forResult($revision, $job, null, $formFresh, $sampleA);
        $this->assertSame('SOURCE A', $bagA['results.customer']);

        $bagB = $resolver->forResult($revision, $job, null, $formFresh, $sampleB);
        $this->assertSame('SOURCE B', $bagB['results.customer']);

        // Blank sample Name falls back to company / client display name.
        $bagBlank = $resolver->forResult($revision, $job, null, $formFresh, $sampleBlank);
        $this->assertSame('Bayawan Water District', $bagBlank['results.customer']);

        // Without focusSample, job-level client display name remains.
        $bagJob = $resolver->forResult($revision, $job, null, $formFresh);
        $this->assertSame('Bayawan Water District', $bagJob['results.customer']);
    }

    public function test_intake_multi_sample_result_customer_stays_jo_client(): void
    {
        $this->seed();

        $type = \App\Models\AnalysisType::query()
            ->where('is_active', true)
            ->where('show_on_kiosk', true)
            ->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Juan Requestor',
            'company_name' => 'Coastal Farms Inc',
            'customer_email' => 'intake-result@example.com',
            'classification' => 'Potability',
            'samples' => [
                [
                    'description' => 'SOURCE A',
                    'matrix' => 'Water',
                    'analysis_type_ids' => [$type->id],
                ],
                [
                    'description' => 'SOURCE B',
                    'matrix' => 'Water',
                    'analysis_type_ids' => [$type->id],
                ],
            ],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail()->fresh(['analyses', 'packages', 'samples']);
        $this->assertFalse((bool) $job->is_receiving_bulk);

        $revision = $form->fresh()->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());
        $resolver = app(FieldValueResolver::class);
        $formFresh = $form->fresh(['analysisPackage']);

        $bagA = $resolver->forResult($revision, $job, null, $formFresh, $job->samples[0]);
        $this->assertSame('Coastal Farms Inc', $bagA['results.customer']);

        $bagB = $resolver->forResult($revision, $job, null, $formFresh, $job->samples[1]);
        $this->assertSame('Coastal Farms Inc', $bagB['results.customer']);
    }

    public function test_fo5_formats_dates_and_datetimes_numerically(): void
    {
        $this->seed();

        $type = \App\Models\AnalysisType::query()
            ->where('is_active', true)
            ->where('show_on_kiosk', true)
            ->firstOrFail();
        $fo5 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();
        $fo4 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO4')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'FO5 Date Customer',
            'customer_email' => 'fo5-date@example.com',
            'classification' => 'Potability',
            'sampling_date' => '2026-11-12',
            'sampling_time' => '08:00',
            'samples' => [
                [
                    'sample_code' => 'S-01',
                    'description' => 'Deep Well',
                    'matrix' => 'Water',
                    'analysis_type_ids' => [$type->id],
                ],
            ],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $job->forceFill([
            'received_at' => Carbon::parse('2026-11-12 09:30:00', 'Asia/Manila')->utc(),
        ])->save();

        $job->analyses()->update([
            'performed_at' => Carbon::parse('2026-11-12 10:15:00', 'Asia/Manila')->utc(),
        ]);

        $job = $job->fresh(['analyses', 'packages', 'samples']);

        $fo5Revision = $fo5->fresh()->revisions()->firstOrFail();
        $fo5Revision->setRelation('fields', collect());
        $resolver = app(FieldValueResolver::class);

        $fo5Bag = $resolver->forResult($fo5Revision, $job, null, $fo5->fresh(['analysisPackage']), $job->samples[0]);

        $this->assertSame('11/12/2026 (8:00 am)', $fo5Bag['results.collection_datetime']);
        $this->assertSame('11/12/2026 (9:30 am)', $fo5Bag['results.receipt_at']);
        $this->assertSame('11/12/2026 (10:15 am)', $fo5Bag['results.examination_datetime']);
        $this->assertMatchesRegularExpression('/^\d{2}\/\d{2}\/\d{4}$/', (string) $fo5Bag['results.report_date']);
        $this->assertSame($fo5Bag['results.report_date'], $fo5Bag['results.release_date']);

        // Non-FO5 forms keep word-month formatting.
        $fo4Revision = $fo4->fresh()->revisions()->firstOrFail();
        $fo4Revision->setRelation('fields', collect());
        $fo4Bag = $resolver->forResult($fo4Revision, $job, null, $fo4->fresh(['analysisPackage']), $job->samples[0]);

        $this->assertSame('November 12, 2026 (8:00AM)', $fo4Bag['results.collection_datetime']);
        $this->assertSame('November 12, 2026 (9:30AM)', $fo4Bag['results.receipt_at']);
    }

    public function test_fo5_prints_pass_fail_not_passed_failed(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'FO5 Pass Fail Customer',
            'customer_email' => 'fo5-pass-fail@example.com',
            'classification' => 'Potability',
            'samples' => [
                ['description' => 'Drinking water', 'matrix' => 'Liquid'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->with(['samples', 'analyses.analysisType'])->latest('id')->firstOrFail();
        $line = $job->analyses()->firstOrFail();
        $line->analysisType?->update(['requires_pass_fail' => true]);
        $line->forceFill([
            'result_value' => '<1.1',
            'result_pass_fail' => 'Passed',
            'result_unit' => 'MPN/100ml',
            'result_method' => 'Standard Method',
            'performed_at' => now(),
            'status' => \App\Enums\JobOrderAnalysisStatus::Completed,
        ])->save();

        $revision = $form->fresh()->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());
        $bag = app(FieldValueResolver::class)->forResult(
            $revision,
            $job->fresh(['samples', 'analyses.analysisType', 'analyses.assignee']),
            null,
            $form->fresh(['analysisPackage', 'analysisTypes']),
            $job->samples->first(),
        );

        $this->assertSame('Pass', $bag['test_1_result'] ?? null);
        $this->assertSame('Pass', $bag['test_1_pass_fail'] ?? null);
        $this->assertSame('<1.1', $bag['test_1_measurement'] ?? null);

        $sampleBag = app(FieldValueResolver::class)->sampleValues(
            $revision->fresh(['form', 'fields']),
        );
        $this->assertSame('Pass', $sampleBag['test_1_pass_fail'] ?? null);
        $this->assertSame('Fail', $sampleBag['test_2_pass_fail'] ?? null);
    }
}
