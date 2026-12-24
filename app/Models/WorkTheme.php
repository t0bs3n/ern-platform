<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One theme of a work (R9-03). For reading only: App\Atlas\Work writes the rows, which have no id of their own. */
class WorkTheme extends Model
{
    protected $table = 'work_themes';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];
}
