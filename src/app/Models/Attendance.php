<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Attendance extends Model
{
    use BelongsToTenant;

    protected $table = 'attendance';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d', 'check_in' => 'datetime', 'check_out' => 'datetime'];
    }
}
