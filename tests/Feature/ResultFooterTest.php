<?php

namespace Tests\Feature;

use App\Enums\ControlledFormFieldType;
use App\Models\AnalysisPackage;
use App\Models\AnalysisType;
use App\Models\ControlledForm;
use App\Models\ControlledFormField;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\FieldValueResolver;
use App\Support\OfficialAnalysisCatalog;
use App\Support\ResultFooter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResultFooterTest extends TestCase
{
    use RefreshDatabase;

    public function test_seed_exposes_fo2a_and_abstracted_resolves_to_it(): void
    {
        Storage::fake('local');
        $this->seed();

        $fo2a = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2A')->first();
        $this->assertNotNull($fo2a);
        $this->assertNotNull($fo2a->activeRevision());
        $this->assertSame(3, (int) $fo2a->analyst_signatory_slots);

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $codes = OfficialAnalysisCatalog::wastewaterPhysicoAbstractedTypeCodes();
        $typeIds = AnalysisType::query()
            ->whereIn('code', $codes)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO2A Resolve',
                'customer_email' => 'fo2a-resolve@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Abstracted water',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $typeIds,
                        'package_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->advanceFo2JobToReady($job);

        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $resolved = app(\App\Services\AnalysisResultReportResolver::class)->forJobOrder($job->fresh(), $analyst);
        $this->assertSame('LSP-7.8-FO2A', $resolved->controlledForm?->form_code);
    }

    public function test_seed_exposes_fo2b_coastal_resolves_with_field_data_and_extras(): void
    {
        Storage::fake('local');
        $this->seed();

        $fo2b = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2B')->first();
        $this->assertNotNull($fo2b);
        $this->assertNotNull($fo2b->activeRevision());
        $this->assertSame(2, (int) $fo2b->analyst_signatory_slots);
        $this->assertNotNull($fo2b->activeRevision()?->fields()->where('name', 'job_orders.field_data')->first());
        $this->assertNotNull($fo2b->activeRevision()?->fields()->where('name', 'ww_fo2b_matrix')->first());
        $this->assertNull($fo2b->activeRevision()?->fields()->where('name', 'results.analyst_name_3')->first());

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $defaultCodes = OfficialAnalysisCatalog::wastewaterPhysicoCoastalTypeCodes();
        $extraCodes = array_values(array_unique([...$defaultCodes, 'WW-03', 'SA-06']));
        $typeIds = AnalysisType::query()
            ->whereIn('code', $extraCodes)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO2B Coastal',
                'customer_email' => 'fo2b-coastal@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Coastal Water',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $typeIds,
                        'package_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        // FIELD DATA is analyst Lab-conditions work — not filled at intake.
        $this->assertTrue(
            $job->field_data === null || trim((string) $job->field_data) === '',
        );

        $nitrite = AnalysisType::query()->where('code', 'WW-15')->firstOrFail();
        $this->assertTrue($job->analyses()->where('analysis_type_id', $nitrite->id)->exists());

        $this->advanceFo2JobToReady($job, [
            'field_data_temperature' => '27',
            'field_data_dissolved_oxygen' => '5.5',
            'field_data_time_of_sampling_from' => '8:15 AM',
            'field_data_time_of_sampling_to' => '8:45 AM',
        ]);

        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $resolved = app(\App\Services\AnalysisResultReportResolver::class)->forJobOrder($job->fresh(), $analyst);
        $this->assertSame('LSP-7.8-FO2B', $resolved->controlledForm?->form_code);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'CW-1',
                'field_data_temperature' => '',
                'field_data_dissolved_oxygen' => '',
                'field_data_time_of_sampling_from' => '',
                'field_data_time_of_sampling_to' => '',
            ])
            ->assertStatus(422);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'CW-1',
                'field_data_temperature' => '28',
                'field_data_dissolved_oxygen' => '6.2',
                'field_data_time_of_sampling_from' => '9:30 AM',
                'field_data_time_of_sampling_to' => '10:15 AM',
            ])
            ->assertOk()
            ->assertJsonPath('footer.show_field_data', true)
            ->assertJsonPath('footer.requires_field_data', true)
            ->assertJsonPath('footer.field_data_complete', true)
            ->assertJsonPath('footer.field_data_temperature', '28')
            ->assertJsonPath('footer.field_data_dissolved_oxygen', '6.2')
            ->assertJsonPath('footer.field_data_time_of_sampling_from', '9:30 AM')
            ->assertJsonPath('footer.field_data_time_of_sampling_to', '10:15 AM');

        $coastalSample = $job->samples()->firstOrFail();
        $this->assertStringContainsString('Temperature – 28', (string) $coastalSample->fresh()->field_data);
        $this->assertStringContainsString('Dissolved Oxygen - 6.2', (string) $coastalSample->fresh()->field_data);
        $this->assertStringContainsString('Time of Sampling - 9:30 AM – 10:15 AM', (string) $coastalSample->fresh()->field_data);
        $this->assertTrue(
            isset($job->fresh()->result_footer['by_sheet'])
            || ResultFooter::isLegacyFlatFooter($job->fresh()->result_footer),
        );

        $bag = app(FieldValueResolver::class)->forResult(
            $fo2b->activeRevision()->load('fields'),
            $job->fresh(['samples', 'analyses.analysisType']),
            null,
            $fo2b->fresh(['analysisPackage', 'analysisTypes']),
            $coastalSample->fresh(),
        );

        $this->assertStringContainsString('Temperature – 28', (string) ($bag['job_orders.field_data'] ?? ''));
        $this->assertSame('coastal', $bag['fo2_footer_variant'] ?? null);
    }

    public function test_analyst_can_override_result_footer_notes(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $revision = $form->activeRevision();
        $this->assertNotNull($revision);

        $codes = OfficialAnalysisCatalog::wastewaterPhysicoIssue18TypeCodes();
        $typeIds = AnalysisType::query()
            ->whereIn('code', array_slice($codes, 0, 3))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO2 Footer Override',
                'customer_email' => 'fo2-footer-override@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Wastewater',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $typeIds,
                        'package_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->advanceFo2JobToReady($job);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '23.5',
                'humidity_pct' => '58',
                'test_report_no' => 'TR-001',
                'references' => 'Custom references',
                'notes' => 'Custom override notes',
            ])
            ->assertOk()
            ->assertJsonPath('footer.notes', 'Custom override notes')
            ->assertJsonPath('footer.temperature_c', '23.5')
            ->assertJsonPath('footer.test_report_no', 'TR-001')
            ->assertJsonPath('footer.test_report_prefix', 'CHE WW –')
            ->assertJsonPath('footer.atmosphere_complete', true);

        $job->refresh();
        $sample = $job->samples()->firstOrFail();
        $bucket = ResultFooter::bucketForSheet($job->result_footer, $sample->id, $form);
        $this->assertSame('Custom override notes', $bucket['notes'] ?? null);
        $this->assertSame('TR-001', $bucket['test_report_no'] ?? null);
        $this->assertStringContainsString('Temp = 23.5', (string) ($bucket['lab_conditions'] ?? ''));

        $bag = app(FieldValueResolver::class)->forResult(
            $revision->load('fields'),
            $job->fresh(['samples', 'analyses.analysisType']),
            null,
            $form->fresh(['analysisPackage', 'analysisTypes']),
            $sample,
        );

        $this->assertStringContainsString('Temp = 23.5', (string) $bag['fo2_lab_conditions']);
        $this->assertStringContainsString('CHE WW – TR-001', (string) ($bag['fo2_form_meta'] ?? ''));
        $this->assertSame('Custom references', $bag['fo2_references']);
        $this->assertSame('Custom override notes', $bag['fo2_notes']);
    }

    public function test_result_footer_reset_restores_catalog_defaults(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $revision = $form->activeRevision();
        $this->assertNotNull($revision);

        $typeIds = AnalysisType::query()
            ->whereIn('code', array_slice(OfficialAnalysisCatalog::wastewaterPhysicoIssue18TypeCodes(), 0, 2))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO2 Footer Reset',
                'customer_email' => 'fo2-footer-reset@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'River water',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $typeIds,
                        'package_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->advanceFo2JobToReady($job);

        $sample = $job->samples()->firstOrFail();

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $sample->id,
                'form_id' => $form->id,
                'temperature_c' => '22',
                'humidity_pct' => '50',
                'test_report_no' => 'TR-001',
                'notes' => 'Temporary notes',
            ])
            ->assertOk();

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $sample->id,
                'form_id' => $form->id,
                'reset' => true,
            ])
            ->assertOk();

        $this->assertNull($job->fresh()->result_footer);

        $bag = app(FieldValueResolver::class)->forResult(
            $revision->load('fields'),
            $job->fresh(['samples', 'analyses.analysisType']),
            null,
            $form->fresh(['analysisPackage', 'analysisTypes']),
            $job->samples()->first(),
        );

        $this->assertStringContainsString('***Not PAB and EMB', (string) $bag['fo2_notes']);
    }

    public function test_complete_blocked_without_lab_atmosphere(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();

        $typeIds = AnalysisType::query()
            ->whereIn('code', array_slice(OfficialAnalysisCatalog::wastewaterPhysicoIssue18TypeCodes(), 0, 1))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO2 Atmosphere Gate',
                'customer_email' => 'fo2-atmosphere-gate@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Wastewater',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $typeIds,
                        'package_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->priceApproveReceiveAssign($job, $analyst);
        $line = $job->fresh()->analyses()->firstOrFail();

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-10-20T10:00',
                'result_value' => '1.0',
                'result_pass_fail' => 'Passed',
                'result_method' => 'Standard Method',
                'result_unit' => 'mg/L',
                'result_remarks' => 'Ok',
            ])
            ->assertSessionHasErrors('result_footer');

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['test_report_no']);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'TR-001',
            ])
            ->assertOk();

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-10-20T10:00',
                'result_value' => '1.0',
                'result_pass_fail' => 'Passed',
                'result_method' => 'Standard Method',
                'result_unit' => 'mg/L',
                'result_remarks' => 'Passed',
            ])
            ->assertRedirect();

        $line->refresh();
        $this->assertSame('Passed', $line->result_remarks);

        $this->actingAs($analyst)
            ->get('/analyst')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('analyst/index')
                ->has('consolidations', fn ($consolidations) => $consolidations
                    ->where('0.id', $job->id)
                    ->where('0.footer.atmosphere_complete', true)
                    ->where('0.can_submit', true)
                    ->etc()));
    }

    public function test_wastewater_kind_ignores_fo2b_for_field_data_gate(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $fo2b = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2B')->firstOrFail();
        $typeIds = AnalysisType::query()
            ->whereIn('code', OfficialAnalysisCatalog::wastewaterPhysicoCoastalTypeCodes())
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'WW No Field Data',
                'customer_email' => 'ww-no-field-data@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Wastewater',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $typeIds,
                        'package_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->priceApproveReceiveAssign(
            $job,
            User::where('email', 'analyst@nppc.local')->firstOrFail(),
        );

        $resolved = app(\App\Services\AnalysisResultReportResolver::class)
            ->forJobOrder($job->fresh(), User::where('email', 'analyst@nppc.local')->firstOrFail());
        $this->assertSame('LSP-7.8-FO2', $resolved->controlledForm?->form_code);

        // Even if the sheet object is FO2B, Wastewater kind must not require FIELD DATA.
        $payload = ResultFooter::manifestPayload($job->fresh(['samples']), $fo2b, null);
        $this->assertFalse($payload['requires_field_data']);
        $this->assertFalse($payload['show_field_data']);
        $this->assertTrue($payload['field_data_complete']);

        $this->actingAs(User::where('email', 'analyst@nppc.local')->firstOrFail())
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'WW-1',
            ])
            ->assertOk()
            ->assertJsonPath('footer.requires_field_data', false)
            ->assertJsonPath('footer.field_data_complete', true);
    }

    public function test_multi_sample_wastewater_then_coastal_requires_field_data(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $wwTypeIds = AnalysisType::query()
            ->whereIn('code', array_slice(OfficialAnalysisCatalog::wastewaterPhysicoIssue18TypeCodes(), 0, 1))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $coastalTypeIds = AnalysisType::query()
            ->whereIn('code', OfficialAnalysisCatalog::wastewaterPhysicoCoastalTypeCodes())
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'WW Then Coastal',
                'customer_email' => 'ww-then-coastal@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Wastewater',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $wwTypeIds,
                        'package_ids' => [],
                    ],
                    [
                        'description' => 'Coastal Water',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $coastalTypeIds,
                        'package_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->priceApproveReceiveAssign($job, $analyst);

        $wwSample = $job->samples()->orderBy('sort_order')->orderBy('id')->firstOrFail();
        $coastalSample = $job->samples()->where('description', 'Coastal Water')->firstOrFail();
        $fo2 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $fo2b = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2B')->firstOrFail();

        $wwPayload = ResultFooter::manifestPayload($job->fresh(['samples']), $fo2, null, $wwSample);
        $this->assertFalse($wwPayload['requires_field_data']);
        $this->assertFalse($wwPayload['show_field_data']);

        $coastalPayload = ResultFooter::manifestPayload($job->fresh(['samples']), $fo2b, null, $coastalSample);
        $this->assertTrue($coastalPayload['requires_field_data']);
        $this->assertTrue($coastalPayload['show_field_data']);
        $this->assertFalse($coastalPayload['field_data_complete']);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $coastalSample->id,
                'form_id' => $fo2b->id,
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'CW-MULTI',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['field_data_temperature']);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $wwSample->id,
                'form_id' => $fo2->id,
                'temperature_c' => '24',
                'humidity_pct' => '50',
                'test_report_no' => 'WW-ONLY',
            ])
            ->assertOk()
            ->assertJsonPath('footer.requires_field_data', false)
            ->assertJsonPath('footer.test_report_no', 'WW-ONLY');

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $coastalSample->id,
                'form_id' => $fo2b->id,
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'CW-MULTI',
                'field_data_temperature' => '27',
                'field_data_dissolved_oxygen' => '5.5',
                'field_data_time_of_sampling_from' => '8:15 AM',
                'field_data_time_of_sampling_to' => '8:45 AM',
            ])
            ->assertOk()
            ->assertJsonPath('footer.show_field_data', true)
            ->assertJsonPath('footer.requires_field_data', true)
            ->assertJsonPath('footer.field_data_complete', true)
            ->assertJsonPath('footer.test_report_no', 'CW-MULTI');

        $this->assertStringContainsString('Temperature – 27', (string) $coastalSample->fresh()->field_data);
        $job->refresh();
        $bySheet = ResultFooter::bySheetMap($job->result_footer);
        $this->assertSame('WW-ONLY', $bySheet[$wwSample->id.':LSP-7.8-FO2']['test_report_no'] ?? null);
        $this->assertSame('CW-MULTI', $bySheet[$coastalSample->id.':LSP-7.8-FO2B']['test_report_no'] ?? null);
    }

    public function test_fo4_test_report_number_only_fills_bag_without_prefix(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO4')->firstOrFail();
        $revision = $form->activeRevision();
        $this->assertNotNull($revision);

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO4 Report Number',
                'customer_email' => 'fo4-report@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Wastewater',
                        'matrix' => 'Liquid',
                        'package_ids' => [$package->id],
                        'analysis_type_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->priceApproveReceiveAssign($job, $analyst);
        $sample = $job->samples()->firstOrFail();

        $manifest = ResultFooter::manifestPayload($job->fresh(['samples']), $form, null, $sample);
        $this->assertTrue($manifest['requires_test_report']);
        $this->assertFalse($manifest['requires_atmosphere']);
        $this->assertFalse($manifest['test_report_complete']);
        $this->assertSame('MIC WW –', $manifest['test_report_prefix']);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $sample->id,
                'form_id' => $form->id,
                'test_report_no' => '4421',
            ])
            ->assertOk()
            ->assertJsonPath('footer.test_report_no', '4421')
            ->assertJsonPath('footer.test_report_prefix', 'MIC WW –')
            ->assertJsonPath('footer.requires_test_report', true)
            ->assertJsonPath('footer.requires_atmosphere', false)
            ->assertJsonPath('footer.test_report_complete', true)
            ->assertJsonPath('footer.atmosphere_complete', true);

        $job->refresh();
        $bucket = ResultFooter::bucketForSheet($job->result_footer, $sample->id, $form);
        $this->assertSame('4421', $bucket['test_report_no'] ?? null);
        $this->assertNull($bucket['temperature_c'] ?? null);
        $this->assertNull($bucket['humidity_pct'] ?? null);

        ControlledFormField::query()->create([
            'controlled_form_revision_id' => $revision->id,
            'name' => 'fo4_test_report_no',
            'label' => 'FO4 Test Report #',
            'field_type' => ControlledFormFieldType::Text,
            'page_number' => 1,
            'x' => 10,
            'y' => 10,
            'width' => 30,
            'height' => 5,
            'font_size' => 9,
            'data_source_key' => 'fo4_test_report_no',
            'z_order' => 99,
            'options' => [],
        ]);

        $bag = app(FieldValueResolver::class)->forResult(
            $revision->fresh()->load('fields'),
            $job->fresh(['samples', 'analyses.analysisType']),
            null,
            $form->fresh(['analysisPackage', 'analysisTypes']),
            $sample,
        );

        $this->assertSame('4421', $bag['fo4_test_report_no'] ?? null);
        $this->assertStringNotContainsString('MIC WW', (string) ($bag['fo4_test_report_no'] ?? ''));
        $this->assertArrayNotHasKey('fo5_test_report_no', $bag);
    }

    public function test_fo5_test_report_number_only_and_encode_requires_it(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();
        $revision = $form->activeRevision();
        $this->assertNotNull($revision);

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO5 Report Number',
                'customer_email' => 'fo5-report@example.com',
                'classification' => 'Potability',
                'samples' => [
                    [
                        'description' => 'Drinking water',
                        'matrix' => 'Liquid',
                        'package_ids' => [$package->id],
                        'analysis_type_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->priceApproveReceiveAssign($job, $analyst);
        $sample = $job->samples()->firstOrFail();
        $line = $job->fresh()->analyses()->firstOrFail();

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-10-20T10:00',
                'result_value' => '<1.1',
                'result_pass_fail' => 'Passed',
                'result_method' => 'Standard Method',
                'result_unit' => 'MPN/100ml',
                'result_remarks' => 'Ok',
            ])
            ->assertSessionHasErrors('result_footer');

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $sample->id,
                'form_id' => $form->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['temperature_c', 'humidity_pct', 'test_report_no']);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $sample->id,
                'form_id' => $form->id,
                'temperature_c' => '22',
                'humidity_pct' => '49',
                'test_report_no' => '9088',
            ])
            ->assertOk()
            ->assertJsonPath('footer.temperature_c', '22')
            ->assertJsonPath('footer.humidity_pct', '49')
            ->assertJsonPath('footer.test_report_no', '9088')
            ->assertJsonPath('footer.test_report_prefix', 'MICDW –')
            ->assertJsonPath('footer.requires_test_report', false)
            ->assertJsonPath('footer.requires_atmosphere', true);

        $job->refresh();
        $bucket = ResultFooter::bucketForSheet($job->result_footer, $sample->id, $form);
        $this->assertSame('9088', $bucket['test_report_no'] ?? null);
        $this->assertSame('22', $bucket['temperature_c'] ?? null);
        $this->assertSame('49', $bucket['humidity_pct'] ?? null);

        ControlledFormField::query()->create([
            'controlled_form_revision_id' => $revision->id,
            'name' => 'fo5_test_report_no',
            'label' => 'FO5 Test Report #',
            'field_type' => ControlledFormFieldType::Text,
            'page_number' => 1,
            'x' => 10,
            'y' => 10,
            'width' => 30,
            'height' => 5,
            'font_size' => 9,
            'data_source_key' => 'fo5_test_report_no',
            'z_order' => 99,
            'options' => [],
        ]);

        ControlledFormField::query()->create([
            'controlled_form_revision_id' => $revision->id,
            'name' => 'fo5_lab_conditions',
            'label' => 'FO5 Temp & Humidity',
            'field_type' => ControlledFormFieldType::Text,
            'page_number' => 1,
            'x' => 45,
            'y' => 10,
            'width' => 40,
            'height' => 5,
            'font_size' => 9,
            'data_source_key' => 'fo5_lab_conditions',
            'z_order' => 100,
            'options' => [],
        ]);

        $bag = app(FieldValueResolver::class)->forResult(
            $revision->fresh()->load('fields'),
            $job->fresh(['samples', 'analyses.analysisType']),
            null,
            $form->fresh(['analysisPackage', 'analysisTypes']),
            $sample,
        );

        $this->assertSame('9088', $bag['fo5_test_report_no'] ?? null);
        $this->assertStringNotContainsString('MICDW', (string) ($bag['fo5_test_report_no'] ?? ''));
        $this->assertSame('22°C, 49%', $bag['fo5_lab_conditions'] ?? null);
        $this->assertSame('22°C, 49%', ResultFooter::formatFo5LabConditions('22°C', '49%'));

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-10-20T10:00',
                'result_value' => '<1.1',
                'result_pass_fail' => 'Passed',
                'result_method' => 'Standard Method',
                'result_unit' => 'MPN/100ml',
                'result_remarks' => 'Ok',
            ])
            ->assertRedirect();
    }

    public function test_mixed_fo2_and_fo4_keep_independent_test_report_buckets(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();
        $wwType = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();
        $fo2 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $fo4 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO4')->firstOrFail();
        $microTypeIds = $package->analysisTypes()->pluck('analysis_types.id')->map(fn ($id) => (int) $id)->all();
        $selectedTypeIds = array_values(array_unique(array_merge($microTypeIds, [(int) $wwType->id])));

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'Mixed CHE MIC Footer',
                'customer_email' => 'mixed-che-mic@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Wastewater',
                        'matrix' => 'Liquid',
                        'package_ids' => [$package->id],
                        'analysis_type_ids' => $selectedTypeIds,
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->priceApproveReceiveAssign($job, $analyst);
        $sample = $job->samples()->firstOrFail();

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $sample->id,
                'form_id' => $fo2->id,
                'temperature_c' => '24',
                'humidity_pct' => '50',
                'test_report_no' => 'CHE-99',
            ])
            ->assertOk()
            ->assertJsonPath('footer.test_report_prefix', 'CHE WW –');

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $sample->id,
                'form_id' => $fo4->id,
                'test_report_no' => 'MIC-11',
            ])
            ->assertOk()
            ->assertJsonPath('footer.test_report_prefix', 'MIC WW –')
            ->assertJsonPath('footer.test_report_no', 'MIC-11');

        $job->refresh();
        $bySheet = ResultFooter::bySheetMap($job->result_footer);
        $this->assertSame('CHE-99', $bySheet[$sample->id.':LSP-7.8-FO2']['test_report_no'] ?? null);
        $this->assertSame('MIC-11', $bySheet[$sample->id.':LSP-7.8-FO4']['test_report_no'] ?? null);
        $this->assertSame('24', $bySheet[$sample->id.':LSP-7.8-FO2']['temperature_c'] ?? null);
        $this->assertNull($bySheet[$sample->id.':LSP-7.8-FO4']['temperature_c'] ?? null);
    }

    public function test_legacy_flat_result_footer_still_completes_atmosphere(): void
    {
        Storage::fake('local');
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $typeIds = AnalysisType::query()
            ->whereIn('code', array_slice(OfficialAnalysisCatalog::wastewaterPhysicoIssue18TypeCodes(), 0, 1))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'Legacy Footer',
                'customer_email' => 'legacy-footer@example.com',
                'classification' => 'Wastewater',
                'samples' => [
                    [
                        'description' => 'Wastewater',
                        'matrix' => 'Liquid',
                        'analysis_type_ids' => $typeIds,
                        'package_ids' => [],
                    ],
                ],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->priceApproveReceiveAssign($job, $analyst);
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $sample = $job->samples()->firstOrFail();

        $job->update([
            'result_footer' => [
                'temperature_c' => '22',
                'humidity_pct' => '48',
                'test_report_no' => 'LEGACY-1',
                'lab_conditions' => 'legacy',
            ],
        ]);

        $this->assertTrue(ResultFooter::isAtmosphereComplete($job->fresh(), $form, $sample));
        $payload = ResultFooter::manifestPayload($job->fresh(['samples']), $form, null, $sample);
        $this->assertTrue($payload['atmosphere_complete']);
        $this->assertSame('LEGACY-1', $payload['test_report_no']);
    }

    public function test_fo37_footer_fills_lab_conditions_bag(): void
    {
        Storage::fake('local');
        $this->seed();

        $this->assertTrue(ResultFooter::formSupportsFooter(
            ControlledForm::query()->where('form_code', 'LSP-7.8-FO37')->first(),
        ));

        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO37')->firstOrFail();
        $revision = $form->activeRevision();
        $this->assertNotNull($revision);

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $package = AnalysisPackage::query()->where('code', 'PKG-DW-PHYSICO')->firstOrFail();
        $typeIds = $package->analysisTypes()->pluck('analysis_types.id')
            ->map(fn ($id): int => (int) $id)
            ->take(3)
            ->all();
        $this->assertNotEmpty($typeIds);

        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => 'FO37 Atmosphere',
                'customer_email' => 'fo37-atmosphere@example.com',
                'classification' => 'Potability',
                'samples' => [
                    [
                        'description' => 'Tap water',
                        'matrix' => 'Liquid',
                    ],
                ],
                'package_ids' => [$package->id],
                'analysis_type_ids' => $typeIds,
            ])
            ->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->priceApproveReceiveAssign($job, $analyst);
        $sample = $job->samples()->firstOrFail();

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $sample->id,
                'form_id' => $form->id,
                'temperature_c' => '26',
                'humidity_pct' => '62',
                'test_report_no' => 'DW-77',
            ])
            ->assertOk()
            ->assertJsonPath('footer.requires_atmosphere', true)
            ->assertJsonPath('footer.show_notes_fields', false)
            ->assertJsonPath('footer.test_report_prefix', 'CHE DW –')
            ->assertJsonPath('footer.test_report_no', 'DW-77');

        $bag = app(FieldValueResolver::class)->forResult(
            $revision->load('fields'),
            $job->fresh(['samples', 'analyses.analysisType', 'packages']),
            null,
            $form->fresh(['analysisPackage', 'analysisTypes']),
            $sample,
        );

        $this->assertStringContainsString('Temp: 26', (string) ($bag['fo37_lab_conditions'] ?? ''));
        $this->assertStringContainsString('Humidity: 62', (string) ($bag['fo37_lab_conditions'] ?? ''));
        $this->assertStringContainsString('Method Detection Limit', (string) ($bag['fo37_lab_conditions'] ?? ''));
        $this->assertStringContainsString('CHE DW – DW-77', (string) ($bag['fo37_form_meta'] ?? ''));
        $this->assertStringNotContainsString('Page 1-1', (string) ($bag['fo37_form_meta'] ?? ''));
        $this->assertSame('- page 1/1 -', ResultFooter::pageStampText(1, 1));
    }

    /**
     * @param  array<string, mixed>  $footerExtras
     */
    private function advanceFo2JobToReady(JobOrder $job, array $footerExtras = []): void
    {
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $this->priceApproveReceiveAssign($job, $analyst);

        $resolved = app(\App\Services\AnalysisResultReportResolver::class)
            ->forJobOrder($job->fresh(['samples', 'analyses', 'packages']), $analyst);
        $sampleId = $resolved->sampleId ?? $job->samples()->value('id');
        $formId = $resolved->controlledForm?->id;

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", array_merge([
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'TR-001',
                ...( $sampleId ? ['sample_id' => (int) $sampleId] : []),
                ...( $formId ? ['form_id' => (int) $formId] : []),
            ], $footerExtras))
            ->assertOk();

        foreach ($job->fresh()->analyses as $line) {
            $this->actingAs($analyst)
                ->post("/analyst/tasks/{$line->id}/complete", [
                    'performed_at' => '2026-10-20T10:00',
                    'result_value' => '1.0',
                    'result_pass_fail' => 'Passed',
                    'result_method' => 'Standard Method',
                    'result_unit' => 'mg/L',
                    'result_remarks' => 'Ok',
                ])
                ->assertRedirect();
        }
    }

    private function priceApproveReceiveAssign(JobOrder $job, User $analyst): void
    {
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $lines = $job->analyses()->get();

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

        foreach ($job->fresh()->analyses as $line) {
            $line->update(['assigned_to' => $analyst->id]);
        }
    }
}
