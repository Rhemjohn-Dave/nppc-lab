<?php

namespace App\Models;

use App\Enums\JobOrderStatus;
use App\Enums\PaymentMode;
use App\Enums\PaymentTerms;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $reference_no
 * @property string $customer_name
 * @property string|null $customer_email
 * @property string|null $customer_contact
 * @property string|null $customer_address
 * @property string|null $company_name
 * @property string|null $ownership_type
 * @property string|null $classification
 * @property Carbon|null $sampling_date
 * @property string|null $sampling_time
 * @property string|null $sample_collected_by
 * @property string|null $field_data
 * @property string|null $sample_storage_temp
 * @property string|null $wastewater_source
 * @property string|null $sampling_point
 * @property string|null $sampling_site
 * @property string|null $specimen
 * @property string|null $payment_mode
 * @property string|null $payment_terms
 * @property string|null $other_tests
 * @property JobOrderStatus $status
 * @property string $total_cost
 * @property string $discount_amount
 * @property string $discount_percent
 * @property int|null $received_by
 * @property Carbon|null $received_at
 * @property int|null $jo_approved_by
 * @property Carbon|null $jo_approved_at
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $review_notes
 * @property array{by_form?: array<string, list<array{name: string, prc_id: string|null}>>}|list<array{name: string, prc_id: string|null}>|null $result_signatories
 * @property array{by_sheet?: array<string, array{temperature_c?: string|null, humidity_pct?: string|null, test_report_no?: string|null, lab_conditions?: string|null, references?: string|null, notes?: string|null}>, temperature_c?: string|null, humidity_pct?: string|null, test_report_no?: string|null, lab_conditions?: string|null, references?: string|null, notes?: string|null}|null $result_footer
 * @property string|null $attachment_path
 * @property string|null $attachment_original_name
 * @property bool $is_bulk_draft
 * @property bool $is_receiving_bulk
 * @property bool $is_laboratory_services
 * @property bool $see_attached_file
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Sample> $samples
 * @property-read Collection<int, JobOrderAnalysis> $analyses
 * @property-read User|null $receiver
 * @property-read User|null $joApprover
 * @property-read User|null $reviewer
 */
class JobOrder extends Model
{
    public const PICKUP_CHARGE_AMOUNT = 500.00;

    protected $fillable = [
        'reference_no',
        'customer_name',
        'customer_email',
        'customer_contact',
        'customer_address',
        'company_name',
        'ownership_type',
        'classification',
        'sampling_date',
        'sampling_time',
        'sample_collected_by',
        'field_data',
        'sample_storage_temp',
        'wastewater_source',
        'sampling_point',
        'sampling_site',
        'specimen',
        'payment_mode',
        'payment_terms',
        'other_tests',
        'attachment_path',
        'attachment_original_name',
        'is_bulk_draft',
        'is_receiving_bulk',
        'is_laboratory_services',
        'see_attached_file',
        'status',
        'total_cost',
        'discount_amount',
        'discount_percent',
        'pickup_charge',
        'received_by',
        'received_at',
        'jo_approved_by',
        'jo_approved_at',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
        'result_signatories',
        'result_footer',
    ];

    protected function casts(): array
    {
        return [
            'status' => JobOrderStatus::class,
            'payment_mode' => PaymentMode::class,
            'payment_terms' => PaymentTerms::class,
            'total_cost' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'pickup_charge' => 'decimal:2',
            'sampling_date' => 'date',
            'received_at' => 'datetime',
            'jo_approved_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'result_signatories' => 'array',
            'result_footer' => 'array',
            'is_bulk_draft' => 'boolean',
            'is_receiving_bulk' => 'boolean',
            'is_laboratory_services' => 'boolean',
            'see_attached_file' => 'boolean',
        ];
    }

    /** @return HasMany<Sample, $this> */
    public function samples(): HasMany
    {
        return $this->hasMany(Sample::class)->orderBy('sort_order');
    }

    /** @return HasMany<JobOrderAnalysis, $this> */
    public function analyses(): HasMany
    {
        return $this->hasMany(JobOrderAnalysis::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return BelongsTo<User, $this> */
    public function joApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'jo_approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return BelongsToMany<AnalysisPackage, $this> */
    public function packages(): BelongsToMany
    {
        return $this->belongsToMany(AnalysisPackage::class, 'job_order_packages')
            ->using(JobOrderPackage::class)
            ->withPivot(['id', 'sample_id', 'selected_type_ids', 'waived_type_ids', 'discount_percent'])
            ->withTimestamps();
    }

    /** @return HasMany<\App\Models\JobOrderPackage, $this> */
    public function packageLinks(): HasMany
    {
        return $this->hasMany(JobOrderPackage::class);
    }

    /**
     * Package member analysis types the customer unchecked (print as "-").
     *
     * @return list<int>
     */
    public function waivedTypeIds(): array
    {
        $this->loadMissing('packages');

        $ids = [];
        foreach ($this->packages as $package) {
            $raw = $package->pivot->waived_type_ids ?? null;
            if (! is_array($raw)) {
                continue;
            }
            foreach ($raw as $id) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    public function recalculateTotal(): void
    {
        $analyses = $this->analyses()->get(['quantity', 'unit_price', 'discount_percent', 'total_cost']);
        $lineGross = 0.0;
        $lineNet = 0.0;
        foreach ($analyses as $line) {
            $gross = max(1, (int) $line->quantity) * (float) $line->unit_price;
            $lineGross += $gross;
            $lineNet += (float) $line->total_cost;
        }
        $lineDiscount = round(max(0, $lineGross - $lineNet), 2);
        $pickupCharge = max(0, (float) $this->pickup_charge);
        $subtotal = round($lineNet + $pickupCharge, 2);
        $percent = max(0, min(100, (float) $this->discount_percent));
        $joDiscount = round($subtotal * ($percent / 100), 2);

        $this->update([
            'discount_amount' => round($lineDiscount + $joDiscount, 2),
            'total_cost' => max(0, round($subtotal - $joDiscount, 2)),
        ]);
    }

    /**
     * Company / organization when present; otherwise the requestor (Full Name).
     * Used on JO header Customer Name and Result Customer — not Conforme.
     */
    public function clientDisplayName(): string
    {
        $company = trim((string) ($this->company_name ?? ''));

        return $company !== '' ? $company : (string) $this->customer_name;
    }
}
