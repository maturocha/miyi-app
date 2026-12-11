<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabla de gastos (módulo de gastos v1). Los datos existentes de
 * deliveries.expenses_amount se copian con la migración de datos
 * 2026_12_11_100001 (no se borra nada de deliveries).
 */
class CreateExpensesTable extends Migration
{
    public function up()
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->date('date');
            $table->decimal('amount', 12, 2);
            $table->string('category', 50);
            $table->string('payment_method', 50);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('delivery_id')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->timestamps();

            // Borrar un reparto borra sus gastos: mismo efecto que antes, cuando el
            // gasto vivía en deliveries.expenses_amount y se iba con la fila.
            $table->foreign('delivery_id')->references('id')->on('deliveries')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('set null');

            $table->index('date', 'expenses_date_idx');
            $table->index(['delivery_id', 'date'], 'expenses_delivery_date_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('expenses');
    }
}
