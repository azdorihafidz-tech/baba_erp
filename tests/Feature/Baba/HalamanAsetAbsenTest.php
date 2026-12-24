<?php

namespace Tests\Feature\Baba;

use App\Models\AbsenDevice;
use App\Models\Asset;
use App\Models\AssetCategory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Tahap25\Concerns\CreatesTahap25Users;
use Tests\TestCase;

/** Halaman yang dulu error 500 begitu ada datanya (ditemukan saat mengisi data demo, 24 Des 2026). */
class HalamanAsetAbsenTest extends TestCase
{
    use DatabaseTransactions;
    use CreatesTahap25Users;

    public function test_rincian_aset_dengan_perawatan_dan_pelepasan_terbuka(): void
    {
        $this->actingAs($this->buatUser('owner'));
        $c = $this->cabangPertama();
        $this->post(route('aset.store'), ['kode_aset' => 'UJI-' . uniqid(), 'nama_aset' => 'Aset Uji', 'kategori_aset_id' => AssetCategory::value('id'), 'lokasi_id' => $c->id, 'tanggal_perolehan' => '2026-01-01',
            'harga_perolehan' => 1200000, 'nilai_residu' => 0, 'umur_ekonomis_bulan' => 12, 'metode_penyusutan' => 'garis_lurus', 'kondisi' => 'baik'])->assertSessionHasNoErrors();
        $a = Asset::latest('id')->firstOrFail();
        foreach (['perawatan_rutin', 'overhaul'] as $jenis) {
            $this->post("/aset/{$a->id}/maintenance", ['tanggal_maintenance' => '2026-02-01', 'jenis' => $jenis, 'deskripsi' => 'Uji', 'biaya' => 1000])->assertSessionHasNoErrors();
        }
        $this->post("/aset/{$a->id}/disposal", ['tanggal_disposal' => '2026-03-01', 'tipe' => 'dihibahkan'])->assertSessionHasNoErrors();
        $this->get(route('aset.show', $a))->assertOk()->assertSee('Perawatan Rutin')->assertSee('Overhaul')->assertSee('Dihibahkan');
    }

    public function test_daftar_perangkat_absen_terbuka_dan_bisa_dinonaktifkan(): void
    {
        $this->actingAs($this->buatUser('owner'));
        $c = $this->cabangPertama();
        $this->withSession(['active_cabang_id' => $c->id])->post('/absen-device', ['cabang_id' => $c->id, 'device_name' => 'Tablet Uji'])->assertSessionHasNoErrors();
        $d = AbsenDevice::latest('id')->firstOrFail();
        $url = route('absen-device.toggle-aktif', $d);
        $this->withSession(['active_cabang_id' => $c->id])->get('/absen-device')->assertOk()->assertSee('Tablet Uji')->assertSee($url, false);
        $this->patch($url)->assertSessionHasNoErrors();
        $this->assertFalse((bool) $d->fresh()->is_active);
    }

    /** Alamat lama yang memulihkan SEMUA data terhapus sekaligus (tanpa menyesuaikan saldo kas) sudah dihapus. */
    public function test_alamat_pemulihan_massal_tidak_ada_lagi(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.cleanup-orphan-cascade'));
        $this->actingAs($this->buatUser('owner'))->get('/admin/cleanup-orphan-cascade')->assertNotFound();
    }
}
