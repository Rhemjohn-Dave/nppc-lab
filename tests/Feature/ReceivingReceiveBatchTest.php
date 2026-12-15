<?php

namespace Tests\Feature;

use App\Enums\JobOrderStatus;
use App\Models\AnalysisType;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceivingReceiveBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_receive_batch_sends_selected_job_orders(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $first = $this->createApprovedJob($receiving, $type, 'Batch One');
        $second = $this->createApprovedJob($receiving, $type, 'Batch Two');

        $this->actingAs($receiving)
            ->get('/receiving?status=jo_approved')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('receiving/index')
                ->has('sendable_ids', 2)
                ->where('sendable_count', 2));

        $this->actingAs($receiving)
            ->post('/receiving/receive-batch', [
                'job_order_ids' => [$first->id, $second->id],
                'status' => 'jo_approved',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', '2 job order(s) sent to analysts.');

        $this->assertSame(JobOrderStatus::InAnalysis, $first->fresh()->status);
        $this->assertSame(JobOrderStatus::InAnalysis, $second->fresh()->status);
    }

    public function test_receive_batch_all_matching_sends_eligible_and_skips_incomplete_bulk(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('is_active', true)->where('show_on_kiosk', true)->firstOrFail();

        $ready = $this->createApprovedJob($receiving, $type, 'Ready Job');

        $this->actingAs($receiving)
            ->post('/receiving/bulk-orders', [
                'customer_name' => 'Incomplete Bulk',
                'classification' => 'Potability',
                'see_attached_file' => true,
                'analysis_type_ids' => [$type->id],
                'samples' => [
                    ['description' => '', 'matrix' => 'Water'],
                    ['description' => '', 'matrix' => 'Water'],
                ],
            ])
            ->assertRedirect();

        $incomplete = JobOrder::query()->latest('id')->firstOrFail();
        $this->assertTrue($incomplete->is_receiving_bulk);

        $this->actingAs($receiving)
            ->patch("/receiving/{$incomplete->id}/pricing", [
                'lines' => $incomplete->analyses->map(fn ($line) => [
                    'id' => $line->id,
                    'unit_price' => 100,
                    'quantity' => 1,
                ])->all(),
            ])
            ->assertRedirect();

        $this->approveJobOrder($incomplete);
        $incomplete->refresh();
        $this->assertSame(JobOrderStatus::JoApproved, $incomplete->status);

        $this->actingAs($receiving)
            ->get('/receiving?status=jo_approved')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('receiving/index')
                ->where('sendable_count', 1)
                ->where('sendable_ids.0', $ready->id));

        $this->actingAs($receiving)
            ->post('/receiving/receive-batch', [
                'all_matching' => true,
                'status' => 'jo_approved',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', '1 job order(s) sent to analysts.');

        $this->assertSame(JobOrderStatus::InAnalysis, $ready->fresh()->status);
        $this->assertSame(JobOrderStatus::JoApproved, $incomplete->fresh()->status);
    }

    public function test_receive_batch_skips_laboratory_services_jobs(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('code', 'WW-08')->firstOrFail();

        $ready = $this->createApprovedJob($receiving, $type, 'Normal Job');

        $this->post('/intake/job-orders', [
            'customer_name' => 'Lab Services Job',
            'company_name' => 'Agency Co',
            'is_laboratory_services' => true,
            'samples' => [],
        ])->assertRedirect();

        $lab = JobOrder::query()->where('customer_name', 'Lab Services Job')->firstOrFail();
        $this->assertTrue($lab->is_laboratory_services);

        $this->actingAs($receiving)
            ->patch("/receiving/{$lab->id}/lab-services", [
                'services' => [
                    [
                        'name' => 'Consultation',
                        'quantity' => 1,
                        'unit_price' => 250,
                    ],
                ],
                'save_pricing' => true,
                'discount_percent' => 0,
            ])
            ->assertRedirect();

        $lab->refresh();
        $this->assertSame(JobOrderStatus::PendingJoApproval, $lab->status);

        $this->approveJobOrder($lab);
        $lab->refresh();
        $this->assertSame(JobOrderStatus::JoApproved, $lab->status);

        $this->actingAs($receiving)
            ->post('/receiving/receive-batch', [
                'job_order_ids' => [$ready->id, $lab->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success', '1 job order(s) sent to analysts.');

        $this->assertSame(JobOrderStatus::InAnalysis, $ready->fresh()->status);
        $this->assertSame(JobOrderStatus::JoApproved, $lab->fresh()->status);
    }

    private function createApprovedJob(User $receiving, AnalysisType $type, string $customerName): JobOrder
    {
        $this->actingAs($receiving)
            ->post('/intake/job-orders', [
                'customer_name' => $customerName,
                'customer_email' => strtolower(str_replace(' ', '.', $customerName)).'@example.com',
                'customer_contact' => '09171234567',
                'samples' => [
                    ['description' => 'Wastewater', 'matrix' => 'Liquid', 'classification' => 'Wastewater'],
                ],
                'analysis_type_ids' => [$type->id],
            ])
            ->assertRedirect();

        $job = JobOrder::query()->where('customer_name', $customerName)->firstOrFail();
        $line = $job->analyses()->firstOrFail();

        $this->actingAs($receiving)
            ->patch("/receiving/{$job->id}/pricing", [
                'lines' => [
                    ['id' => $line->id, 'unit_price' => 500, 'quantity' => 1],
                ],
            ])
            ->assertRedirect();

        $this->approveJobOrder($job);
        $job->refresh();
        $this->assertSame(JobOrderStatus::JoApproved, $job->status);

        return $job;
    }
}
