<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PinResetRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'request_id', 'created_at_source', 'employee_id', 'employee_name',
        'department', 'email', 'reason', 'status', 'admin_note', 'reviewed_at',
        'reviewed_by', 'attachment_name', 'attachment_url', 'attachment_file_id',
        'notification_status',
    ];

    protected function casts(): array
    {
        return [
            'created_at_source' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }
}
