<?php

namespace Tests\Feature\Baba;

use App\Models\Cabang;
use App\Models\User;
use Database\Seeders\AkunDemoSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Peragaan ERP: hanya Owner & Admin Pusat yang bisa masuk; akun karyawan contoh dinonaktifkan. */
class AkunDemoTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        putenv('DEMO_PASSWORD');
        parent::tearDown();
    }

    public function test_hanya_owner_dan_admin_pusat_demo_yang_bisa_masuk(): void
    {
        Cabang::where('tipe', 'gudang_pusat')->exists() ?: Cabang::create(['nama_cabang' => 'Gudang uji', 'kode_cabang' => 'GDU' . rand(100, 999), 'tipe' => 'gudang_pusat', 'is_active' => true]);
        $karyawan = User::create(['name' => 'Kasir contoh', 'email' => 'uji.kasir@demo.babaparfume.local', 'password' => 'SandiUji123', 'role' => 'kasir', 'is_active' => true]);
        $lain = User::create(['name' => 'Asli', 'email' => 'asli.uji@contoh.id', 'password' => 'SandiUji123', 'role' => 'kasir', 'is_active' => true]);

        putenv('DEMO_PASSWORD');
        (new AkunDemoSeeder)->run();
        $this->assertSame(0, User::whereIn('email', array_keys(AkunDemoSeeder::AKUN))->count(), 'tanpa kata sandi tidak membuat apa pun');

        putenv('DEMO_PASSWORD=SandiDemo123');
        (new AkunDemoSeeder)->run();
        (new AkunDemoSeeder)->run(); // aman diulang
        $this->assertSame(2, User::whereIn('email', array_keys(AkunDemoSeeder::AKUN))->count());
        $this->assertFalse((bool) $karyawan->fresh()->is_active);
        $this->assertTrue((bool) $lain->fresh()->is_active);

        foreach (array_keys(AkunDemoSeeder::AKUN) as $email) {
            $this->post('/login', ['email' => $email, 'password' => 'SandiDemo123'])->assertSessionHasNoErrors();
            $this->assertSame($email, auth()->user()?->email);
            $this->get('/produksi')->assertOk();
            $this->post('/logout');
        }
        $this->post('/login', ['email' => $karyawan->email, 'password' => 'SandiUji123'])->assertSessionHasErrors('email');
        $this->assertGuest();

        // dinonaktifkan saat masih masuk → permintaan berikutnya langsung keluar
        $this->actingAs($lain)->get('/profile')->assertOk();
        $lain->update(['is_active' => false]);
        $this->get('/profile')->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
