<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SpeedDailySummary extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sampled_on' => 'date:Y-m-d',
            'samples_count' => 'integer',
            'sampled_sites' => 'integer',
            'down_bytes' => 'integer',
            'up_bytes' => 'integer',
            'matched_clients' => 'integer',
            'unmatched_clients' => 'integer',
            'avg_down_mbps' => 'float',
            'avg_up_mbps' => 'float',
            'peak_down_mbps' => 'float',
        ];
    }
}
