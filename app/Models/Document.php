<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    use HasFactory;

    protected $fillable = [
        'title', 'original_name', 'file_path', 'mime_type', 'file_size', 'office_id', 'uploaded_by',
    ];

    public function office()
    {
        return $this->belongsTo(Office::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
