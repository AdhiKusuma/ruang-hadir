<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WorkSchedule extends Model
{
    use HasFactory;

    protected $fillable = ['weekday', 'label', 'clock_in', 'clock_out', 'active'];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'active' => 'boolean'];
    }
}
