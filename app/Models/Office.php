<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Office extends Model
{
    use HasFactory;

    protected $fillable = [
        'office_code', 'branch_code', 'branch_name', 'office_type', 'office_name', 'address',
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

    /**
     * Return the compact office label used in the UI without changing the
     * canonical value stored in the database.
     *
     * Older imports used "Kantor Cabang ...", while the current master data
     * uses "Kc. ...". Both are intentionally accepted here so all screens
     * render the same label without affecting matching, filtering, or joins.
     */
    public static function displayName(?string $name): string
    {
        $name = trim((string) $name);

        if ($name === '') {
            return '';
        }

        $name = preg_replace('/^kantor\s+cabang\b\s*/iu', 'KC. ', $name) ?: $name;
        $name = preg_replace('/^kc\.\s*/iu', 'KC. ', $name) ?: $name;

        return trim($name);
    }

    public function getDisplayNameAttribute(): string
    {
        return self::displayName($this->office_name);
    }

    public function branchAccesses()
    {
        return $this->hasMany(BranchOfficeAccess::class);
    }

    public function employees()
    {
        return $this->belongsToMany(User::class, 'employee_office_accesses');
    }
}
