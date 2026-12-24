<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One country (of the authors) of a work (R9-03). For reading only: App\Atlas\Work writes the rows, which have no id of their own. */
class WorkCountry extends Model
{
    protected $table = 'work_countries';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];
}
