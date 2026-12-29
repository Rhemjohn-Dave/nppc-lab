<?php

namespace Tests\Feature;

use App\Enums\JobOrderStatus;
use App\Models\AnalysisPackage;
use App\Models\AnalysisType;
use App\Models\ControlledForm;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\AnalysisResultReportResolver;
use App\Services\JobOrderService;
use App\Support\OfficialAnalysisCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MixedSampleResultFormPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_wastewater_preview_on_mixed_job_does_not_use_drinking_water_form(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $dwPackage = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $wwTypeIds = AnalysisType::query()
            ->whereIn('code', array_slice(OfficialAnalysisCatalog::wastewaterPhysicoPanelTypeCodes(), 0, 11))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $this->post('/intake/job-orders', [
            'customer_name' => 'KOOLL',
            'company_name' => 'KOOLL Company, Inc.',
            'customer_email' => 'kooll-mixed@example.com',
            'samples' => [
                [
                    'classification' => 'Wastewater',
                    'sample_code' => '12635A',
                    'description' => 'Wastewater',
                    'matrix' => 'Liquid',
                    'analysis_type_ids' => $wwTypeIds,
                ],
                [
                    'classification' => 'Potability',
                    'sample_code' => '12635B',
                    'description' => 'Softwater',
                    'matrix' => 'Liquid',
                    'package_ids' => [$dwPackage->id],
                    'analysis_type_ids' => $dwPackage->orderedTypeIds(),
                ],
            ],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => $job->analyses->map(fn ($line) => [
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

        $job->refresh()->load(['samples', 'analyses', 'packages', 'packageLinks']);
        $waste = $job->samples->firstWhere('sample_code', '12635A');
        $drink = $job->samples->firstWhere('sample_code', '12635B');
        $this->assertNotNull($waste);
        $this->assertNotNull($drink);

        $resolver = app(AnalysisResultReportResolver::class);
        $reports = $resolver->reportsForJobOrder($job, $analyst, withValues: false);

        $wasteReports = $reports->filter(fn ($report) => (int) $report->sampleId === (int) $waste->id)->values();
        $drinkReports = $reports->filter(fn ($report) => (int) $report->sampleId === (int) $drink->id)->values();

        $this->assertNotEmpty($wasteReports, 'Wastewater sample should resolve a result form.');
        $this->assertSame(
            ['LSP-7.8-FO2'],
            $wasteReports->map(fn ($report) => $report->controlledForm?->form_code)->all(),
        );
        $this->assertSame(
            ['LSP-7.8-FO5'],
            $drinkReports->map(fn ($report) => $report->controlledForm?->form_code)->all(),
        );

        $fo2 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $fo5 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();

        $wastePreview = $this->actingAs($analyst)
            ->getJson("/analyst/job-orders/{$job->id}/result-report?sample_id={$waste->id}&form_id={$fo2->id}")
            ->assertOk();

        $this->assertSame('LSP-7.8-FO2', $wastePreview->json('form_id') ? ControlledForm::query()->find($wastePreview->json('form_id'))?->form_code : null);
        $this->assertSame((int) $waste->id, (int) $wastePreview->json('sample_id'));
        $this->assertStringNotContainsString('Microbiological Examination — Drinking Water Result Form', (string) $wastePreview->json('message'));
        $this->assertStringNotContainsString('Bacteriological — HPC', (string) $wastePreview->json('message'));

        $wrongFormPreview = $this->actingAs($analyst)
            ->getJson("/analyst/job-orders/{$job->id}/result-report?sample_id={$waste->id}&form_id={$fo5->id}")
            ->assertOk();

        $this->assertNotSame(
            (int) $drink->id,
            (int) $wrongFormPreview->json('sample_id'),
            'Preview for the wastewater sample must not fall back to the drinking-water sheet.',
        );
        $this->assertStringNotContainsString(
            'Microbiological Examination — Drinking Water Result Form',
            (string) $wrongFormPreview->json('message').' '.(string) $wrongFormPreview->json('title'),
        );
    }

    public function test_wastewater_micro_preview_on_mixed_job_uses_fo4(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $dwPackage = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $wwPackage = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Mixed Micro Customer',
            'customer_email' => 'mixed-micro@example.com',
            'samples' => [
                [
                    'classification' => 'Wastewater',
                    'sample_code' => 'WW-1',
                    'description' => 'Wastewater',
                    'matrix' => 'Liquid',
                    'package_ids' => [$wwPackage->id],
                    'analysis_type_ids' => $wwPackage->orderedTypeIds(),
                ],
                [
                    'classification' => 'Potability',
                    'sample_code' => 'DW-1',
                    'description' => 'Softwater',
                    'matrix' => 'Liquid',
                    'package_ids' => [$dwPackage->id],
                    'analysis_type_ids' => $dwPackage->orderedTypeIds(),
                ],
            ],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => $job->analyses->map(fn ($line) => [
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

        $job->refresh()->load(['samples', 'analyses', 'packages', 'packageLinks']);
        $waste = $job->samples->firstWhere('sample_code', 'WW-1');
        $drink = $job->samples->firstWhere('sample_code', 'DW-1');

        $resolver = app(AnalysisResultReportResolver::class);
        $reports = $resolver->reportsForJobOrder($job, $analyst, withValues: false);

        $this->assertSame(
            'LSP-7.8-FO4',
            $reports->first(fn ($report) => (int) $report->sampleId === (int) $waste->id)?->controlledForm?->form_code,
        );
        $this->assertSame(
            'LSP-7.8-FO5',
            $reports->first(fn ($report) => (int) $report->sampleId === (int) $drink->id)?->controlledForm?->form_code,
        );

        $fo4 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO4')->firstOrFail();
        $preview = $this->actingAs($analyst)
            ->getJson("/analyst/job-orders/{$job->id}/result-report?sample_id={$waste->id}&form_id={$fo4->id}")
            ->assertOk();

        $this->assertSame((int) $waste->id, (int) $preview->json('sample_id'));
        $this->assertSame((int) $fo4->id, (int) $preview->json('form_id'));
        $this->assertStringNotContainsString('Microbiological Examination — Drinking Water Result Form', (string) $preview->json('message'));
        $this->assertStringContainsString('Non-Drinking Water Result Form', (string) $preview->json('message').' '.(string) $preview->json('title'));
    }

    public function test_wastewater_physico_plus_hpc_still_previews_fo2_beside_drinking_water(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $dwPackage = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $wwTypeIds = AnalysisType::query()
            ->whereIn('code', array_slice(OfficialAnalysisCatalog::wastewaterPhysicoPanelTypeCodes(), 0, 10))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        $hpcId = (int) AnalysisType::query()->where('code', 'MB-01')->value('id');

        $this->post('/intake/job-orders', [
            'customer_name' => 'Mixed HPC Customer',
            'customer_email' => 'mixed-hpc@example.com',
            'samples' => [
                [
                    'classification' => 'Potability',
                    'sample_code' => 'DW-1',
                    'description' => 'Softwater',
                    'matrix' => 'Liquid',
                    'package_ids' => [$dwPackage->id],
                    'analysis_type_ids' => $dwPackage->orderedTypeIds(),
                ],
                [
                    'classification' => 'Wastewater',
                    'sample_code' => 'WW-1',
                    'description' => 'Wastewater',
                    'matrix' => 'Liquid',
                    'analysis_type_ids' => [...$wwTypeIds, $hpcId],
                ],
            ],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => $job->analyses->map(fn ($line) => [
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

        $job->refresh()->load(['samples', 'analyses', 'packages', 'packageLinks']);
        $waste = $job->samples->firstWhere('sample_code', 'WW-1');
        $drink = $job->samples->firstWhere('sample_code', 'DW-1');

        $resolver = app(AnalysisResultReportResolver::class);
        $reports = $resolver->reportsForJobOrder($job, $analyst, withValues: false);
        $wasteCodes = $reports
            ->filter(fn ($report) => (int) $report->sampleId === (int) $waste->id)
            ->map(fn ($report) => $report->controlledForm?->form_code)
            ->filter()
            ->values()
            ->all();

        $this->assertContains('LSP-7.8-FO2', $wasteCodes, 'Wastewater physico tests should still resolve FO2 when HPC is also selected.');

        $preview = $this->actingAs($analyst)
            ->getJson("/analyst/job-orders/{$job->id}/result-report?sample_id={$waste->id}")
            ->assertOk();

        $this->assertSame((int) $waste->id, (int) $preview->json('sample_id'));
        $this->assertStringNotContainsString(
            'Microbiological Examination — Drinking Water Result Form',
            (string) $preview->json('message').' '.(string) $preview->json('title'),
        );
        $this->assertNotSame((int) $drink->id, (int) $preview->json('sample_id'));

        $fo5 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();
        $mismatched = $resolver->pickReport($reports, (int) $waste->id, (int) $fo5->id);
        $this->assertSame((int) $waste->id, (int) $mismatched->sampleId);
        $this->assertSame('LSP-7.8-FO2', $mismatched->controlledForm?->form_code);
    }

    public function test_partial_wastewater_analyst_still_gets_fo2_lab_conditions_on_mixed_job(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $dwPackage = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $ammonia = AnalysisType::query()->where('code', 'WW-01')->firstOrFail();
        $ph = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();
        $bod = AnalysisType::query()->where('code', 'WW-02')->firstOrFail();
        $ecoli = AnalysisType::query()->where('code', 'DW-11')->firstOrFail();

        $analyst->analysisTypes()->sync([
            $ammonia->id,
            ...$dwPackage->orderedTypeIds(),
        ]);

        $this->post('/intake/job-orders', [
            'customer_name' => 'Partial Footer Customer',
            'customer_email' => 'partial-footer@example.com',
            'samples' => [
                [
                    'classification' => 'Wastewater',
                    'sample_code' => 'WW-1',
                    'description' => 'Wastewater',
                    'matrix' => 'Liquid',
                    'analysis_type_ids' => [$ammonia->id, $ph->id, $bod->id, $ecoli->id],
                ],
                [
                    'classification' => 'Potability',
                    'sample_code' => 'DW-1',
                    'description' => 'Softwater',
                    'matrix' => 'Liquid',
                    'package_ids' => [$dwPackage->id],
                    'analysis_type_ids' => $dwPackage->orderedTypeIds(),
                ],
            ],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => $job->analyses->map(fn ($line) => [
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

        $job->refresh()->load(['samples']);
        $waste = $job->samples->firstWhere('sample_code', 'WW-1');
        $this->assertNotNull($waste);

        $fo2 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();

        $this->actingAs($analyst)
            ->get('/analyst')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('analyst/index'));

        $jobRow = collect(app(JobOrderService::class)->consolidationsFor($analyst))
            ->firstWhere('id', $job->id);
        $this->assertNotNull($jobRow, 'Mixed job should stay in analyst consolidations.');
        $wasteRow = collect($jobRow['samples'] ?? [])->firstWhere('id', $waste->id);
        $this->assertNotNull($wasteRow);
        $fo2Row = collect($wasteRow['reports'] ?? [])->firstWhere('form_id', $fo2->id);
        $this->assertNotNull($fo2Row, 'Wastewater FO2 sheet should be available for lab conditions.');
        $this->assertSame('LSP-7.8-FO2', $fo2Row['footer']['form_code'] ?? null);
        $this->assertTrue((bool) ($fo2Row['footer']['can_edit'] ?? false));

        $fo2 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'sample_id' => $waste->id,
                'form_id' => $fo2->id,
                'temperature_c' => '23.5',
                'humidity_pct' => '55',
                'test_report_no' => '1001',
            ])
            ->assertOk();
    }

    public function test_stale_fo2_type_bindings_still_resolve_wastewater_lab_conditions(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $admin = User::where('email', 'admin@nppc.local')->firstOrFail();
        $dwPackage = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $ammonia = AnalysisType::query()->where('code', 'WW-01')->firstOrFail();
        $fo2 = ControlledForm::query()->where('form_code', 'LSP-7.8-FO2')->firstOrFail();
        $fo2->analysisTypes()->detach();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Stale FO2 Binding Customer',
            'customer_email' => 'stale-fo2@example.com',
            'samples' => [
                [
                    'classification' => 'Wastewater',
                    'sample_code' => 'WW-1',
                    'description' => 'Wastewater',
                    'matrix' => 'Liquid',
                    'analysis_type_ids' => [$ammonia->id],
                ],
                [
                    'classification' => 'Potability',
                    'sample_code' => 'DW-1',
                    'description' => 'Softwater',
                    'matrix' => 'Liquid',
                    'package_ids' => [$dwPackage->id],
                    'analysis_type_ids' => $dwPackage->orderedTypeIds(),
                ],
            ],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => $job->analyses->map(fn ($line) => [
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

        $job->refresh()->load(['samples']);
        $waste = $job->samples->firstWhere('sample_code', 'WW-1');
        $this->assertNotNull($waste);

        $reports = app(AnalysisResultReportResolver::class)
            ->reportsForJobOrder($job->fresh(['samples', 'analyses.analysisType', 'packageLinks.analysisPackage', 'packages']), $admin, withValues: false);
        $this->assertSame(
            'LSP-7.8-FO2',
            $reports->first(fn ($report) => (int) $report->sampleId === (int) $waste->id)?->controlledForm?->form_code,
        );

        $this->actingAs($admin)
            ->get('/analyst?q='.$job->reference_no)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('analyst/index')
                ->where('tasks', function ($tasks) use ($waste): bool {
                    return collect($tasks)->contains(
                        fn ($task) => (int) ($task['sample_id'] ?? 0) === (int) $waste->id
                            && ($task['report']['footer']['form_code'] ?? null) === 'LSP-7.8-FO2'
                            && (bool) ($task['report']['footer']['can_edit'] ?? false),
                    );
                }));
    }

    public function test_queue_job_outside_latest_forty_still_gets_lab_conditions(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $admin = User::where('email', 'admin@nppc.local')->firstOrFail();
        $ammonia = AnalysisType::query()->where('code', 'WW-01')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Older Queue Customer',
            'customer_email' => 'older-queue@example.com',
            'samples' => [
                [
                    'classification' => 'Wastewater',
                    'sample_code' => 'WW-OLD',
                    'description' => 'Wastewater',
                    'matrix' => 'Liquid',
                    'analysis_type_ids' => [$ammonia->id],
                ],
            ],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => $job->analyses->map(fn ($line) => [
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

        for ($i = 1; $i <= 40; $i++) {
            JobOrder::query()->create([
                'reference_no' => '26-F'.$i,
                'customer_name' => 'Filler Job '.$i,
                'status' => JobOrderStatus::InAnalysis,
            ]);
        }

        $this->assertNull(
            collect(app(JobOrderService::class)->consolidationsFor($admin))->firstWhere('id', $job->id),
            'Without the open queue job IDs, a job behind 40 newer in-analysis rows is omitted.',
        );

        $this->actingAs($admin)
            ->get('/analyst?q='.$job->reference_no)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('analyst/index')
                ->where('consolidations', function ($consolidations) use ($job): bool {
                    $row = collect($consolidations)->firstWhere('id', $job->id);

                    return is_array($row)
                        && (bool) data_get($row, 'samples.0.reports.0.footer.can_edit');
                })
                ->where('tasks', function ($tasks) use ($job): bool {
                    return collect($tasks)->contains(
                        fn ($task) => (int) ($task['job_order']['id'] ?? 0) === (int) $job->id
                            && (bool) ($task['report']['footer']['can_edit'] ?? false),
                    );
                }));
    }
}
