<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The count of one package of a receipt (1 KG = 22 PCS); never changed afterwards. */
class RiPackageCount extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];
}
