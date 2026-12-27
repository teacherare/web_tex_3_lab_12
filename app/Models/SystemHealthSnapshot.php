<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SystemHealthSnapshot extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['checked_at', 'payload'];

    protected function casts(): array
    {
        return ['checked_at' => 'integer', 'payload' => 'array'];
    }
}
