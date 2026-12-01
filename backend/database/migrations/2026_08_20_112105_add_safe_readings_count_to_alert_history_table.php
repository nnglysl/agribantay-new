<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $column = collect(Schema::getColumns('alert_history'))
            ->firstWhere('name', 'safe_readings_count');

        // August 17 owns this writable counter. Accept compatible integer widths
        // without changing existing types, defaults, nullability, or values.
        if (! $column
            || ! preg_match('/\A(?:tinyint|smallint|mediumint|int|bigint)(?:\([0-9]+\))? unsigned\z/i', $column['type'])
            || $column['nullable'] !== false
            || (string) $column['default'] !== '0'
            || $column['auto_increment']
            || $column['generation'] !== null) {
            throw new RuntimeException('The August 17 safe_readings_count column must exist as a non-null, writable unsigned integer with default 0. Review the schema before continuing.');
        }
    }

    public function down(): void
    {
        // Validation created nothing; the August 17 column and its data stay intact.
    }
};
