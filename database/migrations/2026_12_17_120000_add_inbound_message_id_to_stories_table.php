<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identificativo del messaggio email che ha aperto il ticket (oc:9187, R7).
 *
 * Serve ad agganciare le risposte via email al ticket esistente invece di aprirne uno nuovo:
 * una risposta porta nei propri header l'identificativo del messaggio a cui risponde.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->string('inbound_message_id')->nullable()->unique()->after('customer_request');
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->dropUnique(['inbound_message_id']);
            $table->dropColumn('inbound_message_id');
        });
    }
};
