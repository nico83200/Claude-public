<?php

use Illuminate\Database\Migrations\Migration;

/**
 * 2.56.1 : particules avec une majuscule (« Charles De Gaulle ») : les noms déjà enregistrés sont réécrits
 * comme en 2.55, avec la nouvelle règle (espaces personnels nommés comme leur propriétaire compris).
 */
return new class extends Migration
{
    public function up(): void
    {
        (require __DIR__.'/2026_01_01_007000_normalize_person_names.php')->up();
    }

    public function down(): void
    {
        // Pas de retour : l'écriture d'origine n'est pas conservée.
    }
};
