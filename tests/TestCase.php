<?php

namespace Tests;

use App\Models\ControlledForm;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\AnalysisResultReportResolver;
use App\Support\ResultFooter;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    protected function approveJobOrder(JobOrder|int $job): void
    {
        $id = $job instanceof JobOrder ? $job->id : $job;
        $head = User::where('email', 'head@nppc.local')->firstOrFail();

        $this->actingAs($head)
            ->post("/head/{$id}/approve")
            ->assertRedirect('/head/jo?tab=pending');
    }

    /**
     * Payload for POST /analyst/tasks/{id}/complete under the unified encode rules.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function completeResultPayload(array $overrides = []): array
    {
        return array_merge([
            'performed_at' => '2026-07-29T15:00',
            'result_value' => '1.0',
            'result_pass_fail' => 'Passed',
            'result_method' => 'Standard Method',
            'result_unit' => null,
            'result_remarks' => null,
        ], $overrides);
    }

    /**
     * Seed Test Report # on FO4/FO5 sheets so encode is not blocked.
     */
    protected function seedMicroTestReportNumbers(JobOrder $job, string $number = '1'): void
    {
        $job->loadMissing(['samples', 'analyses', 'packages', 'packageLinks']);
        $admin = User::where('email', 'admin@nppc.local')->first()
            ?? User::where('email', 'analyst@nppc.local')->firstOrFail();

        $reports = app(AnalysisResultReportResolver::class)
            ->reportsForJobOrder($job, $admin, withValues: false);

        $existing = is_array($job->result_footer) ? $job->result_footer : [];
        $touched = false;

        foreach ($reports as $report) {
            $form = $report->controlledForm;
            if ($form === null || ! ResultFooter::formRequiresTestReportOnly($form)) {
                continue;
            }

            $sampleId = $report->sampleId ?? $job->samples->first()?->id;
            if ($sampleId === null) {
                continue;
            }

            $existing = ResultFooter::mergeIntoStorage(
                $existing,
                (int) $sampleId,
                $form,
                ResultFooter::normalizeForStorage(['test_report_no' => $number], $form),
            );
            $touched = true;
        }

        if (! $touched) {
            foreach (['LSP-7.8-FO4', 'LSP-7.8-FO5'] as $code) {
                $form = ControlledForm::query()->where('form_code', $code)->first();
                if ($form === null || $form->analysis_package_id === null) {
                    continue;
                }
                $onJob = $job->packages->contains(
                    fn ($pkg) => (int) $pkg->id === (int) $form->analysis_package_id,
                );
                if (! $onJob) {
                    continue;
                }
                foreach ($job->samples as $sample) {
                    $existing = ResultFooter::mergeIntoStorage(
                        $existing,
                        (int) $sample->id,
                        $form,
                        ResultFooter::normalizeForStorage(['test_report_no' => $number], $form),
                    );
                    $touched = true;
                }
            }
        }

        if ($touched) {
            $job->forceFill(['result_footer' => $existing])->save();
        }
    }
}
