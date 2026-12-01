<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('farms')) {
            throw new RuntimeException('An existing farms table requires review; this migration only creates a fresh historical baseline.');
        }

        Schema::create('farms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('farm_name');
            $table->string('owner_name');
            $table->string('mobile_number')->nullable();
            $table->string('barangay');
            $table->string('municipality')->default('San Jose');
            $table->string('province')->default('Batangas');
            $table->text('address')->nullable();
            // Later migrations remove num_birds and replace this original ENUM.
            $table->integer('num_birds')->default(0);
            $table->enum('farm_size', ['Small', 'Semi-Commercial', 'Commercial'])->default('Small');
            $table->enum('status', ['Active', 'Inactive', 'Deactivated'])->default('Active');
            $table->string('farm_type')->nullable();
            $table->decimal('farm_area', 12, 2)->nullable();
            $table->string('farm_area_unit')->default('sqm');
            $table->timestamps();
            // Coordinates belong to the July 8 migration, not this baseline.
        });
    }

    public function down(): void
    {
        // Historical ledger entries cannot prove ownership of an existing table.
        throw new RuntimeException('The farms baseline cannot be rolled back automatically. Use a separately reviewed forward repair or recovery plan.');
    }
};
