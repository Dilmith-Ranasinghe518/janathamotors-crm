<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'phone', 'tin', 'email', 'address', 'vehicle_no', 'opening_balance', 'current_due', 'is_active'])]
class Customer extends Model
{
    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'current_due' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * The customer a sale belongs to, from what was typed on the bill, so each person keeps one history.
     * A phone number identifies someone; a name alone does not (two people can share it), so a sale with
     * a different phone gets its own customer.
     */
    public static function forSale(?string $name, ?string $phone, ?string $vehicleNo): ?self
    {
        $phoneKey = self::phoneKey($phone);
        $match = null;

        if ($phoneKey) {
            $match = self::whereNotNull('phone')->where('phone', 'like', '%'.substr($phoneKey, -1).'%')->orderBy('id')->get()
                ->filter(fn ($c) => self::phoneKey($c->phone) === $phoneKey)
                // A family or garage can share a phone: prefer the same name.
                ->sortByDesc(fn ($c) => $name && mb_strtolower($c->name) === mb_strtolower($name))
                ->first();
        }

        if (! $match && $name) {
            $sameName = self::where('name', $name)->orderBy('id')->get();
            $noPhone = $sameName->first(fn ($c) => ! self::phoneKey($c->phone));
            $match = $phoneKey
                ? $noPhone
                : ($sameName->first(fn ($c) => $vehicleNo && strcasecmp((string) $c->vehicle_no, $vehicleNo) === 0)
                    ?? ($sameName->count() === 1 ? $sameName->first() : $noPhone));
        }

        if (! $match) {
            return $name ? self::create(['name' => $name, 'phone' => $phone, 'vehicle_no' => $vehicleNo, 'is_active' => true]) : null;
        }

        $match->update(array_filter([
            'phone' => $phoneKey && ! self::phoneKey($match->phone) ? $phone : null,
            'vehicle_no' => blank($match->vehicle_no) ? $vehicleNo : null,
        ]));

        return $match;
    }

    /** 077 123 4567, 0771234567 and +94771234567 are the same phone. */
    private static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        // Fillers such as "0" or "-" are not a phone number.
        return strlen($digits) >= 7 ? substr($digits, -9) : null;
    }
}
