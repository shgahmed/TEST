<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HOST-OWNED organization hierarchy (company > property > building > floor > unit).
 * The IAM package never reads this table directly; it goes through
 * App\Iam\LocationScopeResolver (EstateOS\IAM\Contracts\ScopeResolver).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->foreignId('parent_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->string('type', 20); // company|property|building|floor|unit
            $table->string('name');
            $table->string('path', 500)->default(''); // materialized path of ancestor ids: "/1/4/"
            $table->timestamps();
            $table->index(['organization_id', 'parent_id']);
            $table->index(['organization_id', 'type']);
            $table->index('path');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('locations');
    }
};
