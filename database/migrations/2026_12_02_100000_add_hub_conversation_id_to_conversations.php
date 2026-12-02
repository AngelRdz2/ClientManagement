<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Id de la conversación en el hub de mensajería (proveedor "hub"): para tomar, devolver al bot o cerrar allá
 * lo que los asesores hacen en la bandeja del CRM.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('hub_conversation_id')->nullable()->after('provider')->index();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['hub_conversation_id']);
            $table->dropColumn('hub_conversation_id');
        });
    }
};
