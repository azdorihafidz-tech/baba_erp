<?php

namespace Database\Seeders;

use App\Models\Cabang;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Akun masuk untuk peragaan (permintaan user, 24 Des 2026): hanya Owner dan Admin Pusat, kata sandi sama.
 * TIDAK terdaftar di GoLiveSeeder / DatabaseSeeder. Jalankan sesudah DemoLengkapSeeder:
 *   DEMO_PASSWORD=... php artisan db:seed --class=AkunDemoSeeder --force
 *
 * Kata sandi tidak ditulis di kode. Akun karyawan contoh (@demo.babaparfume.local) dinonaktifkan supaya tidak bisa dipakai masuk.
 * Dijalankan ulang = kata sandi kedua akun disetel lagi. Hapus / nonaktifkan keduanya sebelum dipakai sungguhan.
 */
class AkunDemoSeeder extends Seeder
{
    public const AKUN = [
        'owner.demo@babaparfume.id' => ['Owner (Demo)', 'owner'],
        'adminpusat.demo@babaparfume.id' => ['Admin Pusat (Demo)', 'admin_pusat'],
    ];

    public function run(): void
    {
        $sandi = (string) getenv('DEMO_PASSWORD');
        if (strlen($sandi) < 8) {
            $this->command?->error('Isi dulu kata sandinya: DEMO_PASSWORD=... (minimal 8 karakter). Tidak ada yang diubah.');

            return;
        }
        $gudang = Cabang::where('tipe', 'gudang_pusat')->orderBy('id')->firstOrFail();
        foreach (self::AKUN as $email => [$nama, $peran]) {
            $u = User::updateOrCreate(['email' => $email], ['name' => $nama, 'password' => $sandi, 'role' => $peran, 'is_active' => true]);
            $u->forceFill(['email_verified_at' => now()])->save();
            $u->cabangs()->syncWithoutDetaching([$gudang->id => ['is_default' => true]]);
            $this->command?->info("Akun siap: {$email} ({$nama})");
        }
        $n = User::where('email', 'like', '%@demo.babaparfume.local')->where('is_active', true)->update(['is_active' => false]);
        $this->command?->info("Akun karyawan contoh dinonaktifkan: {$n}");
    }
}
