<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BranchOfficeAccess extends Model
{
    use HasFactory;

    protected $fillable = ['branch_label', 'office_id'];

    public function office()
    {
        return $this->belongsTo(Office::class);
    }
}
