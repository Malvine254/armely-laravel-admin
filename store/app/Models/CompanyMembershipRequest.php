<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyMembershipRequest extends Model
{
    protected $fillable = ['user_id', 'company_name'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
