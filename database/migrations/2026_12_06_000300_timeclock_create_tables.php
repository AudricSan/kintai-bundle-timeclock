<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables du bundle « pointage », dans la base de chaque organisation où il est activé :
 *  - timeclock_pointages : une entrée (et sa sortie) d'un employé dans un magasin. Instants en UTC, `date_locale` = jour
 *    du début dans le fuseau du magasin. `ouvert_pour` vaut `user_id` tant que le pointage est ouvert et reste nul
 *    ensuite : son index unique garantit en base un seul pointage ouvert par employé (plusieurs NULL sont permis).
 *    `shift_id` : shift planifié couvert à l'entrée, s'il y en a un. Suppression douce ;
 *  - timeclock_corrections : journal des corrections et suppressions par un gérant (anciennes et nouvelles valeurs, motif).
 * Pas de clés étrangères : `users`, `stores` et `shifts` appartiennent au noyau.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timeclock_pointages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->dateTime('debut_utc');
            $table->dateTime('fin_utc')->nullable();
            $table->date('date_locale');
            $table->unsignedBigInteger('ouvert_pour')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('ouvert_pour');
            $table->index(['store_id', 'debut_utc']);
            $table->index(['user_id', 'debut_utc']);
        });

        Schema::create('timeclock_corrections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pointage_id');
            $table->unsignedBigInteger('acteur_id');
            $table->string('action', 20);
            $table->dateTime('ancien_debut_utc');
            $table->dateTime('ancien_fin_utc')->nullable();
            $table->dateTime('nouveau_debut_utc')->nullable();
            $table->dateTime('nouveau_fin_utc')->nullable();
            $table->string('motif', 255);
            $table->dateTime('cree_le');

            $table->index('pointage_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timeclock_corrections');
        Schema::dropIfExists('timeclock_pointages');
    }
};
