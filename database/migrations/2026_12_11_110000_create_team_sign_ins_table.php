<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sign-ins of accounts with a role beyond member (R1-38, docs/DATA_MODEL.md): member id, time, keyed hash of the network. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_sign_ins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $table->string('network_hash', 64);
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_sign_ins');
    }
};
