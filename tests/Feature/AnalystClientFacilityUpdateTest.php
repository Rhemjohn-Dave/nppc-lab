<?php

namespace Tests\Feature;

use App\Enums\JobOrderStatus;
use App\Models\AnalysisType;
use App\Models\Customer;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\FieldValueResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnalystClientFacilityUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_analyst_can_update_client_facility_for_results_and_directory(): void
    {
        $this->seed();

        $receiving = User::where('email', 'receiving@nppc.local')->firstOrFail();
        $analyst = User::where('email', 'analyst@nppc.local')->firstOrFail();
        $other = User::where('email', 'analyst2@nppc.local')->firstOrFail();
        $type = AnalysisType::query()->where('code', 'PX-01')->firstOrFail();
        $analyst->analysisTypes()->syncWithoutDetaching([$type->id]);
        $other->analysisTypes()->detach($type->id);

        $job = $this->intakeAndReceive($receiving, $type, 'Juan Requestor', 'facility@example.com');
        $job->update(['company_name' => 'Old Facility']);
        $job->analyses()->update(['assigned_to' => $analyst->id]);

        $siblingOpen = JobOrder::query()->create([
            'reference_no' => 'JO-OPEN-FAC',
            'customer_name' => 'Juan Requestor',
            'customer_email' => 'facility@example.com',
            'customer_contact' => '09170000000',
            'company_name' => 'Old Facility',
            'status' => JobOrderStatus::InAnalysis,
        ]);

        $releasedSibling = JobOrder::query()->create([
            'reference_no' => 'JO-REL-FAC',
            'customer_name' => 'Juan Requestor',
            'customer_email' => 'facility@example.com',
            'customer_contact' => '09170000000',
            'company_name' => 'Old Facility',
            'status' => JobOrderStatus::ReadyForPickup,
        ]);

        $this->actingAs($analyst)
            ->withHeader('referer', 'http://127.0.0.1:8000/analyst?job='.$job->id)
            ->patch("/analyst/job-orders/{$job->id}/client-facility", [
                'company_name' => 'New Facility Labs',
            ])
            ->assertRedirect('/analyst?job='.$job->id)
            ->assertSessionDoesntHaveErrors();

        $job->refresh();
        $siblingOpen->refresh();
        $releasedSibling->refresh();

        $this->assertSame('New Facility Labs', $job->company_name);
        $this->assertSame('Juan Requestor', $job->customer_name);
        $this->assertSame('New Facility Labs', $job->clientDisplayName());
        $this->assertSame('New Facility Labs', $siblingOpen->company_name);
        $this->assertSame('Old Facility', $releasedSibling->company_name);

        $customer = Customer::query()->where('customer_email', 'facility@example.com')->firstOrFail();
        $this->assertSame('New Facility Labs', $customer->company_name);
        $this->assertSame('Juan Requestor', $customer->customer_name);

        $bag = app(FieldValueResolver::class)->jobOrderBag($job, true);
        $this->assertSame('New Facility Labs', $bag['results.customer']);
        $this->assertSame('New Facility Labs', $bag['job_orders.client_display_name']);
        $this->assertSame('Juan Requestor', $bag['job_orders.customer_name']);

        $this->actingAs($other)
            ->patch("/analyst/job-orders/{$job->id}/client-facility", [
                'company_name' => 'Should Not Save',
            ])
            ->assertForbidden();

        $this->assertSame('New Facility Labs', $job->fresh()->company_name);

        $sample = $job->samples()->firstOrFail();
        $sample->update(['released_at' => now()]);

        $this->actingAs($analyst)
            ->patch("/analyst/job-orders/{$job->id}/client-facility", [
                'company_name' => 'After Release',
            ])
            ->assertStatus(422);

        $this->assertSame('New Facility Labs', $job->fresh()->company_name);
    }

    private function intakeAndReceive(
        User $receiving,
        AnalysisType $type,
        string $name,
        string $email,
    ): JobOrder {
        $this->post('/intake/job-orders', [
            'customer_name' => $name,
            'customer_email' => $email,
            'customer_contact' => '09170000000',
            'company_name' => 'Old Facility',
            'classification' => 'Others: Proximate Analysis',
            'samples' => [
                [
                    'description' => 'Leaves',
                    'matrix' => 'Solid',
                    'classification' => 'Others: Proximate Analysis',
                ],
            ],
            'analysis_type_ids' => [$type->id],
        ])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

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

        return $job->fresh(['analyses', 'samples']) ?? $job;
    }
}
