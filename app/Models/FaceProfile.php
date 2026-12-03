<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FaceProfile extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'embedding',
        'reference_photo_path',
        'model_version',
        'consent_at',
        'enrolled_at',
        'last_verified_at',
        'last_match_score',
        'verification_count',
    ];

    protected $hidden = [
        'embedding',
        'reference_photo_path',
    ];

    protected function casts(): array
    {
        return [
            // APP_KEY protects the biometric template at rest.
            'embedding' => 'encrypted:array',
            'consent_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'last_match_score' => 'float',
            'verification_count' => 'integer',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
