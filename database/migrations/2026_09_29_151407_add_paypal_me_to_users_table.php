<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A lead's PayPal.Me name, so people can pay their share by PayPal with
     * one click.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('paypal_me', 32)->nullable()->after('bic');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('paypal_me');
        });
    }
};
