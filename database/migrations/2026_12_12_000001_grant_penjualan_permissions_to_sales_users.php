<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Semua permission di grup Penjualan (sinkron dengan PermissionSeeder)
    private array $slugs = [
        'access_sales_menu',
        'access_sales_pusat',
        'access_sales_invoices',
        'access_sales_delivery_notes',
        'access_sales_receipts',
        'access_vouchers',
        'access_online_sales',
    ];

    public function up(): void
    {
        // Butuh PermissionSeeder sudah jalan; slug yang belum ada dilewati
        $permissionIds = DB::table('permissions')->whereIn('slug', $this->slugs)->pluck('id');
        $salesUserIds = DB::table('users')->where('role', 'sales')->pluck('id');
        $now = now();

        foreach ($salesUserIds as $userId) {
            foreach ($permissionIds as $permissionId) {
                $exists = DB::table('permission_user')
                    ->where('user_id', $userId)
                    ->where('permission_id', $permissionId)
                    ->exists();

                if (!$exists) {
                    DB::table('permission_user')->insert([
                        'user_id' => $userId,
                        'permission_id' => $permissionId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    // Tidak di-rollback: tidak bisa dibedakan mana akses yang sudah ada sebelumnya
    public function down(): void
    {
    }
};
