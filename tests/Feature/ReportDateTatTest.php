<?php

namespace Tests\Feature;

use App\Models\AnalysisPackage;
use App\Models\ControlledForm;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\FieldValueResolver;
use App\Support\ReportDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReportDateTatTest extends TestCase
{
    use RefreshDatabase;

    public function test_fo5_report_date_is_four_calendar_days_after_received(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'TAT FO5',
            'customer_email' => 'tat-fo5@example.com',
            'classification' => 'Potability',
            'samples' => [
                ['description' => 'Kitchen faucet', 'matrix' => 'Liquid'],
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
                    'unit_price' => 100,
                    'quantity' => 1,
                ])->all(),
            ])
            ->assertRedirect();

        $this->approveJobOrder($job);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $job = $job->fresh(['analyses', 'samples']);
        $revision = $form->activeRevision() ?? $form->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());
        $bag = app(FieldValueResolver::class)->forResult(
            $revision,
            $job,
            null,
            $form,
            $job->samples->first(),
        );

        $this->assertSame('07/25/2026', $bag['results.report_date']);
        $this->assertSame('07/25/2026', $bag['results.release_date']);
        $this->assertSame('07/25/2026', $bag['results.issued_date']);
        $this->assertNull($job->reviewed_at);
    }

    public function test_fo37_report_date_is_seven_working_days_after_received(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-PHYSICO')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO37')->firstOrFail();
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'TAT FO37',
            'customer_email' => 'tat-fo37@example.com',
            'classification' => 'Potability',
            'samples' => [
                ['description' => 'DW physico', 'matrix' => 'Liquid'],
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
                    'unit_price' => 100,
                    'quantity' => 1,
                ])->all(),
            ])
            ->assertRedirect();

        $this->approveJobOrder($job);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $job = $job->fresh(['analyses', 'samples']);
        $revision = $form->activeRevision() ?? $form->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());
        $bag = app(FieldValueResolver::class)->forResult(
            $revision,
            $job,
            null,
            $form,
            $job->samples->first(),
        );

        $this->assertSame('July 30, 2026', $bag['results.report_date']);
    }

    public function test_analyst_can_override_report_date_per_sheet(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO4')->firstOrFail();
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'TAT Override',
            'customer_email' => 'tat-override@example.com',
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

        $job = $job->fresh(['analyses', 'samples']);
        $sample = $job->samples->firstOrFail();

        $this->actingAs($analyst)
            ->patch("/analyst/job-orders/{$job->id}/report-date", [
                'sample_id' => $sample->id,
                'form_id' => $form->id,
                'report_date' => '2026-08-01',
            ])
            ->assertRedirect();

        $job = $job->fresh(['analyses', 'samples']);
        $revision = $form->activeRevision() ?? $form->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());
        $bag = app(FieldValueResolver::class)->forResult(
            $revision,
            $job,
            null,
            $form,
            $sample->fresh(),
        );

        $this->assertSame('August 1, 2026', $bag['results.report_date']);
        $this->assertNotNull(ReportDate::override($job, $sample, $form));

        $this->actingAs($analyst)
            ->patch("/analyst/job-orders/{$job->id}/report-date", [
                'sample_id' => $sample->id,
                'form_id' => $form->id,
                'reset' => true,
            ])
            ->assertRedirect();

        $job = $job->fresh(['analyses', 'samples']);
        $revision->setRelation('fields', collect());
        $bag = app(FieldValueResolver::class)->forResult(
            $revision,
            $job,
            null,
            $form,
            $sample->fresh(),
        );

        $this->assertSame('July 25, 2026', $bag['results.report_date']);
        $this->assertNull(ReportDate::override($job, $sample, $form));
    }

    public function test_fo5_report_and_release_date_bumps_by_one_only_when_fourth_day_is_sunday(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $form = ControlledForm::query()->where('form_code', 'LSP-7.8-FO5')->firstOrFail();
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();

        // Wednesday 2026-07-22 -> +4 is Sunday 2026-07-26 -> bumps +1 to Monday 2026-07-27
        $this->post('/intake/job-orders', [
            'customer_name' => 'TAT FO5 Wed',
            'customer_email' => 'tat-fo5-wed@example.com',
            'classification' => 'Potability',
            'samples' => [['description' => 'Faucet', 'matrix' => 'Liquid']],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $wedJob = JobOrder::query()->latest('id')->firstOrFail();
        $this->travelTo(Carbon::parse('2026-07-22 10:00:00', 'Asia/Manila'));
        $this->actingAs($receiving)->patch("/receiving/{$wedJob->id}/pricing", [
            'lines' => $wedJob->analyses()->get()->map(fn ($line) => [
                'id' => $line->id,
                'unit_price' => 100,
                'quantity' => 1,
            ])->all(),
        ])->assertRedirect();
        $this->approveJobOrder($wedJob);
        $this->actingAs($receiving)->post("/receiving/{$wedJob->id}/receive")->assertRedirect('/receiving');

        $wedJob = $wedJob->fresh(['analyses', 'samples']);
        $revision = $form->activeRevision() ?? $form->revisions()->firstOrFail();
        $revision->setRelation('fields', collect());
        $wedBag = app(FieldValueResolver::class)->forResult($revision, $wedJob, null, $form, $wedJob->samples->first());

        $this->assertSame('07/27/2026', $wedBag['results.report_date']);
        $this->assertSame('07/27/2026', $wedBag['results.release_date']);

        // Thursday 2026-07-23 -> +4 is Monday 2026-07-27 (not Sunday) -> stays Monday 2026-07-27
        $this->post('/intake/job-orders', [
            'customer_name' => 'TAT FO5 Thu',
            'customer_email' => 'tat-fo5-thu@example.com',
            'classification' => 'Potability',
            'samples' => [['description' => 'Faucet', 'matrix' => 'Liquid']],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $thuJob = JobOrder::query()->latest('id')->firstOrFail();
        $this->travelTo(Carbon::parse('2026-07-23 10:00:00', 'Asia/Manila'));
        $this->actingAs($receiving)->patch("/receiving/{$thuJob->id}/pricing", [
            'lines' => $thuJob->analyses()->get()->map(fn ($line) => [
                'id' => $line->id,
                'unit_price' => 100,
                'quantity' => 1,
            ])->all(),
        ])->assertRedirect();
        $this->approveJobOrder($thuJob);
        $this->actingAs($receiving)->post("/receiving/{$thuJob->id}/receive")->assertRedirect('/receiving');

        $thuJob = $thuJob->fresh(['analyses', 'samples']);
        $thuBag = app(FieldValueResolver::class)->forResult($revision, $thuJob, null, $form, $thuJob->samples->first());

        $this->assertSame('07/27/2026', $thuBag['results.report_date']);
        $this->assertSame('07/27/2026', $thuBag['results.release_date']);
    }

    public function test_fo5_syncs_performed_at_across_all_three_tests_on_same_sample(): void
    {
        $this->seed();

        $package = AnalysisPackage::query()->where('code', 'PKG-DW-BACT')->firstOrFail();
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'FO5 Sync',
            'customer_email' => 'fo5-sync@example.com',
            'classification' => 'Potability',
            'samples' => [
                ['description' => 'Sample 1', 'matrix' => 'Liquid'],
                ['description' => 'Sample 2', 'matrix' => 'Liquid'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($receiving)->patch("/receiving/{$job->id}/pricing", [
            'lines' => $job->analyses()->get()->map(fn ($line) => [
                'id' => $line->id,
                'unit_price' => 100,
                'quantity' => 1,
            ])->all(),
        ])->assertRedirect();
        $this->approveJobOrder($job);
        $this->actingAs($receiving)->post("/receiving/{$job->id}/receive")->assertRedirect('/receiving');

        $job = $job->fresh(['analyses', 'samples']);
        $sample1 = $job->samples->first();
        $sample2 = $job->samples->last();

        $sample1Lines = $job->analyses->where('sample_id', $sample1->id)->values();
        $sample2Lines = $job->analyses->where('sample_id', $sample2->id)->values();
        $this->assertCount(3, $sample1Lines);
        $this->assertCount(3, $sample2Lines);

        $firstLine = $sample1Lines->first();
        $response = $this->actingAs($analyst)
            ->postJson("/analyst/tasks/{$firstLine->id}/draft", [
                'performed_at' => '2026-07-22T09:30',
            ])
            ->assertOk();

        $syncedIds = $response->json('synced_task_ids');
        $this->assertCount(2, $syncedIds);
        $this->assertEqualsCanonicalizing(
            $sample1Lines->slice(1)->pluck('id')->all(),
            $syncedIds,
        );

        foreach ($sample1Lines as $line) {
            $fresh = $line->fresh();
            $this->assertNotNull($fresh->performed_at);
            $this->assertSame(
                '2026-07-22T09:30',
                $fresh->performed_at->timezone('Asia/Manila')->format('Y-m-d\TH:i'),
            );
        }

        foreach ($sample2Lines as $line) {
            $this->assertNull($line->fresh()->performed_at);
        }

        // Also editable when awaiting Head review and after Head release
        $job->update(['status' => \App\Enums\JobOrderStatus::PendingReview]);
        $sample1->update(['released_at' => now()]);
        $sample1Lines->each(fn ($line) => $line->update(['status' => \App\Enums\JobOrderAnalysisStatus::Completed]));

        $this->actingAs($analyst)
            ->patchJson("/analyst/tasks/{$firstLine->id}/performed-at", [
                'performed_at' => '2026-07-23T14:15',
            ])
            ->assertOk()
            ->assertJsonPath('task.performed_at', '2026-07-23T14:15');

        foreach ($sample1Lines as $line) {
            $this->assertSame(
                '2026-07-23T14:15',
                $line->fresh()->performed_at->timezone('Asia/Manila')->format('Y-m-d\TH:i'),
            );
        }
    }
}
