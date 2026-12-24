<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * L'application enregistre check_type = 'entreprise', absent de l'enum d'origine :
 * MySQL (mode non strict) stockait alors une chaîne vide.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE checks MODIFY check_type ENUM('client','personal','entreprise') NOT NULL DEFAULT 'client'");

        // Seules 'client' et 'entreprise' passent la validation : les vides sont des chèques entreprise.
        DB::table('checks')->where('check_type', '')->update(['check_type' => 'entreprise']);
    }

    public function down(): void
    {
        // Pas de retour : retirer la valeur viderait à nouveau le type des chèques entreprise.
    }
};
