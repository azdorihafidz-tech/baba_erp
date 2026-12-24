<?php

namespace Tests\Feature\Baba;

use App\Models\Cabang;
use App\Models\KategoriTransaksi;
use App\Services\KasBawaanService;
use App\Services\LabaRugiFormalService;
use App\Services\TransferAntarKasService;
use Carbon\Carbon;
use Database\Seeders\KategoriCoaBackfillSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Tahap25\Concerns\CreatesTahap25Users;
use Tests\TestCase;

/** Uang yang hanya pindah kas (Transfer Antar Kas, Setoran Kasir) bukan pendapatan maupun beban di Laba Rugi Formal. */
class MutasiKasLabaRugiTest extends TestCase
{
    use DatabaseTransactions;
    use CreatesTahap25Users;

    public function test_transfer_antar_kas_tidak_masuk_laba_rugi(): void
    {
        $kode = ['MUTASI-IN', 'MUTASI-OUT', 'SETORKSR-IN', 'SETORKSR-OUT'];
        foreach ($kode as $k) { // keadaan lama: terlanjur dipetakan ke pendapatan/beban lain
            KategoriTransaksi::where('kode', $k)->update(['kode_akun_coa' => str_ends_with($k, 'IN') ? '4-1199' : '6-1999']);
        }
        app(KategoriCoaBackfillSeeder::class)->run();
        app(KategoriCoaBackfillSeeder::class)->run(); // aman diulang
        $this->assertSame(0, KategoriTransaksi::whereIn('kode', $kode)->whereNotNull('kode_akun_coa')->count());
        $this->assertSame('4-1199', KategoriTransaksi::where('kode', 'LNY-IN')->value('kode_akun_coa'));

        $u = $this->buatUser('owner');
        $this->actingAs($u);
        $c = Cabang::create(['nama_cabang' => 'Cabang MK ' . uniqid(), 'kode_cabang' => 'MK' . rand(10000, 99999), 'tipe' => 'cabang', 'is_active' => true]);
        $kas = app(KasBawaanService::class)->pastikan($c);
        $kas['tunai']->update(['saldo_sekarang' => 500000]);
        app(TransferAntarKasService::class)->buatTransfer(kasAsalId: $kas['tunai']->id, kasTujuanId: $kas['transfer']->id, jumlah: 200000, tanggal: today()->toDateString(), keterangan: 'uji', userId: $u->id);
        $h = app(LabaRugiFormalService::class)->hitungLabaRugi(Carbon::today(), Carbon::today(), $c->id);
        $this->assertEquals(0, $h['laba_kotor']);
        $this->assertEquals(0, $h['laba_bersih_setelah_pajak']);
        $this->assertEquals(200000, (float) $kas['transfer']->fresh()->saldo_sekarang);
    }
}
