<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Office extends Model
{
    use HasFactory;

    protected $fillable = [
        'branch_code', 'branch_name', 'office_type', 'office_name',
        'latitude', 'longitude', 'radius_m', 'active',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'radius_m' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function branchAccesses()
    {
        return $this->hasMany(BranchOfficeAccess::class);
    }
}
