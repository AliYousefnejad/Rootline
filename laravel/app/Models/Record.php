<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Base of all Rootline tables: exact UTC times, and no created/updated bookkeeping. */
abstract class Record extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';
}
