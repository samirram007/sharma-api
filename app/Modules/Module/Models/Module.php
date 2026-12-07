<?php

namespace Modules\Module\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Module extends Model
{
    use HasFactory;

    // The scaffold migration created `modules`, which was later replaced by the
    // `app_modules` table the AppModule module owns — the old table no longer
    // exists, so this endpoint reads the real one.
    protected $table = 'app_modules';

    protected $fillable = [
        'name',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
