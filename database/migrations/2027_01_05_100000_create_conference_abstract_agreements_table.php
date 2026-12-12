<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R4-09, decided by Tobi on 12 December 2026: a history of the presenters' agreement. One row for each change
     * (ticked with source and date, or unticked). Kept as long as the abstract: deleted with it. The only personal
     * data is the id of the team member who made the change; it is emptied when that membership ends.
     */
    public function up(): void
    {
        Schema::create('conference_abstract_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_abstract_id')->constrained()->cascadeOnDelete();
            $table->boolean('agreed');
            $table->string('source', 12)->nullable();
            $table->date('agreed_on')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['conference_abstract_id', 'id'], 'cab_agreements_abstract_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conference_abstract_agreements');
    }
};
