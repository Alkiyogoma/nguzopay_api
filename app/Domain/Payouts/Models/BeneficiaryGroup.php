<?php

namespace App\Domain\Payouts\Models;

use App\Domain\Business\Models\Business;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A set of beneficiaries paid together, e.g. "Teachers" or "Suppliers" (D-050). */
class BeneficiaryGroup extends Model
{
    use HasUlids;

    protected $fillable = ['name', 'description'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function beneficiaries(): HasMany
    {
        return $this->hasMany(Beneficiary::class, 'group_id');
    }
}
