<?php

namespace Tests\Feature;

use App\Enums\JobOrderAnalysisStatus;
use App\Enums\JobOrderStatus;
use App\Mail\RequestReceivedMail;
use App\Mail\ResultsReadyMail;
use App\Models\AnalysisPackage;
use App\Models\AnalysisType;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class LabWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_intake_to_pickup_happy_path(): void
    {
        Mail::fake();

        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $head = User::where('email', 'head@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Jane Farmer',
            'customer_email' => 'jane@example.com',
            'customer_contact' => '09171234567',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
            ],
            'analysis_type_ids' => [$type->id],
        ])->assertRedirect();

        $job = JobOrder::query()->firstOrFail();
        $this->assertSame(JobOrderStatus::DraftSubmitted, $job->status);
        Mail::assertSent(RequestReceivedMail::class, fn ($mail) => $mail->hasTo('jane@example.com'));

        $line = $job->analyses()->firstOrFail();

        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => [
                    ['id' => $line->id, 'unit_price' => 500, 'quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $job->refresh();
        $this->assertSame(JobOrderStatus::PendingJoApproval, $job->status);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertSessionHasErrors('job_order');

        $this->approveJobOrder($job);

        $job->refresh();
        $this->assertSame(JobOrderStatus::JoApproved, $job->status);
        $this->assertNotNull($job->jo_approved_at);
        $this->assertSame($head->id, $job->jo_approved_by);

        $this->actingAs($receiving)
            ->get('/receiving?status=jo_approved')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('receiving/index')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $job->id)
                ->where('orders.data.0.can_receive', true));

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $job->refresh();
        $this->assertSame(JobOrderStatus::InAnalysis, $job->status);

        $line->refresh();
        $this->assertNull($line->assigned_to);

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/draft", [
                'performed_at' => '2026-07-29T15:00',
                'result_value' => '12.4',
                'result_unit' => '%',
            ])
            ->assertOk();

        $line->refresh();
        $this->assertSame($analyst->id, $line->assigned_to);
        $this->assertSame(JobOrderAnalysisStatus::InProgress, $line->status);
        $this->assertSame('12.4', $line->result_value);

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'TR-001',
            ])
            ->assertOk();

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-07-29T15:00',
                'result_value' => '12.5',
                    'result_pass_fail' => 'Passed',
                    'result_method' => 'Standard Method',
                'result_unit' => '%',
            ])
            ->assertRedirect();

        $line->refresh();
        $this->assertSame(JobOrderAnalysisStatus::Completed, $line->status);

        $job->refresh();
        $this->assertSame(JobOrderStatus::InAnalysis, $job->status);
        Mail::assertNotSent(ResultsReadyMail::class);

        $this->actingAs($analyst)
            ->post("/analyst/job-orders/{$job->id}/submit-for-review", [
                'signatories' => $this->resultSignatories(),
            ])
            ->assertRedirect();

        $job->refresh();
        $this->assertSame(JobOrderStatus::PendingReview, $job->status);
        Mail::assertNotSent(ResultsReadyMail::class);

        $this->actingAs($head)
            ->get('/history')
            ->assertOk();

        $this->actingAs($analyst)
            ->get('/history')
            ->assertForbidden();

        $this->actingAs($head)
            ->post("/head/{$job->id}/sign", [
                'review_notes' => 'Signed end of day',
            ])
            ->assertRedirect('/head/results?tab=unsigned');

        $job->refresh();
        $this->assertSame(JobOrderStatus::ReadyForPickup, $job->status);
        $this->assertNotNull($job->reviewed_at);
        $this->assertSame($head->id, $job->reviewed_by);
        Mail::assertSent(ResultsReadyMail::class);
    }

    public function test_analyst_only_sees_jobs_after_pricing_and_receive(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Sam Customer',
            'customer_email' => 'sam@example.com',
            'customer_contact' => '09170000000',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
            ],
            'analysis_type_ids' => [$type->id],
        ])->assertRedirect();

        $job = JobOrder::query()->firstOrFail();
        $line = $job->analyses()->firstOrFail();

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertSessionHasErrors('job_order');

        $this->actingAs($analyst)
            ->get('/analyst')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('analyst/index')
                ->has('tasks', 0));

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-07-29T15:00',
                'result_value' => '1.0',
                    'result_pass_fail' => 'Passed',
                    'result_method' => 'Standard Method',
            ])
            ->assertSessionHasErrors('analysis');

        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => [
                    ['id' => $line->id, 'unit_price' => 250, 'quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $this->actingAs($analyst)
            ->get('/analyst')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('tasks', 0));

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertSessionHasErrors('job_order');

        $this->approveJobOrder($job);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $this->actingAs($analyst)
            ->get('/analyst')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('analyst/index')
                ->has('tasks', 1)
                ->where('jobs.total', 1)
                ->where('jobs.from', 1)
                ->where('jobs.to', 1)
                ->has('jobs.links'));
    }

    public function test_intake_allows_missing_customer_email(): void
    {
        $this->seed();

        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'No Email Customer',
            'customer_contact' => '09171234567',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
            ],
            'analysis_type_ids' => [$type->id],
        ])->assertRedirect();

        $job = JobOrder::query()->where('customer_name', 'No Email Customer')->firstOrFail();
        $this->assertNull($job->customer_email);
    }

    public function test_intake_rejects_invalid_customer_email(): void
    {
        $this->seed();

        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $this->from('/intake/create')
            ->post('/intake/job-orders', [
                'customer_name' => 'Bad Email Customer',
                'customer_email' => 'not-an-email',
                'customer_contact' => '09171234567',
                'samples' => [
                    ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
                ],
                'analysis_type_ids' => [$type->id],
            ])
            ->assertRedirect('/intake/create')
            ->assertSessionHasErrors('customer_email');
    }

    public function test_head_can_batch_sign_finished_jobs(): void
    {
        Mail::fake();
        $this->seed();

        $head = User::where('email', 'head@nppc.local')->firstOrFail();
        $first = $this->createFinishedJob('Batch One', 'batch-one@example.com');
        $second = $this->createFinishedJob('Batch Two', 'batch-two@example.com');

        $this->actingAs($head)
            ->post('/head/sign-batch', [
                'job_order_ids' => [$first->id, $second->id],
                'review_notes' => 'End of day batch',
            ])
            ->assertRedirect('/head/results?tab=unsigned');

        $first->refresh();
        $second->refresh();
        $this->assertNotNull($first->reviewed_at);
        $this->assertNotNull($second->reviewed_at);
        $this->assertSame($head->id, $first->reviewed_by);
        $this->assertSame($head->id, $second->reviewed_by);
    }

    public function test_head_can_return_a_line_to_the_analyst(): void
    {
        Mail::fake();
        $this->seed();

        $head = User::where('email', 'head@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $job = $this->createFinishedJob('Return Customer', 'return@example.com');
        $line = $job->analyses()->firstOrFail();
        $performedAt = $line->performed_at?->copy();
        $this->assertNotNull($performedAt);
        $signatoriesBefore = $job->result_signatories;
        $this->assertNotEmpty($signatoriesBefore);

        $this->actingAs($head)
            ->post("/head/{$job->id}/return", [
                'analysis_ids' => [$line->id],
                'review_notes' => 'Please recheck the pH reading.',
            ])
            ->assertRedirect('/head/results');

        $job->refresh();
        $line->refresh();
        $this->assertSame(JobOrderStatus::InAnalysis, $job->status);
        $this->assertSame(JobOrderAnalysisStatus::Returned, $line->status);
        $this->assertNull($line->result_value);
        $this->assertNotNull($line->performed_at);
        $this->assertTrue($performedAt->equalTo($line->performed_at));
        $this->assertSame($signatoriesBefore, $job->result_signatories);

        $this->actingAs($analyst)
            ->get('/analyst?status=returned')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('analyst/index')
                ->where('filters.status', 'returned')
                ->has('tasks', 1)
                ->where('tasks.0.status', JobOrderAnalysisStatus::Returned->value)
                ->where('tasks.0.job_order.review_notes', 'Please recheck the pH reading.')
                ->where('jobs.total', 1));
    }

    public function test_returned_assay_recomplete_reuses_stored_performed_at(): void
    {
        Mail::fake();
        $this->seed();

        $head = User::where('email', 'head@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $job = $this->createFinishedJob('Return Keep Stamp', 'return-stamp@example.com');
        $line = $job->analyses()->firstOrFail();
        $performedAt = $line->performed_at?->copy();
        $this->assertNotNull($performedAt);

        $this->actingAs($head)
            ->post("/head/{$job->id}/return", [
                'analysis_ids' => [$line->id],
                'review_notes' => 'Recheck value only.',
            ])
            ->assertRedirect('/head/results');

        $line->refresh();
        $this->assertSame(JobOrderAnalysisStatus::Returned, $line->status);
        $this->assertTrue($performedAt->equalTo($line->performed_at));

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'result_value' => '1.2',
                'result_pass_fail' => 'Passed',
                'result_method' => 'Standard Method',
            ])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $line->refresh();
        $this->assertSame(JobOrderAnalysisStatus::Completed, $line->status);
        $this->assertSame('1.2', $line->result_value);
        $this->assertNotNull($line->performed_at);
        $this->assertTrue($performedAt->equalTo($line->performed_at));
    }

    public function test_head_cannot_return_after_results_are_released(): void
    {
        Mail::fake();
        $this->seed();

        $head = User::where('email', 'head@nppc.local')->firstOrFail();
        $job = $this->createFinishedJob('Released Return Block', 'released-return@example.com');
        $line = $job->analyses()->firstOrFail();

        $this->actingAs($head)
            ->post("/head/{$job->id}/sign", [
                'review_notes' => 'Released',
            ])
            ->assertRedirect('/head/results?tab=unsigned');

        $job->refresh();
        $this->assertSame(JobOrderStatus::ReadyForPickup, $job->status);
        $this->assertNotNull($job->reviewed_at);

        $this->actingAs($head)
            ->post("/head/{$job->id}/return", [
                'analysis_ids' => [$line->id],
                'review_notes' => 'Too late',
            ])
            ->assertSessionHasErrors('job_order');

        $job->refresh();
        $line->refresh();
        $this->assertSame(JobOrderStatus::ReadyForPickup, $job->status);
        $this->assertSame(JobOrderAnalysisStatus::Completed, $line->status);
        $this->assertNotNull($line->result_value);
    }

    public function test_completed_analysis_cannot_be_overwritten_without_return(): void
    {
        Mail::fake();
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Guard Customer',
            'customer_email' => 'guard@example.com',
            'customer_contact' => '09170000000',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
            ],
            'analysis_type_ids' => [$type->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $line = $job->analyses()->firstOrFail();

        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => [
                    ['id' => $line->id, 'unit_price' => 250, 'quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $this->approveJobOrder($job);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'TR-001',
            ])
            ->assertOk();

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-07-29T15:00',
                'result_value' => '10',
                    'result_pass_fail' => 'Passed',
                    'result_method' => 'Standard Method',
                'result_unit' => 'mg/L',
            ])
            ->assertRedirect();

        $line->refresh();
        $this->assertSame(JobOrderAnalysisStatus::Completed, $line->status);

        $this->actingAs($analyst)
            ->from('/analyst')
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-07-29T15:00',
                'result_value' => '99',
                    'result_pass_fail' => 'Passed',
                    'result_method' => 'Standard Method',
                'result_unit' => 'mg/L',
            ])
            ->assertRedirect('/analyst')
            ->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertSame('99', $line->result_value);
        $this->assertSame(JobOrderAnalysisStatus::Completed, $line->status);
    }

    public function test_analyst_can_edit_result_after_send_to_head_and_after_release(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $head = User::where('email', 'head@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Post Release Edit',
            'customer_email' => 'post-release@example.com',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
            ],
            'analysis_type_ids' => [$type->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $line = $job->analyses()->firstOrFail();

        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => [
                    ['id' => $line->id, 'unit_price' => 250, 'quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $this->approveJobOrder($job);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'TR-001',
            ])
            ->assertOk();

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", $this->completeResultPayload([
                'result_value' => '10',
                'result_unit' => 'mg/L',
            ]))
            ->assertRedirect();

        $this->actingAs($analyst)
            ->post("/analyst/job-orders/{$job->id}/submit-for-review", [
                'signatories' => $this->resultSignatories(),
            ])
            ->assertRedirect();

        $job->refresh();
        $this->assertSame(JobOrderStatus::PendingReview, $job->status);

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", $this->completeResultPayload([
                'result_value' => '11',
                'result_unit' => 'mg/L',
                'result_method' => 'Updated Method',
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertSame('11', $line->result_value);
        $this->assertSame('Updated Method', $line->result_method);
        $this->assertSame(JobOrderAnalysisStatus::Completed, $line->status);
        $this->assertSame(JobOrderStatus::PendingReview, $job->fresh()->status);

        $this->actingAs($head)
            ->post("/head/{$job->id}/sign")
            ->assertRedirect();

        $this->assertSame(JobOrderStatus::ReadyForPickup, $job->fresh()->status);

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", $this->completeResultPayload([
                'result_value' => '12',
                'result_pass_fail' => 'Failed',
                'result_unit' => 'mg/L',
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $line->refresh()->loadMissing('analysisType');
        $this->assertSame('12', $line->result_value);
        if ($line->analysisType?->requires_pass_fail) {
            $this->assertSame('Failed', $line->result_pass_fail);
        }
        $this->assertSame(JobOrderStatus::ReadyForPickup, $job->fresh()->status);
    }

    public function test_filtered_queue_links_return_expected_filters(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $head = User::where('email', 'head@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();

        $this->actingAs($receiving)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('dashboard'));

        $this->actingAs($receiving)
            ->get('/receiving?status=draft_submitted')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('receiving/index')
                ->where('filters.status', 'draft_submitted')
                ->where('filters.sort', 'newest'));

        $this->actingAs($receiving)
            ->get('/receiving?sort=newest')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('receiving/index')
                ->where('filters.sort', 'newest'));

        $this->actingAs($head)
            ->get('/head/results?tab=unsigned')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('head/results')
                ->where('filters.tab', 'unsigned')
                ->where('filters.day', '')
                ->where('filters.analyst_id', null)
                ->has('analysts')
                ->has('today')
                ->has('yesterday'));

        $this->actingAs($head)
            ->get('/history?status=unsigned')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('history/index')
                ->where('filters.status', 'unsigned'));

        $this->actingAs($analyst)
            ->get('/analyst?status=returned')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('analyst/index')
                ->where('filters.status', 'returned'));
    }

    public function test_head_results_filters_by_release_day_and_analyst(): void
    {
        $this->seed();

        $head = User::where('email', 'head@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $other = User::query()->create([
            'name' => 'Filter Other Analyst',
            'email' => 'filter-other-analyst@nppc.local',
            'password' => 'password',
            'email_verified_at' => now(),
        ]);
        $other->assignRole('analyst');

        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();
        $labTz = (string) config('app.lab_timezone', 'Asia/Manila');
        $today = now($labTz)->toDateString();
        $yesterday = now($labTz)->subDay()->toDateString();

        $releasedToday = JobOrder::query()->create([
            'reference_no' => 'NPPC-FILTER-TODAY',
            'customer_name' => 'Released Today',
            'customer_email' => 'released-today@example.com',
            'status' => JobOrderStatus::ReadyForPickup,
            'total_cost' => 100,
            'reviewed_at' => now($labTz)->startOfDay()->addHours(10),
            'reviewed_by' => $head->id,
        ]);
        $releasedToday->analyses()->create([
            'analysis_type_id' => $type->id,
            'name' => $type->name,
            'status' => JobOrderAnalysisStatus::Completed,
            'assigned_to' => $analyst->id,
            'unit_price' => 100,
            'quantity' => 1,
            'total_cost' => 100,
        ]);

        $releasedYesterday = JobOrder::query()->create([
            'reference_no' => 'NPPC-FILTER-YDAY',
            'customer_name' => 'Released Yesterday',
            'customer_email' => 'released-yesterday@example.com',
            'status' => JobOrderStatus::ReadyForPickup,
            'total_cost' => 100,
            'reviewed_at' => now($labTz)->subDay()->startOfDay()->addHours(10),
            'reviewed_by' => $head->id,
        ]);
        $releasedYesterday->analyses()->create([
            'analysis_type_id' => $type->id,
            'name' => $type->name,
            'status' => JobOrderAnalysisStatus::Completed,
            'assigned_to' => $other->id,
            'unit_price' => 100,
            'quantity' => 1,
            'total_cost' => 100,
        ]);

        $this->actingAs($head)
            ->get('/head/results?tab=signed&day='.$yesterday)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('head/results')
                ->where('filters.tab', 'signed')
                ->where('filters.day', $yesterday)
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $releasedYesterday->id));

        $this->actingAs($head)
            ->get('/head/results?tab=signed&day='.$today.'&analyst_id='.$analyst->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('head/results')
                ->where('filters.tab', 'signed')
                ->where('filters.day', $today)
                ->where('filters.analyst_id', $analyst->id)
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $releasedToday->id));

        $this->actingAs($head)
            ->get('/head/results?tab=signed&day='.$today.'&analyst_id='.$other->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('head/results')
                ->where('filters.analyst_id', $other->id)
                ->has('orders.data', 0));
    }

    public function test_completing_tests_does_not_send_to_head_until_designated_analyst_submits(): void
    {
        Mail::fake();
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $other = User::query()->create([
            'name' => 'Other Analyst',
            'email' => 'other-analyst@nppc.local',
            'password' => 'password',
            'email_verified_at' => now(),
        ]);
        $other->assignRole('analyst');

        $package = AnalysisPackage::query()->where('code', 'PKG-MIC-NDW')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => 'Consolidate Customer',
            'customer_email' => 'consolidate@example.com',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
            ],
            'package_ids' => [$package->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $lines = $job->analyses()->get();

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

        $this->actingAs($analyst)
            ->post("/analyst/job-orders/{$job->id}/submit-for-review")
            ->assertSessionHasErrors('job_order');

        $job->refresh();
        $this->seedMicroTestReportNumbers($job);
        $lines = $job->analyses()->with('assignee')->get();

        foreach ($lines as $line) {
            $worker = $line->assignee ?? $analyst;
            $this->actingAs($worker)
                ->post("/analyst/tasks/{$line->id}/complete", [
                    'performed_at' => '2026-07-29T15:00',
                    'result_value' => 'ND',
                    'result_pass_fail' => 'Passed',
                    'result_method' => 'Standard Method'
                ])
                ->assertRedirect();
        }

        $job->refresh();
        $this->assertSame(JobOrderStatus::InAnalysis, $job->status);

        $this->actingAs($other)
            ->post("/analyst/job-orders/{$job->id}/submit-for-review")
            ->assertSessionHasErrors('job_order');

        $this->actingAs($analyst)
            ->post("/analyst/job-orders/{$job->id}/submit-for-review", [
                'signatories' => $this->resultSignatories(),
            ])
            ->assertRedirect();

        $job->refresh();
        $this->assertSame(JobOrderStatus::PendingReview, $job->status);
    }

    /**
     * @return list<array{name: string, prc_id: string}>
     */
    private function resultSignatories(): array
    {
        return [
            ['name' => 'Test Analyst', 'prc_id' => '445566'],
            ['name' => 'Second Analyst', 'prc_id' => '778899'],
            ['name' => 'Third Analyst', 'prc_id' => '112233'],
            ['name' => 'Fourth Analyst', 'prc_id' => '334455'],
        ];
    }

    private function createFinishedJob(string $customerName, string $email): JobOrder
    {
        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $this->post('/intake/job-orders', [
            'customer_name' => $customerName,
            'customer_email' => $email,
            'customer_contact' => '09170000000',
            'samples' => [
                ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
            ],
            'analysis_type_ids' => [$type->id],
        ])->assertRedirect();

        $job = JobOrder::query()->latest('id')->firstOrFail();
        $line = $job->analyses()->firstOrFail();

        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => [
                    ['id' => $line->id, 'unit_price' => 250, 'quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $this->approveJobOrder($job);

        $this->actingAs($receiving)
            ->post("/receiving/{$job->id}/receive")
            ->assertRedirect('/receiving');

        $this->actingAs($analyst)
            ->putJson("/analyst/job-orders/{$job->id}/result-footer", [
                'temperature_c' => '25',
                'humidity_pct' => '55',
                'test_report_no' => 'TR-001',
            ])
            ->assertOk();

        $this->actingAs($analyst)
            ->post("/analyst/tasks/{$line->id}/complete", [
                'performed_at' => '2026-07-29T15:00',
                'result_value' => '1.0',
                    'result_pass_fail' => 'Passed',
                    'result_method' => 'Standard Method',
            ])
            ->assertRedirect();

        $this->actingAs($analyst)
            ->post("/analyst/job-orders/{$job->id}/submit-for-review", [
                'signatories' => $this->resultSignatories(),
            ])
            ->assertRedirect();

        $job->refresh();
        $this->assertSame(JobOrderStatus::PendingReview, $job->status);

        return $job;
    }
}
