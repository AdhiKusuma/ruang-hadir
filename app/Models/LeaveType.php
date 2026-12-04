<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeaveType extends Model
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'annual_days', 'active'];

    protected function casts(): array
    {
        return ['annual_days' => 'integer', 'active' => 'boolean'];
    }
}
