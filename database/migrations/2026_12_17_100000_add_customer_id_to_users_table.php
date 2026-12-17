<?php

use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Appartenenza di un utente a un cliente (oc:9187, R1).
 *
 * `customers.associated_user_id` resta il referente principale del cliente e non cambia
 * significato: questa colonna dice invece a quale cliente appartiene una persona, e un cliente
 * può averne più d'una.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('customer_id')
                ->nullable()
                ->after('email')
                ->constrained('customers')
                ->nullOnDelete();
        });

        // Il referente principale di ogni cliente diventa anche un suo membro: così
        // l'invariante «il referente è un membro» vale già al primo deploy.
        DB::table('customers')
            ->whereNotNull('associated_user_id')
            ->orderBy('id')
            ->each(function ($customer) {
                DB::table('users')
                    ->where('id', $customer->associated_user_id)
                    ->whereNull('customer_id')
                    ->update(['customer_id' => $customer->id]);
            });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
        });
    }
};
