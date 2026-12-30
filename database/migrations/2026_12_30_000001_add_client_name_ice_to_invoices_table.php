<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permet la création de factures pour des clients non enregistrés (saisie manuelle).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // Client_id becomes nullable (manual entry = no client_id)
            $table->unsignedBigInteger('client_id')->nullable()->change();
            $table->string('client_name')->nullable()->after('client_id');
            $table->string('client_ice')->nullable()->after('client_name');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['client_name', 'client_ice']);
        });
    }
};
