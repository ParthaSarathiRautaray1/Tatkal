<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Train extends Model
{
    public $timestamps = false;
    protected $fillable = ['train_no', 'name'];
}
