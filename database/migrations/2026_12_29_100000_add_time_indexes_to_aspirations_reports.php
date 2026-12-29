<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks untuk saringan rentang waktu dashboard.
 *
 * Dashboard eksekutif dan ringkasan dashboard staf menyaring laporan menurut
 * `received_at` (diterima dalam periode) dan `verified_at` (selesai dalam
 * periode). Tanpa indeks keduanya memindai seluruh tabel setiap kali halaman
 * dibuka. Hanya menambah indeks, tidak mengubah data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nawasara_aspirations_reports', function (Blueprint $table) {
            $table->index('received_at');
            $table->index('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('nawasara_aspirations_reports', function (Blueprint $table) {
            $table->dropIndex(['received_at']);
            $table->dropIndex(['verified_at']);
        });
    }
};
