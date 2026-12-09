<?php

namespace App\Models;

use App\Enums\JobOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $customer_name
 * @property string|null $customer_email
 * @property string|null $customer_contact
 * @property string|null $customer_address
 * @property string|null $company_name
 * @property string|null $ownership_type
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Customer extends Model
{
    protected $fillable = [
        'customer_name',
        'customer_email',
        'customer_contact',
        'customer_address',
        'company_name',
        'ownership_type',
    ];

    /**
     * @param  array{
     *     customer_name?: mixed,
     *     customer_email?: mixed,
     *     customer_contact?: mixed,
     *     customer_address?: mixed,
     *     company_name?: mixed,
     *     ownership_type?: mixed
     * }  $data
     */
    public static function rememberFromIntake(array $data): self
    {
        $email = filled($data['customer_email'] ?? null) ? trim((string) $data['customer_email']) : null;
        $contact = filled($data['customer_contact'] ?? null) ? trim((string) $data['customer_contact']) : null;

        $existing = null;
        if ($email) {
            $existing = self::query()->where('customer_email', $email)->latest('id')->first();
        }
        if (! $existing && $contact) {
            $existing = self::query()->where('customer_contact', $contact)->latest('id')->first();
        }

        $payload = [
            'customer_name' => trim((string) ($data['customer_name'] ?? '')),
            'customer_email' => $email,
            'customer_contact' => $contact,
            'customer_address' => filled($data['customer_address'] ?? null) ? trim((string) $data['customer_address']) : null,
            'company_name' => filled($data['company_name'] ?? null) ? trim((string) $data['company_name']) : null,
            'ownership_type' => filled($data['ownership_type'] ?? null) ? trim((string) $data['ownership_type']) : null,
        ];

        if ($existing) {
            $existing->update($payload);

            return $existing;
        }

        return self::query()->create($payload);
    }

    /**
     * Push directory corrections onto open Job Orders matched by pre-edit identity.
     * Released (`ready_for_pickup`) jobs stay frozen. No match when email and contact are both empty.
     *
     * @param  array{
     *     customer_name?: string|null,
     *     customer_email?: string|null,
     *     customer_contact?: string|null,
     *     customer_address?: string|null,
     *     company_name?: string|null,
     *     ownership_type?: string|null
     * }  $snapshot
     * @param  array{email?: string|null, contact?: string|null}  $identity
     */
    public static function syncSnapshotToOpenJobOrders(array $snapshot, array $identity): int
    {
        $allowed = [
            'customer_name',
            'customer_email',
            'customer_contact',
            'customer_address',
            'company_name',
            'ownership_type',
        ];
        $payload = array_intersect_key($snapshot, array_flip($allowed));
        if ($payload === []) {
            return 0;
        }

        $email = filled($identity['email'] ?? null) ? trim((string) $identity['email']) : null;
        $contact = filled($identity['contact'] ?? null) ? trim((string) $identity['contact']) : null;

        if ($email === null && $contact === null) {
            return 0;
        }

        return JobOrder::query()
            ->where('status', '!=', JobOrderStatus::ReadyForPickup)
            ->when(
                $email !== null,
                fn ($query) => $query->where('customer_email', $email),
                fn ($query) => $query->where('customer_contact', $contact),
            )
            ->update($payload);
    }
}
