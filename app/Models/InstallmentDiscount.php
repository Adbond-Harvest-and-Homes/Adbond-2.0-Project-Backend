<?php

namespace app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A payment plan: the discount and/or interest for paying over `duration` months.
 * A duration of 0 means outright (full) payment.
 * project_type_id scopes the plan to a category (Land, Agro, Homes); null means
 * a general plan, used for categories that have no plans of their own.
 */
class InstallmentDiscount extends Model
{
    use HasFactory;

    public const OUTRIGHT = 0;

    protected $fillable = ["project_type_id", "duration", "discount", "interest"];

    public function projectType()
    {
        return $this->belongsTo(ProjectType::class);
    }
}
