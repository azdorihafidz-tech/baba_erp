<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AturanSumber;
use App\Models\AturanTagihan;
use App\Models\Cabang;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Karyawan;
use App\Models\Kas;
use App\Models\KategoriTransaksi;
use App\Models\LoyaltyKlaim;
use App\Models\LoyaltyProgram;
use App\Models\MemberAkun;
use App\Models\Order;
use App\Models\ParfumKonsentrasi;
use App\Models\Pelanggan;
use App\Models\PesananOnline;
use App\Models\ProdukOnline;
use App\Models\ProdukOnlineHarga;
use App\Models\PurchaseOrder;
use App\Models\ResepBumbu;
use App\Models\ResepBumbuItem;
use App\Models\ResepProduksi;
use App\Models\Stock;
use App\Models\StockRequest;
use App\Models\StokOpname;
use App\Models\StokOpnameItem;
use App\Models\Supplier;
use App\Models\TokoOnlineRekening;
use App\Models\User;
use App\Services\AplikasiMemberClient;
use App\Services\KasirMemberService;
use App\Services\OpnameMemberService;
use App\Services\PesananOnlineService;
use App\Services\ReturOnlineService;
use Carbon\Carbon;
use Database\Seeders\Concerns\MenjalankanAplikasi;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * DATA DEMO LENGKAP (24 Des 2026, permintaan user) — untuk peragaan & uji, TIDAK terdaftar di GoLiveSeeder / DatabaseSeeder.
 * Jalankan sendiri (database kosong sesudah GoLiveSeeder pun bisa — lihat dasar()): php artisan db:seed --class=DemoLengkapSeeder
 *
 * Satu cerita usaha 13 Nov – 24 Des 2026 yang saling terhubung: pemasok → pembelian → stok gudang → racik & isi botol →
 * transfer ke Toko BABA / kiriman berbayar ke toko mitra → kasir → setoran → opname → gaji → aset → tutup buku,
 * ditambah pesanan online member. Semua lewat formulir / layanan asli aplikasi (stok, kas, jurnal, laporan ikut bergerak).
 *
 * Aman: berhenti bila data demo sudah ada; akun member memakai nama & nomor karangan (id 9000001 ke atas, tidak ada di aplikasi
 * member) dan TIDAK ada yang dikirim ke aplikasi member (lonceng / RO); akun login karyawan memakai kata sandi acak.
 */
class DemoLengkapSeeder extends Seeder
{
    use MenjalankanAplikasi;

    private const PENANDA = 'SUP-DEMO-01';
    private const CATATAN = 'Data contoh (DemoLengkapSeeder)';

    /** @var array<int, array{0:string,1:int,2:\Closure}> */
    private array $acara = [];
    /** @var array<string, User> */
    private array $u = [];
    /** @var array<string, Karyawan> */
    private array $k = [];
    /** @var array<string, int> */
    private array $id = [];
    private Cabang $gudang;
    private Cabang $medan;
    private Cabang $binjai;
    private User $owner;

    public function run(): void
    {
        if (DB::table('suppliers')->where('kode_supplier', self::PENANDA)->exists()) {
            $this->command?->warn('Data demo sudah ada — dilewati.');

            return;
        }
        $this->gudang = Cabang::where('tipe', 'gudang_pusat')->orderBy('id')->firstOrFail();
        $this->owner = User::where('role', 'owner')->orderBy('id')->firstOrFail();

        $this->siapkanAplikasi();
        // Tidak ada yang keluar ke aplikasi member selama pengisian data demo
        app()->instance(AplikasiMemberClient::class, new class extends AplikasiMemberClient {
            public function siap(): bool
            {
                return true;
            }

            public function kirim(string $method, string $path, array $query = [], ?array $data = null): \Illuminate\Http\Client\Response
            {
                throw new \RuntimeException('Data demo: tidak menghubungi aplikasi member.');
            }

            public function notifikasi(int $memberId, string $judul, ?string $isi, ?string $url): void
            {
            }

            public function catatRo(int $memberId, int $qty, string $tanggal, string $ref, bool $perluApprove, string $keterangan): int
            {
                return 0;
            }
        });
        mt_srand(2412);

        // satu transaksi: gagal di tengah = tidak ada data setengah jadi (dan jauh lebih cepat)
        try {
            DB::transaction(function () {
                $this->dasar();
                $this->medan = Cabang::where('jenis_toko', 'baba')->orderBy('id')->firstOrFail();
                $this->binjai = Cabang::where('jenis_toko', 'kemitraan')->orderBy('id')->firstOrFail();

                $this->rencanaMaster();
                $this->rencanaPembelian();
                $this->rencanaProduksi();
                $this->rencanaDistribusi();
                $this->rencanaKasir();
                $this->rencanaKeuangan();
                $this->rencanaSdm();
                $this->rencanaAset();
                $this->rencanaOpname();
                $this->rencanaOnline();
                $this->rencanaLoyalty();
                $this->rencanaTutupBuku();
                usort($this->acara, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

                foreach ($this->acara as [$waktu, , $jalankan]) {
                    [$tgl, $jam] = explode(' ', $waktu);
                    $this->pada($tgl, $jam);
                    try {
                        DB::transaction($jalankan);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException("[{$waktu}] " . $e->getMessage(), 0, $e);
                    }
                }
                $this->rapikanNomor();
                $this->modalAwal();
            });
        } finally {
            Carbon::setTestNow();
            \Carbon\CarbonImmutable::setTestNow();
        }
        $this->command?->info('Data demo lengkap selesai dibuat (' . count($this->acara) . ' kejadian).');
    }

    // ───────────────────────────── alat bantu ─────────────────────────────

    private function acara(string $waktu, \Closure $f): void
    {
        $this->acara[] = [$waktu, count($this->acara), $f];
    }

    private function f(string $uri, array $data = [], ?Cabang $c = null, ?User $oleh = null, array $file = [], string $method = 'POST', bool $json = false): \Symfony\Component\HttpFoundation\Response
    {
        return $this->kirimForm($oleh ?? $this->owner, $uri, $data, ($c ?? $this->gudang)->id, $method, $file, $json);
    }

    private function barang(string $nama, ?Cabang $c = null, ?string $tipe = null): Item
    {
        return Item::where('cabang_id', ($c ?? $this->gudang)->id)->where('nama_item', $nama)
            ->when($tipe, fn ($q) => $q->where('tipe', $tipe), fn ($q) => $q->where('tipe', '!=', 'produk_jual'))->firstOrFail();
    }

    private function stok(Item $i): float
    {
        return (float) Stock::where('item_id', $i->id)->where('lokasi_id', $i->cabang_id)->value('qty');
    }

    private function kas(Cabang $c, string $untuk): Kas
    {
        return Kas::where('cabang_id', $c->id)->where('default_untuk', $untuk)->firstOrFail();
    }

    private function kategori(string $kode): int
    {
        return (int) KategoriTransaksi::where('kode', $kode)->value('id');
    }

    // ───────────────────────────── 0. dasar (database yang masih kosong, mis. hosting) ─────────────────────────────

    /**
     * Isi dasar sebelum cerita dimulai: parfum contoh, dua toko, dua karyawan, saldo kas gudang. Dilewati bila toko contoh sudah ada.
     * Status toko online TIDAK diubah (ContohParfumSeeder membukanya — di hosting itu berarti dibuka untuk member sungguhan).
     */
    private function dasar(): void
    {
        if (Cabang::where('jenis_toko', 'baba')->exists() && Cabang::where('jenis_toko', 'kemitraan')->exists()) {
            return;
        }
        $statusToko = \App\Models\TokoOnlinePengaturan::ambil()->fresh()->status_toko ?? 'tutup';
        $this->pada('2026-11-11', '08:00');
        $this->call(ContohParfumSeeder::class);
        \App\Models\TokoOnlinePengaturan::ambil()->update(['status_toko' => $statusToko]);

        $kas = app(\App\Services\KasBawaanService::class)->pastikan($this->gudang);
        foreach (['transfer' => 10000000, 'tunai' => 2000000] as $untuk => $jumlah) {
            \App\Models\TransaksiKeuangan::create(['cabang_id' => $this->gudang->id, 'kas_id' => $kas[$untuk]->id, 'nomor_transaksi' => 'TRX-CONTOH-SALDO-' . strtoupper($untuk),
                'tanggal_transaksi' => '2026-11-01', 'tipe' => 'pemasukan', 'kategori' => 'saldo_awal', 'keterangan' => "Saldo awal {$kas[$untuk]->nama_kas} (data contoh)",
                'jumlah' => $jumlah, 'created_by' => $this->owner->id]);
            Kas::whereKey($kas[$untuk]->id)->increment('saldo_sekarang', $jumlah); // ditambah, bukan ditimpa: kas bisa sudah berisi transaksi asli
        }

        // Rose Musk EDT sedang diperam; Ocean Breeze & Rose Musk EDP sudah ada sebagian dalam botol
        $id = fn (string $n) => $this->barang($n)->id;
        $this->f('produksi/parfum-baru', [
            'cabang_id' => $this->gudang->id, 'bibit_id' => $id('Bibit Rose Musk'), 'nama_aroma' => 'Rose Musk', 'konsentrasi_id' => ParfumKonsentrasi::where('nama', 'EDT')->value('id'),
            'fixative_id' => $id('Fixative'), 'alkohol_id' => $id('Alkohol 96%'),
            'ukuran' => [['ml' => 30, 'botol_id' => $id('Botol 30 ml')], ['ml' => 50, 'botol_id' => $id('Botol 50 ml')]],
            'kemasan_ids' => [$id('Sprayer'), $id('Label Parfum'), $id('Box Parfum')],
        ]);
        $this->produksi('Cairan Rose Musk EDT', 1000);
        $layanan = app(\App\Services\ProduksiService::class);
        foreach (['Ocean Breeze' => 27, 'Rose Musk' => 28] as $aroma => $botol) {
            $b = $layanan->produksi(['cabang_id' => $this->gudang->id, 'resep_produksi_id' => ResepProduksi::where('item_id', $id("Cairan {$aroma} EDP"))->value('id'),
                'tanggal' => '2026-10-25', 'qty_rencana' => $botol * 50 + 20, 'catatan' => self::CATATAN], $this->owner->id);
            $layanan->selesaiPeram($b, $botol * 50, null, $this->owner->id);
            $this->produksi("{$aroma} EDP 50 ml", $botol, $botol);
        }

        $this->pada('2026-11-12', '09:00');
        foreach ([['Toko BABA Medan (Contoh)', 'TBCMDN', 'baba'], ['Toko Mitra Binjai (Contoh)', 'TMCBNJ', 'kemitraan']] as [$nama, $kode, $jenis]) {
            $this->f('cabang', ['nama_cabang' => $nama, 'kode_cabang' => $kode, 'alamat' => 'Alamat contoh', 'tipe' => 'cabang', 'jenis_toko' => $jenis, 'radius_absen_meter' => 100, 'jam_masuk' => '08:00']);
        }
        $medan = Cabang::where('kode_cabang', 'TBCMDN')->firstOrFail();
        $this->f('shift', ['cabang_id' => $this->gudang->id, 'nama_shift' => 'Pagi (Contoh)', 'jam_masuk' => '08:00', 'jam_keluar' => '16:00', 'toleransi_telat_menit' => 10]);
        foreach ([['Rina Contoh', 'P', 'Admin Gudang', $this->gudang, 2500000, 300000], ['Budi Contoh', 'L', 'Kasir Toko', $medan, 2200000, 250000]] as [$nama, $jk, $jabatan, $c, $gaji, $makan]) {
            $this->f('karyawan', ['cabang_id' => $c->id, 'shift_id' => DB::table('shifts')->where('cabang_id', $c->id)->where('nama_shift', $c->id === $this->gudang->id ? 'Pagi (Contoh)' : 'Shift 1 (Pagi)')->value('id'),
                'nama_lengkap' => $nama, 'jenis_kelamin' => $jk, 'jabatan' => $jabatan, 'tipe_karyawan' => 'tetap', 'tanggal_masuk' => '2026-01-05', 'gaji_pokok' => $gaji,
                'tunjangan_makan' => $makan, 'status' => 'aktif', 'catatan' => self::CATATAN], $c);
        }
    }

    // ───────────────────────────── 1. master ─────────────────────────────

    private function rencanaMaster(): void
    {
        $this->acara('2026-11-13 08:00', function () {
            $this->gudang->update(['kirim_cabang_aktif' => true]);
            foreach ([[$this->gudang, 'Gudang Sore', '12:00', '20:00'], [$this->medan, 'Toko Pagi', '09:00', '17:00'], [$this->medan, 'Toko Sore', '13:00', '21:00'],
                [$this->binjai, 'Toko Binjai', '09:00', '18:00']] as [$c, $nama, $masuk, $keluar]) {
                $this->f('shift', ['cabang_id' => $c->id, 'nama_shift' => $nama, 'jam_masuk' => $masuk, 'jam_keluar' => $keluar, 'toleransi_telat_menit' => 10], $c);
            }
            $shift = DB::table('shifts')->pluck('id', 'nama_shift');
            // kunci => [nama, L/P, jabatan, cabang, shift, gaji, email, peran, atasan, tipe]
            foreach ([
                'andika' => ['Andika Pratama', 'L', 'Kepala Gudang', $this->gudang, 'Pagi (Contoh)', 3300000, 'admin_gudang', null, 'tetap'],
                'lina'   => ['Lina Marlina', 'P', 'Peracik Parfum', $this->gudang, 'Pagi (Contoh)', 2700000, 'operator_produksi', 'andika', 'tetap'],
                'fajar'  => ['Fajar Nugroho', 'L', 'Staf Gudang', $this->gudang, 'Gudang Sore', 2200000, 'helper', 'andika', 'kontrak'],
                'dewi'   => ['Dewi Lestari', 'P', 'Kepala Toko', $this->medan, 'Toko Pagi', 3200000, 'manajer_cabang', null, 'tetap'],
                'rudi'   => ['Rudi Hartono', 'L', 'Kasir', $this->medan, 'Toko Pagi', 2300000, 'kasir', 'dewi', 'tetap'],
                'maya'   => ['Maya Sari', 'P', 'Kasir', $this->medan, 'Toko Sore', 2300000, 'kasir', 'dewi', 'kontrak'],
                'hendra' => ['Hendra Wijaya', 'L', 'Pemilik Toko Mitra', $this->binjai, 'Toko Binjai', 0, 'pemilik_toko', null, 'tetap'],
                'citra'  => ['Citra Ayu', 'P', 'Kasir', $this->binjai, 'Toko Binjai', 2200000, 'kasir', 'hendra', 'kontrak'],
            ] as $kunci => [$nama, $jk, $jabatan, $c, $sh, $gaji, $peran, $atasan, $tipe]) {
                $this->f('karyawan', [
                    'cabang_id' => $c->id, 'shift_id' => $shift[$sh] ?? null, 'nama_lengkap' => $nama, 'jenis_kelamin' => $jk, 'jabatan' => $jabatan,
                    'tipe_karyawan' => $tipe, 'tanggal_masuk' => '2026-10-01', 'gaji_pokok' => $gaji, 'tunjangan_makan' => $gaji ? 300000 : 0, 'tunjangan_transport' => $gaji ? 200000 : 0,
                    'telepon' => '0812-0000-00' . str_pad((string) (count($this->k) + 10), 2, '0', STR_PAD_LEFT), 'alamat' => 'Alamat contoh', 'status' => 'aktif',
                    'atasan_id' => $atasan ? $this->k[$atasan]->id : null, 'catatan' => self::CATATAN,
                    'buat_akun_login' => 1, 'user_email' => $kunci . '@demo.babaparfume.local', 'user_role' => $peran,
                ], $c);
                $this->k[$kunci] = Karyawan::where('nama_lengkap', $nama)->latest('id')->firstOrFail();
                $this->u[$kunci] = User::findOrFail($this->k[$kunci]->user_id);
            }
        });

        $this->acara('2026-11-13 09:00', function () {
            foreach ([
                ['SUP-DEMO-01', 'PT Aroma Bibit Nusantara (Contoh)', 'Bpk. Yusuf', 'Jakarta', '0812-0000-0101'],
                ['SUP-DEMO-02', 'CV Botol Kaca Sejahtera (Contoh)', 'Ibu Wati', 'Tangerang', '0812-0000-0102'],
                ['SUP-DEMO-03', 'UD Kimia Medan Jaya (Contoh)', 'Bpk. Anton', 'Medan', '0812-0000-0103'],
                ['SUP-DEMO-04', 'Percetakan Label Kita (Contoh)', 'Ibu Sri', 'Medan', '0812-0000-0104'],
                ['SUP-DEMO-05', 'Toko ATK & Perlengkapan Makmur (Contoh)', 'Bpk. Tono', 'Medan', '0812-0000-0105'],
            ] as [$kode, $nama, $kontak, $kota, $telp]) {
                $this->f('supplier', ['kode_supplier' => $kode, 'nama_supplier' => $nama, 'kontak_person' => $kontak, 'telepon' => $telp, 'alamat' => 'Alamat contoh', 'kota' => $kota]);
            }
            foreach (['Siti Rahma', 'Bayu Saputra', 'Nadia Putri', 'Eko Prasetyo', 'Wulan Sari', 'Hotel Melati (Contoh)', 'Butik Kirana (Contoh)', 'Agus Salim'] as $i => $nama) {
                $this->f('pelanggan', ['kode_pelanggan' => 'PLG-DEMO-' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'nama_pelanggan' => $nama,
                    'telepon' => '0812-0000-02' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'kota' => $i < 5 ? 'Medan' : 'Binjai', 'alamat' => 'Alamat contoh']);
            }
            foreach ([['2026-12-25', 'Hari Natal', 'nasional', null], ['2027-01-01', 'Tahun Baru 2027', 'nasional', null], ['2026-12-26', 'Toko Medan libur bersama', 'cabang', $this->medan->id]] as [$t, $n, $tipe, $c]) {
                $this->f('hari-libur', ['tanggal' => $t, 'nama' => $n, 'tipe' => $tipe, 'cabang_id' => $c]);
            }
            // bibit aroma baru & perlengkapan toko
            $bhp = ItemCategory::where('kode_kategori', 'BHP')->value('id');
            $this->f('master/bahan-baku', ['kode_item' => 'CTH-AMBER', 'nama_item' => 'Bibit Amber Night', 'item_category_id' => $bhp, 'tipe' => 'bahan_baku', 'satuan' => 'ml',
                'harga_beli_terakhir' => 1700, 'qty_minimum' => 500, 'is_active' => 1, 'cabang_id' => $this->gudang->id, 'jenis' => 'bahan_baku', 'track_stok' => 1, 'deskripsi' => self::CATATAN]);
            foreach ([[$this->gudang, 'PRL-LAKBAN', 'Lakban & Plastik Kemas', 12000], [$this->medan, 'PRL-STRUK', 'Kertas Struk 58 mm', 4500], [$this->medan, 'PRL-TAS', 'Tas Belanja Kertas', 1500],
                [$this->medan, 'PRL-BLOTTER', 'Kertas Tester (Blotter)', 250]] as [$c, $kode, $nama, $harga]) {
                $this->f('master/bahan-baku', ['kode_item' => $kode, 'nama_item' => $nama, 'tipe' => 'bahan_baku', 'satuan' => 'pcs', 'harga_beli_terakhir' => $harga, 'qty_minimum' => 10,
                    'is_active' => 1, 'cabang_id' => $c->id, 'jenis' => 'perlengkapan', 'track_stok' => 1, 'deskripsi' => self::CATATAN], $c);
            }
            // batas minimum stok supaya peringatan "stok menipis" ada gambarannya
            foreach (['Bibit Vanilla Oud' => 1000, 'Bibit Ocean Breeze' => 1000, 'Bibit Rose Musk' => 1000, 'Fixative' => 1000, 'Botol 50 ml' => 200, 'Label Parfum' => 300] as $nama => $min) {
                $this->barang($nama)->update(['qty_minimum' => $min]);
            }
        });

        $this->acara('2026-11-13 10:00', function () {
            foreach ([['Supervisor Toko', 'Mengawasi beberapa toko', 1], ['Admin Keuangan', 'Kas, transaksi, dan laporan keuangan', 1]] as [$nama, $ket, $semua]) {
                $this->f('role-buatan', ['nama' => $nama, 'deskripsi' => $ket, 'akses_semua_cabang' => $semua]);
            }
            foreach ([[$this->gudang, 'Tablet Absen Gudang'], [$this->medan, 'Tablet Absen Toko Medan'], [$this->binjai, 'Tablet Absen Toko Binjai']] as [$c, $nama]) {
                $this->f('absen-device', ['cabang_id' => $c->id, 'device_name' => $nama], $c);
            }
        });
    }

    // ───────────────────────────── 2. pembelian ─────────────────────────────

    /** @param array<string,array{0:float,1:float}> $isi nama barang => [qty, harga] */
    private function po(string $supplier, array $isi, ?Cabang $c = null, string $sampai = 'pesan', ?string $catatan = null): PurchaseOrder
    {
        $c ??= $this->gudang;
        $items = [];
        foreach ($isi as $nama => [$qty, $harga]) {
            $items[] = ['item_id' => $this->barang($nama, $c)->id, 'qty_pesan' => $qty, 'harga_satuan' => $harga];
        }
        $this->f('pembelian', ['supplier_id' => Supplier::where('kode_supplier', $supplier)->value('id'), 'tanggal_po' => now()->toDateString(), 'cabang_id' => $c->id,
            'catatan' => $catatan ?? self::CATATAN, 'items' => $items], $c);
        $po = PurchaseOrder::latest('id')->firstOrFail();
        if (in_array($sampai, ['setuju', 'pesan'], true)) {
            $this->f("pembelian/{$po->id}/approve", [], $c);
        }
        if ($sampai === 'pesan') {
            $this->f("pembelian/{$po->id}/kirim-supplier", [], $c);
        }

        return $po;
    }

    private function terimaPo(PurchaseOrder $po, ?Cabang $c = null, float $bagian = 1.0): void
    {
        $qty = [];
        foreach ($po->items()->get() as $i) {
            $qty[$i->id] = round((float) $i->qty_pesan * $bagian);
        }
        $this->f("pembelian/{$po->id}/terima", ['qty_terima' => $qty], $c);
    }

    private function bayarPo(PurchaseOrder $po, ?Cabang $c = null, string $kas = 'transfer'): void
    {
        $c ??= $this->gudang;
        $po->refresh();
        $this->f('keuangan', ['tanggal_transaksi' => now()->toDateString(), 'tipe' => 'pengeluaran', 'kategori_id' => $this->kategori('PBB'), 'kategori_pengeluaran' => 'bahan_baku',
            'keterangan' => "Bayar {$po->nomor_po} — {$po->supplier?->nama_supplier}", 'jumlah' => (int) $po->total_harga, 'kas_id' => $this->kas($c, $kas)->id, 'po_id' => $po->id], $c);
    }

    private function rencanaPembelian(): void
    {
        $po = new \ArrayObject();
        $this->acara('2026-11-14 09:00', function () use ($po) {
            $po['bibit'] = $this->po('SUP-DEMO-01', ['Bibit Ocean Breeze' => [2000, 1500], 'Bibit Vanilla Oud' => [2000, 1800], 'Bibit Rose Musk' => [2000, 1300], 'Bibit Amber Night' => [1500, 1700]]);
            $po['botol'] = $this->po('SUP-DEMO-02', ['Botol 30 ml' => [200, 2500], 'Botol 50 ml' => [400, 3500], 'Botol 100 ml' => [100, 5000], 'Sprayer' => [600, 800]]);
        });
        $this->acara('2026-11-14 11:00', function () use ($po) {
            $po['kimia'] = $this->po('SUP-DEMO-03', ['Fixative' => [2000, 350], 'Alkohol 96%' => [10, 55000]]);
            $po['toko'] = $this->po('SUP-DEMO-05', ['Kertas Struk 58 mm' => [100, 4500], 'Tas Belanja Kertas' => [400, 1500], 'Kertas Tester (Blotter)' => [1000, 250]], $this->medan);
            $po['kemas'] = $this->po('SUP-DEMO-05', ['Lakban & Plastik Kemas' => [60, 12000]]);
        });
        $this->acara('2026-11-16 10:00', function () use ($po) {
            foreach (['kimia', 'kemas', 'botol'] as $x) {
                $this->terimaPo($po[$x]);
            }
            $this->terimaPo($po['toko'], $this->medan);
            $this->bayarPo($po['kimia']);
            $this->bayarPo($po['kemas'], null, 'tunai');
            $this->bayarPo($po['toko'], $this->medan, 'tunai');
        });
        $this->acara('2026-11-17 08:30', fn () => $this->terimaPo($po['bibit']));
        $this->acara('2026-11-20 14:00', fn () => $this->bayarPo($po['bibit']));
        $this->acara('2026-11-24 14:00', fn () => $this->bayarPo($po['botol']));
        $this->acara('2026-12-07 09:30', function () use ($po) {
            $po['label'] = $this->po('SUP-DEMO-04', ['Label Parfum' => [500, 300], 'Box Parfum' => [500, 1500]]);
        });
        $this->acara('2026-12-10 09:30', function () use ($po) {
            $this->terimaPo($po['label']); // belum dibayar → hutang pemasok
        });
        $this->acara('2026-12-21 09:30', fn () => $this->po('SUP-DEMO-01', ['Bibit Vanilla Oud' => [2000, 1850], 'Bibit Rose Musk' => [1500, 1350]], null, 'pesan', 'Persiapan Januari — menunggu barang datang'));
        $this->acara('2026-12-23 11:00', fn () => $this->po('SUP-DEMO-02', ['Botol 50 ml' => [500, 3600]], null, 'setuju', 'Sudah disetujui, belum dikirim ke pemasok'));
        $this->acara('2026-12-24 09:30', fn () => $this->po('SUP-DEMO-03', ['Alkohol 96%' => [20, 56000]], null, 'draft', 'Menunggu persetujuan'));
    }

    // ───────────────────────────── 3. produksi ─────────────────────────────

    private function produksi(string $barang, float $qty, ?float $hasil = null): int
    {
        $resep = ResepProduksi::where('item_id', $this->barang($barang)->id)->firstOrFail();
        $this->f('produksi', ['cabang_id' => $this->gudang->id, 'resep_produksi_id' => $resep->id, 'tanggal' => now()->toDateString(), 'qty_rencana' => $qty,
            'qty_hasil' => $hasil, 'catatan' => self::CATATAN], $this->gudang);

        return $this->idTerakhir('produksi_batches');
    }

    /** Isi botol dari cairan yang ada (dibatasi sisa cairan). @param array<int,int> $ukuran ml => botol */
    private function isiBotol(string $aroma, array $ukuran): void
    {
        $cairan = $this->barang("Cairan {$aroma}");
        foreach ($ukuran as $ml => $qty) {
            $qty = (int) min($qty, floor($this->stok($cairan) / $ml));
            if ($qty > 0) {
                $this->produksi("{$aroma} {$ml} ml", $qty, $qty);
            }
        }
    }

    private function selesaiPeram(string $aroma, float $susutPersen): void
    {
        $b = DB::table('produksi_batches')->where('item_id', $this->barang("Cairan {$aroma}")->id)->where('status', 'diperam')->orderBy('id')->first();
        $this->f("produksi/{$b->id}/selesai-peram", ['qty_hasil' => round($b->qty_rencana * (1 - $susutPersen / 100)), 'catatan' => 'Disaring, siap diisi'], $this->gudang);
    }

    private function rencanaProduksi(): void
    {
        $this->acara('2026-11-17 10:00', function () {
            $this->produksi('Cairan Vanilla Oud EDP', 7000);
            $this->produksi('Cairan Rose Musk EDP', 7000);
        });
        $this->acara('2026-11-18 09:00', function () {
            $this->selesaiPeram('Rose Musk EDT', 2);
            $this->isiBotol('Rose Musk EDT', [30 => 14, 50 => 8]);
            $this->isiBotol('Vanilla Oud EDP', [50 => 8]);
        });
        $this->acara('2026-11-25 09:00', function () {
            $this->selesaiPeram('Ocean Breeze EDP', 1.5);
            $this->isiBotol('Ocean Breeze EDP', [30 => 25, 50 => 22, 100 => 6]);
        });
        $this->acara('2026-12-01 09:00', function () {
            $this->selesaiPeram('Vanilla Oud EDP', 1.5);
            $this->selesaiPeram('Rose Musk EDP', 1.2);
            $this->isiBotol('Vanilla Oud EDP', [30 => 40, 50 => 85, 100 => 8]);
            $this->isiBotol('Rose Musk EDP', [30 => 40, 50 => 85, 100 => 8]);
        });
        // aroma baru: Amber Night (Buat Parfum → racik → botol → dijual)
        $this->acara('2026-12-02 10:00', function () {
            $id = fn (string $n) => $this->barang($n)->id;
            $this->f('produksi/parfum-baru', [
                'cabang_id' => $this->gudang->id, 'bibit_id' => $id('Bibit Amber Night'), 'nama_aroma' => 'Amber Night', 'konsentrasi_id' => ParfumKonsentrasi::where('nama', 'EDP')->value('id'),
                'fixative_id' => $id('Fixative'), 'alkohol_id' => $id('Alkohol 96%'),
                'ukuran' => [['ml' => 30, 'botol_id' => $id('Botol 30 ml')], ['ml' => 50, 'botol_id' => $id('Botol 50 ml')]],
                'kemasan_ids' => [$id('Sprayer'), $id('Label Parfum'), $id('Box Parfum')],
            ]);
            $this->produksi('Cairan Amber Night EDP', 3000);
        });
        $this->acara('2026-12-05 09:00', fn () => $this->produksi('Cairan Ocean Breeze EDP', 3000));
        $this->acara('2026-12-16 09:00', function () {
            $this->selesaiPeram('Amber Night EDP', 1.5);
            $this->isiBotol('Amber Night EDP', [30 => 25, 50 => 30]);
        });
        $this->acara('2026-12-19 09:00', function () {
            $this->selesaiPeram('Ocean Breeze EDP', 1.5);
            $this->isiBotol('Ocean Breeze EDP', [30 => 20, 50 => 30, 100 => 4]);
        });
        $this->acara('2026-12-21 13:00', fn () => $this->produksi('Cairan Vanilla Oud EDP', 2000)); // masih diperam saat demo
    }

    // ───────────────────────────── 4. toko: produk, permintaan, transfer, kiriman ─────────────────────────────

    /** Harga jual kasir per ukuran. */
    private const HARGA = [30 => 95000, 50 => 150000, 100 => 275000];

    private function produkToko(Cabang $c, int $tambahan): void
    {
        $pilih = [];
        foreach (Item::where('cabang_id', $this->gudang->id)->whereHas('category', fn ($q) => $q->whereIn('kode_kategori', ['PFM', 'CRN']))->aktif()->get() as $i) {
            if (preg_match('/ (\d+) ml$/', $i->nama_item, $m)) {
                $pilih[$i->id] = ['aktif' => 1, 'harga' => (self::HARGA[(int) $m[1]] ?? 150000) + $tambahan - (str_contains($i->nama_item, 'EDT') ? 20000 : 0), 'barcode' => '8990' . str_pad((string) $i->id, 9, '0', STR_PAD_LEFT)];
            } elseif (! str_contains($i->nama_item, 'EDT')) {
                $pilih[$i->id] = ['aktif' => 1, 'harga' => $c->id === $this->medan->id ? 3000 : 3200];
            }
        }
        $this->f('produk-toko', ['toko' => $c->id, 'produk' => $pilih], $c);
    }

    /** @param array<string,float> $isi nama barang gudang => qty diminta */
    private function minta(array $isi, string $catatan): StockRequest
    {
        $items = [];
        foreach ($isi as $nama => $qty) {
            $items[] = ['item_id' => $this->barang($nama, $this->medan)->id, 'qty_diminta' => $qty];
        }
        $this->f('stock-request', ['catatan' => $catatan, 'items' => $items], $this->medan, $this->u['dewi']);

        return StockRequest::latest('id')->firstOrFail();
    }

    /** Setujui permintaan sesuai stok gudang lalu buat transfer. $sampai: setuju | kirim | terima */
    private function penuhi(StockRequest $r, string $sampai = 'terima'): void
    {
        $qty = [];
        $items = [];
        foreach ($r->items()->with('item')->get() as $i) {
            $g = $this->barang($i->item->nama_item);
            $n = min((float) $i->qty_diminta, floor($this->stok($g)));
            $qty[$i->id] = $n;
            if ($n > 0) {
                $items[] = ['item_id' => $g->id, 'qty_kirim' => $n];
            }
        }
        $this->f("stock-request/{$r->id}/approve", ['aksi' => 'disetujui', 'qty_disetujui' => $qty, 'catatan_gudang' => 'Disesuaikan dengan stok gudang'], $this->gudang, $this->u['andika']);
        if ($sampai === 'setuju' || ! $items) {
            return;
        }
        $this->f('stock-transfer', ['dari_lokasi_id' => $this->gudang->id, 'ke_lokasi_id' => $this->medan->id, 'tanggal_kirim' => now()->toDateString(), 'stock_request_id' => $r->id,
            'catatan' => "Memenuhi {$r->nomor_request}", 'items' => $items], $this->gudang, $this->u['andika']);
        $t = $this->idTerakhir('stock_transfers');
        $this->f("stock-transfer/{$t}/kirim", [], $this->gudang, $this->u['andika']);
        if ($sampai === 'terima') {
            $terima = DB::table('stock_transfer_items')->where('stock_transfer_id', $t)->pluck('qty_kirim', 'id')->all();
            $this->f("stock-transfer/{$t}/terima", ['qty_terima' => $terima], $this->medan, $this->u['dewi']);
        }
    }

    /** Barang kirim gudang (dijual ke toko mitra) = produk jual gudang berisi 1 botol. */
    private function barangKirim(string $nama, int $harga): Item
    {
        $g = $this->barang($nama);
        $p = Item::firstOrCreate(['cabang_id' => $this->gudang->id, 'kode_item' => 'KRM-' . $g->id], ['nama_item' => "{$nama} (kirim mitra)", 'item_category_id' => $g->item_category_id,
            'tipe' => 'produk_jual', 'jenis' => 'bahan_baku', 'satuan' => 'pcs', 'harga_jual' => $harga, 'track_stok' => false, 'is_active' => true, 'deskripsi' => self::CATATAN]);
        $r = ResepBumbu::firstOrCreate(['item_id' => $p->id], ['cabang_id' => $this->gudang->id, 'nama' => $p->nama_item, 'kode' => "RESEP-KRM-{$g->id}", 'is_active' => true, 'dibuat_oleh' => $this->owner->id]);
        ResepBumbuItem::firstOrCreate(['resep_bumbu_id' => $r->id, 'item_id' => $g->id], ['qty_per_unit' => 1, 'satuan' => 'pcs', 'is_wajib' => true, 'mode_harga' => 'pakai_master', 'urutan' => 0]);

        return $p;
    }

    /** @param array<string,int> $isi */
    private function kirimMitra(array $isi): ?Order
    {
        $items = [];
        $total = 0;
        foreach ($isi as $nama => $qty) {
            $harga = str_contains($nama, ' 30 ml') ? 70000 : (str_contains($nama, ' 100 ml') ? 200000 : 110000);
            $qty = (int) min($qty, floor($this->stok($this->barang($nama))));
            if ($qty < 1) {
                continue;
            }
            $p = $this->barangKirim($nama, $harga);
            $items[] = ['item_id' => $p->id, 'nama_item' => $p->nama_item, 'qty' => $qty, 'satuan' => 'pcs', 'harga_satuan' => $harga];
            $total += $harga * $qty;
        }
        if (! $items) {
            return null;
        }
        $this->f('penjualan', ['customer_type' => 'internal', 'outlet_tujuan_id' => $this->binjai->id, 'tipe_transaksi' => 'takeaway', 'jumlah_bayar' => $total,
            'payments' => [['metode' => 'tunai', 'jumlah' => $total]], 'items' => $items], $this->gudang, null, [], 'POST', true);

        return Order::latest('id')->firstOrFail();
    }

    private function rencanaDistribusi(): void
    {
        $this->acara('2026-11-18 13:00', function () {
            $this->produkToko($this->medan, 0);
            $this->produkToko($this->binjai, 5000);
        });
        $o = fn (int $n) => ["Ocean Breeze EDP 50 ml" => $n];
        $r = [];
        $this->acara('2026-11-19 09:00', function () use (&$r) {
            $r[1] = $this->minta(['Ocean Breeze EDP 50 ml' => 12, 'Rose Musk EDP 50 ml' => 12, 'Vanilla Oud EDP 50 ml' => 5, 'Rose Musk EDT 30 ml' => 8], 'Stok awal pembukaan toko');
            $this->penuhi($r[1]);
        });
        $this->acara('2026-11-20 10:00', function () {
            $k = $this->kirimMitra(['Ocean Breeze EDP 50 ml' => 6, 'Rose Musk EDP 50 ml' => 6, 'Rose Musk EDT 50 ml' => 4]);
            $this->id['kiriman1'] = $k->id;
        });
        $terima = function (int $id, float $bagian = 1.0) {
            $qty = DB::table('order_items')->where('order_id', $id)->pluck('qty', 'id')->map(fn ($q) => (float) $q)->all();
            if ($bagian < 1) { // satu botol pecah di jalan
                $qty[array_key_first($qty)] -= 1;
            }
            $this->f("kiriman/{$id}/terima", ['qty_diterima' => $qty, 'kas_id' => $this->kas($this->binjai, 'tunai')->id], $this->binjai);
        };
        $this->acara('2026-11-21 10:00', fn () => $terima($this->id['kiriman1']));
        $this->acara('2026-11-26 09:00', function () {
            $this->penuhi($this->minta(['Ocean Breeze EDP 30 ml' => 10, 'Ocean Breeze EDP 50 ml' => 10, 'Ocean Breeze EDP 100 ml' => 3, 'Cairan Ocean Breeze EDP' => 300], 'Aroma Ocean Breeze sudah siap'));
            $this->id['kiriman2'] = $this->kirimMitra(['Ocean Breeze EDP 30 ml' => 6, 'Ocean Breeze EDP 100 ml' => 2])->id;
        });
        $this->acara('2026-11-27 10:00', fn () => $terima($this->id['kiriman2']));
        $this->acara('2026-12-02 13:00', function () {
            $this->penuhi($this->minta(['Vanilla Oud EDP 30 ml' => 14, 'Vanilla Oud EDP 50 ml' => 18, 'Vanilla Oud EDP 100 ml' => 3, 'Rose Musk EDP 30 ml' => 14, 'Rose Musk EDP 50 ml' => 16,
                'Rose Musk EDP 100 ml' => 3, 'Cairan Vanilla Oud EDP' => 250], 'Persiapan akhir tahun'));
            $this->id['kiriman3'] = $this->kirimMitra(['Vanilla Oud EDP 50 ml' => 14, 'Rose Musk EDP 50 ml' => 8, 'Rose Musk EDP 30 ml' => 6, 'Vanilla Oud EDP 30 ml' => 6])->id;
        });
        $this->acara('2026-12-03 10:00', fn () => $terima($this->id['kiriman3'], 0.9));
        // toko mitra meretur sebagian kiriman ke gudang
        $retur = function (int $orderId, int $qty, string $alasan, bool $uang, string $catatan): int {
            $isi = DB::table('order_kiriman_items')->where('order_id', $orderId)->orderBy('id')->pluck('id')->all();
            $this->f("retur-cabang/buat/{$orderId}", ['qty' => [$isi[0] => $qty], 'alasan' => $alasan, 'uang_kembali' => $uang ? 1 : 0, 'catatan' => $catatan], $this->binjai);

            return $this->idTerakhir('retur_internals');
        };
        $this->acara('2026-11-23 15:00', fn () => $this->id['retur1'] = $retur($this->id['kiriman1'], 1, 'rusak', true, 'Sprayer macet'));
        $this->acara('2026-11-24 09:00', fn () => $this->f("retur-cabang/{$this->id['retur1']}/terima", [], $this->gudang));
        $this->acara('2026-11-28 15:00', fn () => $this->id['retur2'] = $retur($this->id['kiriman2'], 2, 'kelebihan', true, 'Kelebihan kirim ukuran 30 ml'));
        $this->acara('2026-11-30 09:00', fn () => $this->f("retur-cabang/{$this->id['retur2']}/terima", [], $this->gudang));
        $this->acara('2026-12-22 15:00', fn () => $retur($this->id['kiriman3'], 1, 'lainnya', false, 'Tutup botol longgar — menunggu diterima gudang'));

        $this->acara('2026-12-11 09:00', function () {
            $this->penuhi($this->minta(['Vanilla Oud EDP 50 ml' => 14, 'Rose Musk EDP 50 ml' => 12, 'Vanilla Oud EDP 30 ml' => 8, 'Rose Musk EDP 30 ml' => 8], 'Stok mingguan'));
            $this->id['kiriman4'] = $this->kirimMitra(['Rose Musk EDP 50 ml' => 8, 'Vanilla Oud EDP 50 ml' => 6, 'Vanilla Oud EDP 100 ml' => 2])->id;
        });
        $this->acara('2026-12-12 10:00', fn () => $terima($this->id['kiriman4']));
        $this->acara('2026-12-16 14:00', function () {
            $this->produkToko($this->medan, 0); // Amber Night ikut dijual
            $this->produkToko($this->binjai, 5000);
            $this->penuhi($this->minta(['Amber Night EDP 30 ml' => 12, 'Amber Night EDP 50 ml' => 10], 'Peluncuran aroma baru Amber Night'));
            $this->id['kiriman5'] = $this->kirimMitra(['Amber Night EDP 30 ml' => 4, 'Amber Night EDP 50 ml' => 5])->id;
        });
        $this->acara('2026-12-17 10:00', fn () => $terima($this->id['kiriman5']));
        $this->acara('2026-12-20 09:00', fn () => $this->penuhi($this->minta(['Ocean Breeze EDP 30 ml' => 8, 'Ocean Breeze EDP 50 ml' => 10], 'Stok liburan')));
        // keadaan "sedang berjalan" saat demo dibuka
        $this->acara('2026-12-23 14:00', fn () => $this->penuhi($this->minta(['Ocean Breeze EDP 50 ml' => 5, 'Amber Night EDP 50 ml' => 4], 'Dalam perjalanan'), 'kirim'));
        $this->acara('2026-12-23 15:00', fn () => $this->kirimMitra(['Ocean Breeze EDP 50 ml' => 4, 'Amber Night EDP 30 ml' => 3]));
        $this->acara('2026-12-24 08:30', fn () => $this->minta(['Ocean Breeze EDP 100 ml' => 2, 'Vanilla Oud EDP 50 ml' => 5], 'Menunggu persetujuan gudang'));

        // pemakaian perlengkapan & penyesuaian stok
        foreach (['2026-11-22' => [$this->medan, 'Kertas Struk 58 mm', 4], '2026-11-29' => [$this->gudang, 'Lakban & Plastik Kemas', 8], '2026-12-06' => [$this->medan, 'Tas Belanja Kertas', 45],
            '2026-12-13' => [$this->medan, 'Kertas Tester (Blotter)', 120], '2026-12-20' => [$this->medan, 'Kertas Struk 58 mm', 6]] as $tgl => [$c, $nama, $qty]) {
            $this->acara("{$tgl} 17:30", fn () => $this->f('pemakaian-perlengkapan', ['item_id' => $this->barang($nama, $c)->id, 'cabang_id' => $c->id, 'qty' => $qty,
                'tanggal_pemakaian' => $tgl, 'keterangan' => 'Pemakaian harian'], $c));
        }
        foreach (['2026-11-22' => ['Sprayer', -5, 'rusak', 'Sprayer patah saat bongkar'], '2026-12-08' => ['Label Parfum', -12, 'rusak', 'Label salah cetak'], '2026-12-15' => ['Fixative', -40, 'susut', 'Menguap / sisa di wadah']] as $tgl => [$nama, $ubah, $alasan, $ket]) {
            $this->acara("{$tgl} 16:00", function () use ($nama, $ubah, $alasan, $ket) {
                $i = $this->barang($nama);
                $this->f('stok/adjustment', ['item_id' => $i->id, 'lokasi_id' => $this->gudang->id, 'qty_fisik' => $this->stok($i) + $ubah, 'alasan' => $alasan, 'mode_distribusi' => 'fifo',
                    'catat_sebagai_biaya' => 1, 'catatan' => $ket]);
            });
        }
    }

    // ───────────────────────────── 5. kasir ─────────────────────────────

    private function jual(Cabang $c, User $kasir, ?int $pelangganKe, ?string $aromaWajib = null): ?Order
    {
        $produk = Item::where('cabang_id', $c->id)->where('tipe', 'produk_jual')->where('is_active', true)->orderBy('id')->get()
            ->map(fn ($p) => [$p, $this->stok(Item::where('cabang_id', $c->id)->where('kode_item', preg_replace('/^(JL|RF)-/', '', $p->kode_item))->firstOrFail())]);
        $botol = $produk->filter(fn ($x) => $x[0]->satuan === 'pcs' && $x[1] >= 2 && (! $aromaWajib || str_contains($x[0]->nama_item, $aromaWajib)))->values();
        $isiUlang = $produk->filter(fn ($x) => $x[0]->satuan === 'ml' && $x[1] >= 60)->values();
        if ($botol->isEmpty()) {
            return null;
        }
        $items = [];
        $total = 0;
        $tambah = function (Item $p, float $qty) use (&$items, &$total) {
            $items[$p->id] = ['item_id' => $p->id, 'nama_item' => $p->nama_item, 'qty' => $qty, 'satuan' => $p->satuan, 'harga_satuan' => (float) $p->harga_jual];
            $total += $qty * (float) $p->harga_jual;
        };
        $tambah($botol[mt_rand(0, $botol->count() - 1)][0], mt_rand(1, 10) > 7 ? 2 : 1);
        if (mt_rand(1, 10) > 5) {
            $lain = $botol[mt_rand(0, $botol->count() - 1)][0];
            isset($items[$lain->id]) || $tambah($lain, 1);
        }
        if ($isiUlang->isNotEmpty() && mt_rand(1, 10) > 7) {
            $tambah($isiUlang[mt_rand(0, $isiUlang->count() - 1)][0], [10, 15, 30][mt_rand(0, 2)]);
        }
        $metode = ['tunai', 'tunai', 'tunai', 'qris', 'transfer'][mt_rand(0, 4)];
        $pel = $pelangganKe !== null ? Pelanggan::where('kode_pelanggan', 'PLG-DEMO-' . str_pad((string) $pelangganKe, 2, '0', STR_PAD_LEFT))->first() : null;
        $this->f('penjualan', [
            'tipe_transaksi' => 'takeaway', 'pelanggan_id' => $pel?->id, 'nama_pelanggan' => $pel?->nama_pelanggan, 'telepon_pelanggan' => $pel?->telepon,
            'jumlah_bayar' => $total, 'payments' => [['metode' => $metode, 'jumlah' => $total]], 'items' => array_values($items),
        ], $c, $kasir, $metode === 'tunai' ? [] : ['bukti_pembayaran' => $this->berkasContoh("Bukti {$metode} {$c->kode_cabang} " . now()->format('d/m/Y H:i') . ' Rp ' . number_format($total, 0, ',', '.'))], 'POST', true);

        return Order::latest('id')->firstOrFail();
    }

    private function rencanaKasir(): void
    {
        for ($t = Carbon::parse('2026-11-20'); $t->lte('2026-12-24'); $t->addDay()) {
            $tgl = $t->toDateString();
            $des = $tgl >= '2026-12-02';
            foreach ([['10:15', 'medan', 'rudi', true], ['15:40', 'medan', 'maya', $des], ['19:20', 'medan', 'maya', $des], ['13:05', 'medan', 'rudi', $des], ['11:30', 'binjai', 'citra', $t->day % 2 === 0 || $t->isWeekend()], ['16:50', 'binjai', 'citra', $des], ['14:10', 'binjai', 'citra', $des && $t->isWeekend()]] as [$jam, $toko, $kasir, $jadi]) {
                if (! $jadi || ($tgl === '2026-12-24' && $jam > '11:00')) {
                    continue;
                }
                $pel = mt_rand(1, 10) > 4 ? ($toko === 'medan' ? mt_rand(1, 5) : mt_rand(6, 8)) : null;
                $this->acara("{$tgl} {$jam}", fn () => $this->jual($this->{$toko}, $this->u[$kasir], $pel, $tgl >= '2026-12-17' && $tgl <= '2026-12-19' ? 'Amber' : null));
            }
        }
        // satu order dibatalkan (contoh pembatalan)
        $this->acara('2026-12-09 12:10', function () {
            $o = $this->jual($this->medan, $this->u['rudi'], 2);
            $this->f("penjualan/{$o->id}/batalkan", ['alasan_pembatalan_kategori' => 'Salah Input Kasir', 'alasan_pembatalan_detail' => 'Pelanggan salah pilih aroma'], $this->medan);
        });

        // setoran kasir Toko Medan → gudang (4 disetujui, 1 ditolak lalu disetor ulang esoknya, 1 menunggu)
        foreach (['2026-11-22', '2026-11-29', '2026-12-05', '2026-12-13', '2026-12-19', '2026-12-23'] as $i => $tgl) {
            $this->acara("{$tgl} 21:15", function () use ($tgl, $i) {
                $tunai = app(\App\Services\SetoranKasirService::class)->hitungOtomatis($this->medan->id, $tgl)['tunai'];
                if ($tunai <= 0) {
                    return;
                }
                $setor = $i === 3 ? max(0, $tunai - 5000) : $tunai;
                $this->f('setoran-kasir', ['tanggal' => $tgl, 'total_disetor' => $setor, 'catatan_kasir' => $i === 3 ? 'Kurang 5.000 uang kembalian' : 'Sesuai laci'], $this->medan, $this->u['maya'],
                    ['bukti_foto' => $this->berkasContoh("Setoran kasir {$tgl}")]);
                $this->id["setoran{$i}"] = $this->idTerakhir('setorans');
            });
            if ($i < 5) {
                $this->acara(Carbon::parse($tgl)->addDay()->toDateString() . ' 08:45', function () use ($i) {
                    if (! $id = $this->id["setoran{$i}"] ?? null) {
                        return;
                    }
                    $this->f("setoran-kasir/{$id}/" . ($i === 4 ? 'reject' : 'approve'), $i === 4
                        ? ['alasan' => 'Foto uang tidak jelas, foto ulang', 'ditolak_alasan' => 'Foto uang tidak jelas, foto ulang'] : ['catatan_ho' => 'Uang diterima'], $this->gudang);
                });
            }
        }
    }

    // ───────────────────────────── 6. keuangan ─────────────────────────────

    private function rencanaKeuangan(): void
    {
        $this->acara('2026-11-13 11:00', function () {
            foreach ([[$this->gudang, 'Rekening Modal Usaha', 85000000, 60000000, 'transfer'], [$this->medan, 'Rekening Modal Toko Medan', 45000000, 30000000, 'tunai'],
                [$this->binjai, 'Modal Pemilik Toko Binjai', 25000000, 18000000, 'tunai']] as [$c, $nama, $saldo, $geser, $ke]) {
                $this->f('keuangan/kas', ['nama_kas' => $nama, 'tipe_kas' => 'bank', 'nama_bank' => 'Bank Contoh', 'nomor_rekening' => '000000' . $c->id, 'saldo_awal' => $saldo, 'saldo_minimum' => 1000000], $c);
                $this->f('keuangan/transfer-antar-kas', ['tanggal' => now()->toDateString(), 'kas_asal_id' => $this->idTerakhir('kas'), 'kas_tujuan_id' => $this->kas($c, $ke)->id,
                    'jumlah' => $geser, 'keterangan' => 'Modal operasional'], $c);
            }
            $this->f('kategori-transaksi', ['kode' => 'IKLAN', 'nama' => 'Iklan & Promosi', 'tipe' => 'pengeluaran', 'kode_akun_coa' => '6-1304']);
        });
        $trx = fn (string $tgl, Cabang $c, string $tipe, string $kat, ?string $jenis, string $ket, int $jumlah, string $kas) => $this->acara("{$tgl} 16:30", fn () => $this->f('keuangan', [
            'tanggal_transaksi' => $tgl, 'tipe' => $tipe, 'kategori_id' => $this->kategori($kat), 'kategori_pengeluaran' => $jenis, 'keterangan' => $ket, 'jumlah' => $jumlah,
            'kas_id' => $this->kas($c, $kas)->id], $c));
        $trx('2026-11-19', $this->medan, 'pengeluaran', 'OPS', 'operasional', 'Dekorasi & rak display toko', 750000, 'tunai');
        $trx('2026-11-23', $this->gudang, 'pengeluaran', 'OPS', 'transportasi', 'Ongkos kirim stok ke Toko Medan', 150000, 'tunai');
        $trx('2026-11-25', $this->medan, 'pengeluaran', 'IKLAN', 'marketing', 'Iklan Instagram pembukaan toko', 400000, 'tunai');
        $trx('2026-12-04', $this->gudang, 'pemasukan', 'LNY-IN', null, 'Penjualan kardus bekas', 85000, 'tunai');
        $trx('2026-12-10', $this->gudang, 'pengeluaran', 'IKLAN', 'marketing', 'Sponsor bazar akhir tahun', 1000000, 'transfer');
        $trx('2026-12-14', $this->medan, 'pengeluaran', 'OPS', 'operasional', 'Air minum & kebersihan toko', 120000, 'tunai');
        $trx('2026-12-18', $this->binjai, 'pengeluaran', 'OPS', 'operasional', 'Sewa booth bazar Binjai', 300000, 'tunai');

        foreach (['2026-12-08' => 500000, '2026-12-21' => 300000] as $tgl => $jumlah) {
            $this->acara("{$tgl} 14:00", fn () => $this->f('keuangan/transfer-antar-kas', ['tanggal' => $tgl, 'kas_asal_id' => $this->kas($this->gudang, 'transfer')->id,
                'kas_tujuan_id' => $this->kas($this->gudang, 'tunai')->id, 'jumlah' => $jumlah, 'keterangan' => 'Isi kas kecil gudang'], $this->gudang));
        }
        foreach (['2026-11-28' => [1000000, true], '2026-12-07' => [2000000, true], '2026-12-15' => [2500000, true], '2026-12-23' => [1500000, false]] as $tgl => [$jumlah, $terima]) {
            $this->acara("{$tgl} 16:45", function () use ($tgl, $jumlah, $terima) {
                $this->f('transfer-dana', ['tanggal' => $tgl, 'kas_asal_id' => $this->kas($this->medan, 'tunai')->id, 'cabang_tujuan_id' => $this->gudang->id,
                    'kas_tujuan_id' => $this->kas($this->gudang, 'transfer')->id, 'jumlah' => $jumlah, 'keterangan' => 'Setoran hasil penjualan toko'], $this->medan, null,
                    ['bukti' => $this->berkasContoh("Transfer dana {$tgl} Rp {$jumlah}")]);
                $keluar = (int) DB::table('transaksi_keuangans')->where('status_setoran', '!=', '')->where('cabang_id', $this->medan->id)->where('tipe', 'pengeluaran')->max('id');
                if ($terima) {
                    $this->f("transfer-dana/{$keluar}/terima", [], $this->gudang);
                }
            });
        }
        // transaksi berulang (template + transaksi yang dibuat darinya)
        $this->acara('2026-11-14 15:00', function () {
            foreach ([['Sewa Toko Medan', $this->medan, 'SEWA', 2500000, 5, 'tunai'], ['Internet & Listrik Gudang', $this->gudang, 'LISTRIK', 650000, 10, 'transfer'],
                ['Listrik Toko Medan', $this->medan, 'LISTRIK', 450000, 20, 'tunai'], ['Sewa Toko Binjai', $this->binjai, 'SEWA', 1500000, 5, 'tunai']] as [$nama, $c, $kat, $jumlah, $hari, $kas]) {
                $this->f('recurring', ['nama_template' => $nama, 'tipe' => 'pengeluaran', 'kategori_id' => $this->kategori($kat), 'cabang_id' => $c->id, 'kas_id' => $this->kas($c, $kas)->id,
                    'jumlah' => $jumlah, 'keterangan' => "{$nama} (bulanan)", 'frekuensi' => 'bulanan', 'tanggal_jatuh_tempo' => $hari, 'tanggal_mulai' => '2026-11-15', 'is_active' => 1, 'auto_approve' => 1], $c);
            }
        });
        foreach (['2026-11-20', '2026-12-05', '2026-12-10', '2026-12-20'] as $tgl) {
            $this->acara("{$tgl} 08:00", fn () => \App\Models\RecurringTransaksi::jalankanYangJatuhTempo());
        }
    }

    // ───────────────────────────── 7. SDM ─────────────────────────────

    /**
     * Riwayat absen lewat tablet (seminggu terakhir) — jam sama dengan absensinya. Dicatat langsung karena pemindaian butuh wajah sungguhan;
     * tanpa foto, dan data wajah karyawan TIDAK diisi (registrasi wajah tetap dicoba dengan orang asli).
     */
    private function absenWajah(Cabang $c, string $tgl, array $baris): void
    {
        $alat = DB::table('absen_devices')->where('cabang_id', $c->id)->value('id');
        foreach ($baris as $b) {
            foreach (['clock_in' => $b['jam_masuk'], 'clock_out' => $b['jam_keluar']] as $tipe => $jam) {
                if ($jam) {
                    DB::table('face_attendances')->insert(['karyawan_id' => $b['karyawan_id'], 'cabang_id' => $c->id, 'tipe' => $tipe, 'waktu' => "{$tgl} {$jam}:00", 'confidence_score' => mt_rand(880, 985) / 10,
                        'jarak_dari_cabang' => mt_rand(2, 30), 'device_id' => $alat, 'status' => 'valid', 'is_liveness_passed' => 1, 'keterangan' => 'Data contoh', 'created_at' => "{$tgl} {$jam}:00"]);
                }
            }
        }
    }

    private function rencanaSdm(): void
    {
        for ($t = Carbon::parse('2026-11-14'); $t->lte('2026-12-23'); $t->addDay()) {
            if ($t->isSunday()) {
                continue;
            }
            $tgl = $t->toDateString();
            $this->acara("{$tgl} 21:30", function () use ($tgl) {
                foreach ([$this->gudang, $this->medan, $this->binjai] as $c) {
                    $baris = [];
                    foreach (Karyawan::where('cabang_id', $c->id)->where('status', 'aktif')->orderBy('id')->get() as $k) {
                        if (DB::table('absensis')->where('karyawan_id', $k->id)->whereDate('tanggal', $tgl)->exists()) {
                            continue; // cuti yang disetujui
                        }
                        $n = mt_rand(1, 100);
                        $s = $k->shift_id ? DB::table('shifts')->find($k->shift_id) : null;
                        $masuk = Carbon::parse("{$tgl} " . ($s->jam_masuk ?? '09:00'));
                        $keluar = Carbon::parse("{$tgl} " . ($s->jam_keluar ?? '17:00'));
                        $status = $n <= 2 ? 'alpha' : ($n <= 5 ? 'sakit' : ($n <= 7 ? 'izin' : 'hadir'));
                        $baris[] = ['karyawan_id' => $k->id, 'status' => $status, 'keterangan' => ['alpha' => 'Tanpa kabar', 'sakit' => 'Surat dokter', 'izin' => 'Urusan keluarga'][$status] ?? null,
                            'jam_masuk' => $status === 'hadir' ? $masuk->copy()->addMinutes($n > 90 ? mt_rand(15, 35) : mt_rand(-12, 8))->format('H:i') : null,
                            'jam_keluar' => $status === 'hadir' ? $keluar->copy()->addMinutes(mt_rand(0, 15))->format('H:i') : null];
                    }
                    $baris && $this->f('absensi', ['tanggal' => $tgl, 'absensi' => $baris], $c);
                    $tgl >= '2026-12-17' && $this->absenWajah($c, $tgl, $baris);
                }
            });
        }
        // cuti: disetujui 2, ditolak 1, menunggu 2
        foreach ([['2026-11-17', 'lina', 'cuti_tahunan', '2026-11-26', '2026-11-27', 'Acara keluarga di Siantar', 'approve'], ['2026-11-30', 'rudi', 'cuti_tahunan', '2026-12-07', '2026-12-08', 'Pulang kampung', 'approve'],
            ['2026-12-08', 'dewi', 'cuti_tahunan', '2026-12-15', '2026-12-15', 'Urusan sekolah anak', 'approve'], ['2026-12-10', 'maya', 'izin', '2026-12-24', '2026-12-24', 'Izin menjelang libur', 'tolak'], ['2026-12-21', 'fajar', 'cuti_tahunan', '2026-12-28', '2026-12-30', 'Liburan akhir tahun', null],
            ['2026-12-22', 'citra', 'cuti_khusus', '2026-12-29', '2026-12-29', 'Pernikahan saudara', null]] as [$tgl, $siapa, $tipe, $dari, $sampai, $alasan, $putus]) {
            $this->acara("{$tgl} 10:30", function () use ($siapa, $tipe, $dari, $sampai, $alasan, $putus) {
                $k = $this->k[$siapa];
                $c = Cabang::find($k->cabang_id);
                $this->f('cuti', ['karyawan_id' => $k->id, 'tipe' => $tipe, 'tanggal_mulai' => $dari, 'tanggal_selesai' => $sampai, 'alasan' => $alasan], $c);
                if ($putus) {
                    $this->f('cuti/' . $this->idTerakhir('cutis') . "/{$putus}", ['catatan_approver' => $putus === 'tolak' ? 'Toko ramai menjelang libur' : 'Silakan'], $c);
                }
            });
        }
        // gaji: November dibayar, Desember masih draf
        $this->acara('2026-11-30 22:00', function () {
            foreach ([$this->gudang, $this->medan, $this->binjai] as $c) {
                $this->f('penggajian/generate', ['cabang_id' => $c->id, 'periode' => '2026-11'], $c);
            }
        });
        $this->acara('2026-12-01 14:00', function () {
            foreach (DB::table('penggajians')->where('periode', '2026-11')->where('status', 'draft')->orderBy('id')->get() as $g) {
                $c = Cabang::find($g->cabang_id);
                if ((float) $g->total_gaji <= 0) {
                    continue;
                }
                $this->f("penggajian/{$g->id}/approve", [], $c);
                $this->f("penggajian/{$g->id}/bayar", ['kas_id' => $this->kas($c, $c->id === $this->gudang->id ? 'transfer' : 'tunai')->id], $c);
            }
        });
        $this->acara('2026-12-23 22:00', function () {
            foreach ([$this->gudang, $this->medan, $this->binjai] as $c) {
                $this->f('penggajian/generate', ['cabang_id' => $c->id, 'periode' => '2026-12', 'bonus' => 100000], $c);
            }
        });
        // evaluasi: Medan selesai, gudang sedang diisi, Binjai draf
        $periode = function (Cabang $c, string $nama, string $dari, string $sampai, string $batas): int {
            $this->f('evaluasi', ['nama_periode' => $nama, 'cabang_id' => $c->id, 'tanggal_mulai' => $dari, 'tanggal_selesai' => $sampai, 'deadline_pengisian' => $batas], $c);

            return $this->idTerakhir('evaluation_periods');
        };
        $isi = function (int $periodeId, int $sebagian = 0): void {
            $aspek = DB::table('evaluation_aspects')->pluck('id');
            $rev = DB::table('evaluation_reviewers as r')->join('evaluations as e', 'e.id', '=', 'r.evaluation_id')->where('e.evaluation_period_id', $periodeId)->orderBy('r.id')->get(['r.evaluation_id', 'r.reviewer_id', 'e.cabang_id']);
            foreach ($sebagian ? $rev->take($sebagian) : $rev as $x) {
                $u = User::find($x->reviewer_id);
                $this->f("evaluasi/{$x->evaluation_id}/isi", ['scores' => $aspek->map(fn ($a) => ['aspect_id' => $a, 'skor' => mt_rand(3, 5), 'komentar' => null])->values()->all()], Cabang::find($x->cabang_id), $u);
            }
        };
        $this->acara('2026-12-14 09:00', function () use ($periode) {
            $this->id['eva1'] = $periode($this->medan, 'Penilaian Kinerja Q4 2026 — Toko Medan', '2026-12-14', '2026-12-22', '2026-12-20');
            $this->f("evaluasi/{$this->id['eva1']}/open", [], $this->medan);
        });
        $this->acara('2026-12-18 13:00', fn () => $isi($this->id['eva1']));
        $this->acara('2026-12-22 09:00', function () use ($periode, $isi) {
            $this->f("evaluasi/{$this->id['eva1']}/finalize", [], $this->medan);
            $g = $periode($this->gudang, 'Penilaian Kinerja Q4 2026 — Gudang', '2026-12-22', '2026-12-31', '2026-12-30');
            $this->f("evaluasi/{$g}/open", [], $this->gudang);
            $isi($g, 3);
            $periode($this->binjai, 'Penilaian Kinerja Q4 2026 — Toko Binjai', '2026-12-28', '2027-01-05', '2027-01-03');
        });
    }

    // ───────────────────────────── 8. aset & BEP ─────────────────────────────

    private function rencanaAset(): void
    {
        $this->acara('2026-11-13 14:00', function () {
            $kat = AssetCategory::pluck('id', 'nama_kategori');
            foreach ([
                ['AST-DEMO-01', 'Mesin Pengaduk Parfum 20 L', 'Mesin Produksi', $this->gudang, '2026-06-01', 9600000, 600000, 60, 'baik'],
                ['AST-DEMO-02', 'Etalase Kaca Toko Medan', 'Furniture', $this->medan, '2026-10-01', 4800000, 0, 48, 'baik'],
                ['AST-DEMO-03', 'Komputer & Printer Kasir Medan', 'Elektronik', $this->medan, '2026-10-01', 6000000, 600000, 36, 'baik'],
                ['AST-DEMO-04', 'Sepeda Motor Pengantaran', 'Kendaraan', $this->gudang, '2025-01-10', 18000000, 6000000, 60, 'rusak_ringan'],
                ['AST-DEMO-05', 'Timbangan Digital Lama', 'Elektronik', $this->gudang, '2025-01-10', 900000, 100000, 24, 'rusak_berat'],
                ['AST-DEMO-06', 'Kipas Angin Gudang', 'Peralatan Dapur', $this->gudang, '2024-06-01', 450000, 0, 36, 'rusak_berat'],
                ['AST-DEMO-07', 'Rak Besi Bekas', 'Furniture', $this->gudang, '2024-06-01', 700000, 100000, 48, 'rusak_ringan'],
            ] as [$kode, $nama, $kategori, $c, $tgl, $harga, $residu, $umur, $kondisi]) {
                $this->f('aset', ['kode_aset' => $kode, 'nama_aset' => $nama, 'kategori_aset_id' => $kat[$kategori], 'lokasi_id' => $c->id, 'tanggal_perolehan' => $tgl, 'harga_perolehan' => $harga,
                    'nilai_residu' => $residu, 'umur_ekonomis_bulan' => $umur, 'metode_penyusutan' => 'garis_lurus', 'kondisi' => $kondisi, 'catatan' => self::CATATAN], $c);
            }
        });
        foreach (['2026-11-30' => '2026-11', '2026-12-24' => '2026-12'] as $tgl => $bulan) {
            $this->acara("{$tgl} " . ($tgl === '2026-12-24' ? '08:00' : '20:00'), function () use ($bulan) {
                foreach (Asset::where('status', 'aktif')->orderBy('id')->get() as $a) {
                    if (! $a->depreciations()->where('periode', $bulan)->exists()) {
                        $this->f("aset/{$a->id}/hitung-penyusutan", ['periode' => $bulan], Cabang::find($a->lokasi_id));
                    }
                }
            });
        }
        foreach (['2026-11-27' => ['AST-DEMO-01', 'perawatan_rutin', 'Ganti oli & bersihkan tabung', 250000, 'Bengkel Teknik (Contoh)'], '2026-12-09' => ['AST-DEMO-04', 'perbaikan', 'Ganti kampas rem', 180000, 'Bengkel Motor (Contoh)'],
            '2026-12-16' => ['AST-DEMO-03', 'perawatan_rutin', 'Bersihkan printer struk', 75000, 'Servis Komputer (Contoh)']] as $tgl => [$kode, $jenis, $ket, $biaya, $vendor]) {
            $this->acara("{$tgl} 11:00", function () use ($tgl, $kode, $jenis, $ket, $biaya, $vendor) {
                $a = Asset::where('kode_aset', $kode)->firstOrFail();
                $c = Cabang::find($a->lokasi_id);
                $this->f("aset/{$a->id}/maintenance", ['tanggal_maintenance' => $tgl, 'jenis' => $jenis, 'deskripsi' => $ket, 'biaya' => $biaya, 'vendor_maintenance' => $vendor], $c);
                $this->f('keuangan', ['tanggal_transaksi' => $tgl, 'tipe' => 'pengeluaran', 'kategori_id' => $this->kategori('OPS'), 'kategori_pengeluaran' => 'operasional',
                    'keterangan' => "Perawatan {$a->nama_aset}: {$ket}", 'jumlah' => $biaya, 'kas_id' => $this->kas($c, 'tunai')->id], $c);
            });
        }
        $this->acara('2026-12-17 15:00', fn () => $this->f('aset/' . Asset::where('kode_aset', 'AST-DEMO-05')->value('id') . '/disposal',
            ['tanggal_disposal' => '2026-12-17', 'tipe' => 'dijual', 'nilai_jual' => 150000, 'pembeli' => 'Toko barang bekas', 'catatan' => 'Sudah tidak akurat']));

        foreach (['2026-12-18' => ['AST-DEMO-06', 'dibuang', 'Motor kipas terbakar'], '2026-12-19' => ['AST-DEMO-07', 'dihibahkan', 'Dihibahkan ke masjid setempat']] as $tgl => [$kode, $tipe, $ket]) {
            $this->acara("{$tgl} 15:00", fn () => $this->f('aset/' . Asset::where('kode_aset', $kode)->value('id') . '/disposal', ['tanggal_disposal' => $tgl, 'tipe' => $tipe, 'nilai_jual' => 0, 'catatan' => $ket]));
        }

        // BEP November & Desember
        $this->acara('2026-12-24 09:00', function () {
            foreach ([[$this->medan, '2026-11'], [$this->medan, '2026-12'], [$this->binjai, '2026-12']] as [$c, $bulan]) {
                $this->f('bep/setting', ['cabang_id' => $c->id, 'periode' => $bulan, 'catatan' => self::CATATAN], $c);
                $s = (int) DB::table('bep_settings')->where('cabang_id', $c->id)->where('periode', $bulan)->value('id');
                $this->f("bep/setting/{$s}/fixed-cost", ['nama_komponen' => 'Sewa toko', 'kategori' => 'sewa', 'jumlah' => $c->id === $this->medan->id ? 2500000 : 1500000], $c);
                $this->f("bep/setting/{$s}/fixed-cost", ['nama_komponen' => 'Gaji karyawan toko', 'kategori' => 'gaji', 'jumlah' => $c->id === $this->medan->id ? 9300000 : 2700000], $c);
                $this->f("bep/setting/{$s}/fixed-cost", ['nama_komponen' => 'Listrik & internet', 'kategori' => 'listrik', 'jumlah' => 450000], $c);
                foreach ([['Parfum EDP 30 ml', 95000, 23000, 60], ['Parfum EDP 50 ml', 150000, 31000, 100], ['Parfum EDP 100 ml', 275000, 52000, 20]] as [$nama, $harga, $modal, $target]) {
                    $this->f("bep/setting/{$s}/product", ['nama_produk' => $nama, 'tipe' => 'produk', 'harga_jual_per_unit' => $harga, 'biaya_variabel_per_unit' => $modal, 'target_penjualan_unit' => $target], $c);
                }
                $this->f("bep/setting/{$s}/hitung-ulang", [], $c);
                app(\App\Services\BepCalculationService::class)->generateLaporan($c->id, $bulan);
            }
        });
    }

    // ───────────────────────────── 9. stok opname ─────────────────────────────

    /** @param array<string,array{0:float,1:string,2:?string}> $kurang nama barang => [qty kurang, penyebab, catatan] */
    private function opname(Cabang $c, User $penghitung, array $barang, array $kurang, string $sampai = 'selesai', ?User $penyetuju = null, float $lebih = 0): StokOpname
    {
        $ids = array_map(fn ($n) => $this->barang($n, $c)->id, $barang);
        $this->f('stok-opname/mulai', ['cabang_id' => $c->id, 'cakupan' => 'barang', 'barang' => $ids, 'hitung_buta' => 1, 'catatan' => self::CATATAN], $c, $penghitung);
        $o = StokOpname::latest('id')->firstOrFail();
        $rows = StokOpnameItem::with('barang')->where('stok_opname_id', $o->id)->orderBy('id')->get();
        foreach ($rows as $n => $r) {
            if ($sampai === 'hitung' && $n >= 2) {
                break; // contoh opname yang belum selesai dihitung
            }
            $nama = $r->barang->nama_item;
            $fisik = $this->stok($r->barang) - ($kurang[$nama][0] ?? 0) + ($lebih && $n === 0 ? $lebih : 0);
            $this->f("stok-opname/{$o->id}/hitung", ['baris' => $r->id, 'qty' => $fisik], $c, $penghitung, [], 'POST', true);
        }
        if ($sampai === 'hitung') {
            return $o;
        }
        $kepala = $penyetuju ?? $this->owner;
        foreach ($rows as $r) {
            if ($k = $kurang[$r->barang->nama_item] ?? null) {
                $this->f("stok-opname/{$o->id}/rincian/{$r->id}", ['r' => [['penyebab' => $k[1], 'qty' => $k[0], 'catatan' => $k[2] ?? null]]], $c, $kepala,
                    ['r' => [['foto' => $this->berkasContoh("{$o->nomor} {$r->barang->nama_item} {$k[1]}")]]]);
            }
        }
        $this->f("stok-opname/{$o->id}/ajukan", [], $c, $kepala);
        if ($sampai === 'selesai') {
            $this->f("stok-opname/{$o->id}/setujui", [], $c, $kepala);
        }

        return $o->fresh();
    }

    private function rencanaOpname(): void
    {
        $this->acara('2026-11-29 18:00', function () {
            $this->id['op1'] = $this->opname($this->gudang, $this->u['fajar'], ['Botol 30 ml', 'Botol 50 ml', 'Botol 100 ml', 'Sprayer', 'Fixative', 'Label Parfum'],
                ['Botol 50 ml' => [6, 'rusak', 'Retak di dalam kardus'], 'Fixative' => [25, 'susut', 'Menguap'], 'Sprayer' => [8, 'rusak', 'Tutup macet']], 'selesai', null, 3)->id;
        });
        $this->acara('2026-11-30 18:30', function () {
            $this->id['op2'] = $this->opname($this->medan, $this->u['rudi'], ['Ocean Breeze EDP 50 ml', 'Rose Musk EDP 50 ml', 'Rose Musk EDT 30 ml', 'Ocean Breeze EDP 30 ml'],
                ['Rose Musk EDP 50 ml' => [1, 'hilang', 'Tidak ada di rak'], 'Ocean Breeze EDP 30 ml' => [1, 'tester', 'Dibuka untuk tester'], 'Rose Musk EDT 30 ml' => [1, 'hilang', 'Selisih saat ganti shift']])->id;
        });
        $this->acara('2026-12-12 18:30', function () {
            $this->id['op3'] = $this->opname($this->medan, $this->u['maya'], ['Vanilla Oud EDP 50 ml', 'Vanilla Oud EDP 30 ml', 'Rose Musk EDP 30 ml'],
                ['Vanilla Oud EDP 30 ml' => [1, 'hilang', 'Tidak ditemukan'], 'Rose Musk EDP 30 ml' => [1, 'rusak', 'Pecah jatuh dari rak']])->id;
        });
        $this->acara('2026-12-14 18:30', fn () => $this->opname($this->binjai, $this->u['hendra'], ['Ocean Breeze EDP 50 ml', 'Rose Musk EDP 50 ml', 'Vanilla Oud EDP 50 ml'],
            ['Rose Musk EDP 50 ml' => [1, 'tester', 'Dijadikan tester']], 'selesai', $this->u['hendra']));
        $this->acara('2026-12-23 18:00', fn () => $this->opname($this->gudang, $this->u['fajar'], ['Box Parfum', 'Label Parfum', 'Alkohol 96%', 'Botol 30 ml'],
            ['Box Parfum' => [10, 'rusak', 'Penyok terkena air']], 'diajukan', $this->u['andika']));
        $this->acara('2026-12-24 08:15', fn () => $this->opname($this->medan, $this->u['rudi'], ['Amber Night EDP 30 ml', 'Amber Night EDP 50 ml', 'Ocean Breeze EDP 50 ml', 'Vanilla Oud EDP 50 ml'], [], 'hitung'));

        // stok rusak: diganti pemasok, dimusnahkan, sisanya masih ditahan
        $rusak = fn (int $opname, string $nama) => (int) DB::table('stok_rusak as r')->join('items as i', 'i.id', '=', 'r.item_id')->where('r.stok_opname_id', $opname)->where('i.nama_item', $nama)->value('r.id');
        $this->acara('2026-12-03 11:00', fn () => $this->f('stok-opname/rusak/' . $rusak($this->id['op1'], 'Botol 50 ml') . '/tindak',
            ['jenis' => 'pemasok_ganti', 'qty' => 4, 'supplier_id' => Supplier::where('kode_supplier', 'SUP-DEMO-02')->value('id'), 'catatan' => 'Diganti botol baru']));
        $this->acara('2026-12-04 11:00', fn () => $this->f('stok-opname/rusak/' . $rusak($this->id['op1'], 'Sprayer') . '/tindak',
            ['jenis' => 'pemasok_uang', 'qty' => 5, 'supplier_id' => Supplier::where('kode_supplier', 'SUP-DEMO-02')->value('id'), 'nominal' => 4000, 'kas_id' => $this->kas($this->gudang, 'tunai')->id, 'catatan' => 'Uang dikembalikan']));
        $this->acara('2026-12-15 11:00', fn () => $this->f('stok-opname/rusak/' . $rusak($this->id['op3'], 'Rose Musk EDP 30 ml') . '/tindak',
            ['jenis' => 'musnahkan', 'qty' => 1, 'catatan' => 'Botol pecah'], $this->medan, null, ['foto' => $this->berkasContoh('Pemusnahan Rose Musk EDP 30 ml')]));

        // ganti rugi karyawan: potong gaji, tunai lunas, masih berjalan
        $rinci = fn (int $opname, string $nama) => (int) DB::table('stok_opname_rincian as x')->join('stok_opname_item as t', 't.id', '=', 'x.stok_opname_item_id')->join('items as i', 'i.id', '=', 't.item_id')
            ->where('t.stok_opname_id', $opname)->where('i.nama_item', $nama)->where('x.penyebab', 'hilang')->value('x.id');
        $bebankan = fn (int $id, string $siapa, string $cara, int $bulan, int $nilai) => $this->f("stok-opname/ganti-rugi/rincian/{$id}", ['karyawan_id' => $this->k[$siapa]->id, 'nilai' => $nilai,
            'alasan' => 'Hilang saat bertugas, disepakati bersama', 'cara' => $cara, 'cicilan_bulan' => $bulan, 'catatan' => self::CATATAN], $this->medan);
        $this->acara('2026-11-30 19:30', function () use ($rinci, $bebankan) {
            $bebankan($rinci($this->id['op2'], 'Rose Musk EDP 50 ml'), 'rudi', 'potong_gaji', 2, 60000);
            $bebankan($rinci($this->id['op2'], 'Rose Musk EDT 30 ml'), 'rudi', 'tunai', 1, 25000);
            $this->f('stok-opname/ganti-rugi/' . $this->idTerakhir('ganti_rugi_stok') . '/tunai', ['jumlah' => 25000, 'kas_id' => $this->kas($this->medan, 'tunai')->id], $this->medan);
        });
        $this->acara('2026-12-13 10:00', fn () => $bebankan($rinci($this->id['op3'], 'Vanilla Oud EDP 30 ml'), 'maya', 'potong_gaji', 1, 30000));
    }

    // ───────────────────────────── 10. toko online ─────────────────────────────

    private function m(int $n): MemberAkun
    {
        return MemberAkun::where('member_id', 9000000 + $n)->firstOrFail();
    }

    private function sebagaiGudang(): User
    {
        Auth::guard('web')->setUser($this->u['andika']->fresh());

        return $this->u['andika']->fresh();
    }

    /** @param array<string,int> $isi nama produk online => qty */
    private function pesan(string $kunci, int $member, array $isi, string $bayar, string $ambil = 'ambil', string $sumber = 'gudang', ?string $catatan = null): PesananOnline
    {
        $m = $this->m($member);
        $p = app(PesananOnlineService::class)->buat($m, ['sumber' => $sumber, 'cara_ambil' => $ambil, 'cara_bayar' => $bayar, 'catatan' => $catatan,
            'kirim_nama' => $m->nama, 'kirim_hp' => '0812-0000-03' . str_pad((string) $member, 2, '0', STR_PAD_LEFT), 'kirim_alamat' => 'Jl. Contoh No. ' . ($member * 7) . ', Medan',
            'item' => collect($isi)->map(fn ($q, $nama) => ['produk_online_id' => ProdukOnline::where('nama_tampil', $nama)->value('id'), 'qty' => $q])->values()->all()]);
        $this->id["onl_{$kunci}"] = $p->id;

        return $p;
    }

    private function onl(string $kunci): PesananOnline
    {
        return PesananOnline::findOrFail($this->id["onl_{$kunci}"]);
    }

    private function bayarOnline(string $kunci, bool $terima = true, User|MemberAkun|null $penjual = null): void
    {
        $s = app(PesananOnlineService::class);
        $p = $this->onl($kunci);
        $b = $s->unggahBukti($p, MemberAkun::where('member_id', $p->member_id)->firstOrFail(), $this->gambarContoh("Transfer {$p->nomor} Rp {$p->sisa_bayar}"));
        $terima && $s->terimaBukti($b, $penjual ?? $this->sebagaiGudang());
    }

    private function rencanaOnline(): void
    {
        $s = fn () => app(PesananOnlineService::class);
        $this->acara('2026-11-14 13:00', function () {
            foreach ([[1, 'Ratna Dewi (Contoh)', 'DEMO-B90-01', 27, 'SUPPLIER', null], [2, 'Bambang Irawan (Contoh)', 'DEMO-B90-01-01', 21, 'DISTRIBUTOR', 1], [3, 'Lestari Ningsih (Contoh)', 'DEMO-B90-01-02', 21, 'DISTRIBUTOR', 1],
                [4, 'Putri Amelia (Contoh)', 'DEMO-B90-01-01-01', 24, 'RESELLER', 2], [5, 'Dimas Aditya (Contoh)', 'DEMO-B90-01-01-02', 24, 'RESELLER', 2]] as [$n, $nama, $no, $jid, $jab, $up]) {
                MemberAkun::updateOrCreate(['member_id' => 9000000 + $n], ['nama' => $nama, 'no_id' => $no, 'no_member' => 'BP-DEMO' . $n, 'jabatan_id' => $jid, 'jabatan' => $jab,
                    'parent_member_id' => $up ? 9000000 + $up : null, 'upline_member_id' => $up ? 9000000 + $up : null, 'cabang' => 'MDN', 'aktif' => true, 'diperbarui_at' => now()]);
            }
            TokoOnlineRekening::create(['cabang_id' => $this->gudang->id, 'bank' => 'Mandiri', 'nomor' => '0000000001', 'atas_nama' => 'BABA PARFUME (rekening contoh)', 'aktif' => true]);
            TokoOnlineRekening::create(['member_id' => 9000002, 'bank' => 'BRI', 'nomor' => '0000000002', 'atas_nama' => 'Bambang Irawan (contoh)', 'aktif' => true]);
            foreach ([[27, 5000000, 30], [24, 500000, 7]] as [$j, $batas, $tempo]) {
                AturanTagihan::firstOrCreate(['cakupan' => 'jabatan', 'jabatan_id' => $j, 'aktif' => true], ['batas_nominal' => $batas, 'tempo_hari' => $tempo, 'catatan' => 'Data contoh']);
            }
            foreach ([27, 21] as $j) {
                AturanSumber::firstOrCreate(['cakupan' => 'jabatan', 'jabatan_id' => $j, 'aktif' => true], ['boleh_gudang' => true, 'boleh_upline' => true, 'catatan' => 'Data contoh']);
            }
        });
        $produk = function (string $nama, string $kategori, array $harga) {
            $p = ProdukOnline::firstOrCreate(['item_id' => $this->barang($nama)->id], ['nama_tampil' => $nama, 'kategori' => $kategori, 'aktif' => true, 'deskripsi' => 'Data contoh — ' . $nama]);
            foreach ([['tetap', null], ['gudang', null], ['jabatan', 27], ['jabatan', 21], ['jabatan', 24]] as $i => [$jenis, $jab]) {
                ProdukOnlineHarga::firstOrCreate(['produk_online_id' => $p->id, 'jenis' => $jenis, 'jabatan_id' => $jab], ['harga' => $harga[$i]]);
            }
        };
        $this->acara('2026-11-25 13:00', function () use ($produk) {
            foreach (ProdukOnline::all() as $p) { // 3 produk 50 ml yang sudah ada → tambah harga Supplier
                ProdukOnlineHarga::firstOrCreate(['produk_online_id' => $p->id, 'jenis' => 'jabatan', 'jabatan_id' => 27], ['harga' => 100000]);
            }
            $produk('Ocean Breeze EDP 30 ml', 'Unisex', [95000, 85000, 62000, 68000, 78000]);
        });
        $this->acara('2026-12-16 15:00', fn () => $produk('Amber Night EDP 50 ml', 'Pria', [155000, 140000, 102000, 113000, 128000]));

        // A. Supplier — dikirim, transfer, selesai
        $this->acara('2026-11-26 13:10', fn () => $this->pesan('a', 1, ['Ocean Breeze EDP 50 ml' => 6, 'Ocean Breeze EDP 30 ml' => 4], 'transfer', 'kirim'));
        $this->acara('2026-11-26 14:00', fn () => $s()->aturOngkir($this->onl('a'), 35000, $this->sebagaiGudang()));
        $this->acara('2026-11-26 19:00', fn () => $this->bayarOnline('a'));
        $this->acara('2026-11-27 09:00', fn () => $s()->keluarkan($this->onl('a'), $this->sebagaiGudang(), 'JNE', 'CONTOH0001'));
        $this->acara('2026-11-28 17:00', fn () => $s()->terimaMember($this->onl('a'), $this->m(1)));
        // B. Distributor — tagihan, ambil sendiri, dilunasi kemudian
        $this->acara('2026-12-02 10:10', fn () => $this->pesan('b', 2, ['Vanilla Oud EDP 50 ml' => 5, 'Rose Musk EDP 50 ml' => 4], 'tagihan'));
        $this->acara('2026-12-02 15:00', fn () => $s()->keluarkan($this->onl('b'), $this->sebagaiGudang()));
        $this->acara('2026-12-02 17:00', fn () => $s()->sudahDiambil($this->onl('b'), $this->sebagaiGudang()));
        $this->acara('2026-12-14 09:00', fn () => $this->bayarOnline('b'));
        // pesanan besar menjelang akhir tahun
        foreach (['n' => ['2026-12-03', 1, ['Vanilla Oud EDP 50 ml' => 15, 'Rose Musk EDP 50 ml' => 15]], 'o' => ['2026-12-09', 3, ['Vanilla Oud EDP 50 ml' => 12, 'Rose Musk EDP 50 ml' => 12]]] as $k => [$tgl, $n, $isi]) {
            $this->acara("{$tgl} 09:10", fn () => $this->pesan($k, $n, $isi, 'transfer'));
            $this->acara("{$tgl} 10:10", fn () => $this->bayarOnline($k));
            $this->acara("{$tgl} 13:00", fn () => $s()->keluarkan($this->onl($k), $this->sebagaiGudang()));
            $this->acara("{$tgl} 17:00", fn () => $s()->terimaMember($this->onl($k), $this->m($n)));
        }
        // C. Distributor lain — transfer, diretur sebagian
        $this->acara('2026-12-04 10:00', fn () => $this->pesan('c', 3, ['Rose Musk EDP 50 ml' => 4, 'Ocean Breeze EDP 30 ml' => 3], 'transfer'));
        $this->acara('2026-12-04 12:00', fn () => $this->bayarOnline('c'));
        $this->acara('2026-12-04 15:00', fn () => $s()->keluarkan($this->onl('c'), $this->sebagaiGudang()));
        $this->acara('2026-12-04 17:00', fn () => $s()->terimaMember($this->onl('c'), $this->m(3)));
        $retur = function (string $kunci, int $n, int $qty, string $alasan) {
            $p = $this->onl($kunci);
            $this->id["rtr_{$kunci}"] = app(ReturOnlineService::class)->ajukan($p, $this->m($n), ['alasan' => $alasan, 'item' => [['id' => $p->item()->orderBy('id')->value('id'), 'qty' => $qty]]],
                $this->gambarContoh("Retur {$p->nomor}"))->id;
        };
        $this->acara('2026-12-06 10:00', fn () => $retur('c', 3, 1, 'Botol bocor saat dibuka'));
        $this->acara('2026-12-07 10:00', fn () => app(ReturOnlineService::class)->setujui(\App\Models\ReturOnline::find($this->id['rtr_c']), $this->sebagaiGudang(), 'transfer', 'Barang sudah diterima gudang'));
        // D–E. Reseller belanja ke upline (stok Distributor)
        $this->acara('2026-12-05 11:00', fn () => $this->pesan('d', 4, ['Vanilla Oud EDP 50 ml' => 2], 'tunai', 'ambil', 'upline'));
        $this->acara('2026-12-05 13:00', function () use ($s) {
            $s()->terimaTunai($this->onl('d'), $this->m(2));
            $s()->keluarkan($this->onl('d'), $this->m(2));
        });
        $this->acara('2026-12-05 18:00', fn () => $s()->terimaMember($this->onl('d'), $this->m(4)));
        $this->acara('2026-12-11 11:00', fn () => $this->pesan('e', 5, ['Rose Musk EDP 50 ml' => 1], 'transfer', 'ambil', 'upline'));
        $this->acara('2026-12-11 12:00', fn () => $this->bayarOnline('e', true, $this->m(2)));
        $this->acara('2026-12-11 15:00', fn () => $s()->keluarkan($this->onl('e'), $this->m(2)));
        $this->acara('2026-12-11 18:00', fn () => $s()->terimaMember($this->onl('e'), $this->m(5)));
        // F. dibatalkan pembeli
        $this->acara('2026-12-08 09:00', fn () => $this->pesan('f', 5, ['Ocean Breeze EDP 30 ml' => 1], 'transfer'));
        $this->acara('2026-12-08 10:00', fn () => $s()->batalMember($this->onl('f'), $this->m(5), 'Salah pilih ukuran'));
        // G. Supplier pesanan kedua — diterima, retur diajukan (menunggu putusan) + H. retur ditolak
        $this->acara('2026-12-17 10:00', fn () => $this->pesan('g', 1, ['Amber Night EDP 50 ml' => 6], 'tagihan'));
        $this->acara('2026-12-17 13:00', fn () => $s()->keluarkan($this->onl('g'), $this->sebagaiGudang()));
        $this->acara('2026-12-19 10:00', fn () => $s()->sudahDiambil($this->onl('g'), $this->sebagaiGudang()));
        $this->acara('2026-12-23 09:00', fn () => $retur('g', 1, 1, 'Segel box sobek'));
        $this->acara('2026-12-18 10:00', fn () => $this->pesan('h', 3, ['Amber Night EDP 50 ml' => 2], 'transfer'));
        $this->acara('2026-12-18 11:00', fn () => $this->bayarOnline('h'));
        $this->acara('2026-12-18 14:00', fn () => $s()->keluarkan($this->onl('h'), $this->sebagaiGudang()));
        $this->acara('2026-12-18 17:00', fn () => $s()->terimaMember($this->onl('h'), $this->m(3)));
        $this->acara('2026-12-20 10:00', fn () => $retur('h', 3, 1, 'Ternyata tidak suka aromanya'));
        $this->acara('2026-12-21 10:00', fn () => app(ReturOnlineService::class)->tolak(\App\Models\ReturOnline::find($this->id['rtr_h']), $this->sebagaiGudang(), 'Segel sudah dibuka dan barang tidak cacat'));
        // keadaan berjalan saat demo: menunggu ongkir / bayar / cek bukti / disiapkan / dikirim
        $this->acara('2026-12-22 10:00', fn () => $this->pesan('i', 2, ['Ocean Breeze EDP 30 ml' => 4], 'transfer', 'kirim'));
        $this->acara('2026-12-22 11:00', fn () => $s()->aturOngkir($this->onl('i'), 18000, $this->sebagaiGudang()));
        $this->acara('2026-12-22 13:00', fn () => $this->bayarOnline('i'));
        $this->acara('2026-12-23 09:30', fn () => $s()->keluarkan($this->onl('i'), $this->sebagaiGudang(), 'J&T', 'CONTOH0002'));
        $this->acara('2026-12-23 10:30', fn () => $this->pesan('j', 3, ['Ocean Breeze EDP 50 ml' => 3], 'tagihan', 'ambil', 'gudang', 'Diambil sore'));
        $this->acara('2026-12-23 13:00', fn () => $this->pesan('k', 1, ['Ocean Breeze EDP 50 ml' => 4], 'transfer'));
        $this->acara('2026-12-23 16:00', fn () => $this->bayarOnline('k', false));
        $this->acara('2026-12-24 08:20', fn () => $this->pesan('l', 4, ['Ocean Breeze EDP 30 ml' => 2], 'transfer'));
        $this->acara('2026-12-24 08:40', fn () => $this->pesan('m', 5, ['Ocean Breeze EDP 30 ml' => 1, 'Amber Night EDP 50 ml' => 1], 'transfer', 'kirim'));

        // kasir & opname member (Toko Saya)
        $jual = fn (int $n, string $nama, int $qty, int $harga, string $bayar, string $pembeli) => app(KasirMemberService::class)->jual($this->m($n), ['bayar' => $bayar, 'pelanggan_nama' => $pembeli,
            'item' => [['item_id' => $this->barang($nama)->id, 'qty' => $qty, 'harga' => $harga]], 'diterima' => $bayar === 'tunai' ? $qty * $harga : null]);
        $this->acara('2026-11-30 12:00', fn () => $jual(1, 'Ocean Breeze EDP 50 ml', 2, 150000, 'tunai', 'Ibu Rina'));
        $this->acara('2026-12-06 16:00', fn () => $jual(4, 'Vanilla Oud EDP 50 ml', 1, 160000, 'qris', 'Kak Tia'));
        $this->acara('2026-12-09 16:00', fn () => $jual(2, 'Rose Musk EDP 50 ml', 1, 155000, 'transfer', 'Pak Danu'));
        $this->acara('2026-12-19 16:00', fn () => $jual(3, 'Amber Night EDP 50 ml', 1, 165000, 'tunai', 'Bu Lia'));
        foreach (['2026-12-01' => [1, 'Ocean Breeze EDP 50 ml', 'tester'], '2026-12-12' => [2, 'Vanilla Oud EDP 50 ml', 'rusak'], '2026-12-20' => [3, 'Ocean Breeze EDP 30 ml', 'hilang']] as $tgl => [$n, $nama, $sebab]) {
            $this->acara("{$tgl} 20:00", function () use ($n, $nama, $sebab) {
                $i = $this->barang($nama);
                $ada = (int) DB::table('stok_member')->where('member_id', 9000000 + $n)->where('item_id', $i->id)->value('qty');
                app(OpnameMemberService::class)->simpan($this->m($n), ['catatan' => 'Hitung stok bulanan', 'item' => [['item_id' => $i->id, 'fisik' => $ada - 1, 'penyebab' => $sebab]]]);
            });
        }
    }

    // ───────────────────────────── 11. loyalty ─────────────────────────────

    private function rencanaLoyalty(): void
    {
        $this->acara('2026-11-19 13:00', function () {
            foreach ([
                ['Belanja Rp 500.000 Gratis Parfum 30 ml', 'auto_track', 500000, 'orders.total_bayar', 'Parfum 30 ml pilihan'],
                ['5 Kali Belanja Diskon Rp 50.000', 'auto_track', 5, 'orders.count', 'Voucher Rp 50.000'],
                ['Posting Instagram BABA', 'event_based', null, 'orders.count', 'Isi ulang 10 ml gratis'],
            ] as [$nama, $tipe, $target, $sumber, $hadiah]) {
                $this->f('loyalty-program', ['nama' => $nama, 'tipe_program' => $tipe, 'deskripsi' => self::CATATAN, 'target_qty_kg' => $target, 'tipe_item' => 'penjualan', 'sumber_data' => $sumber,
                    'periode_mulai' => '2026-11-15', 'periode_akhir' => '2027-01-31', 'hadiah' => $hadiah, 'nominal_voucher' => str_contains($hadiah, 'Voucher') ? 50000 : null, 'berulang' => 0, 'status' => 'aktif']);
            }
        });
        foreach (['2026-12-06' => [1, 'issued'], '2026-12-13' => [3, 'approve'], '2026-12-18' => [5, 'reject'], '2026-12-22' => [2, null]] as $tgl => [$pel, $aksi]) {
            $this->acara("{$tgl} 13:30", function () use ($pel, $aksi) {
                $this->f('loyalty-klaim', ['loyalty_program_id' => LoyaltyProgram::where('tipe_program', 'event_based')->latest('id')->value('id'),
                    'pelanggan_id' => Pelanggan::where('kode_pelanggan', 'PLG-DEMO-0' . $pel)->value('id'), 'bukti_catatan' => 'Posting foto parfum'], $this->medan, null,
                    ['bukti_file' => $this->berkasContoh("Posting Instagram pelanggan {$pel}")]);
                $id = LoyaltyKlaim::latest('id')->value('id');
                if ($aksi === 'reject') {
                    $this->f("loyalty-klaim/{$id}/reject", ['alasan' => 'Akun Instagram tidak bisa dibuka', 'catatan' => 'Akun Instagram tidak bisa dibuka', 'rejected_reason' => 'Akun Instagram tidak bisa dibuka'], $this->medan);
                } elseif ($aksi) {
                    $this->f("loyalty-klaim/{$id}/approve", ['nominal_voucher' => 30000], $this->medan);
                    $aksi === 'issued' && $this->f("loyalty-klaim/{$id}/issued", [], $this->medan);
                }
            });
        }
        $this->acara('2026-12-24 08:05', fn () => app(\App\Services\LoyaltyService::class)->cekPencapaianBaru());
    }

    // ───────────────────────────── 12. tutup buku ─────────────────────────────

    private function rencanaTutupBuku(): void
    {
        $harian = fn (string $tgl, Cabang $c, int $selisih = 0) => $this->acara("{$tgl} 22:30", function () use ($tgl, $c, $selisih) {
            $fisik = Kas::where('cabang_id', $c->id)->where('tipe_kas', 'tunai')->where('is_active', true)->pluck('saldo_sekarang', 'id')->map(fn ($s) => max(0, (float) $s + $selisih))->all();
            $this->f('keuangan/closing/harian', ['cabang_id' => $c->id, 'tanggal' => $tgl, 'fisik' => $fisik, 'catatan' => $selisih ? 'Selisih uang kembalian' : 'Cocok'], $c);
        });
        $harian('2026-12-19', $this->medan);
        $harian('2026-12-21', $this->medan, -2000);
        $harian('2026-12-22', $this->medan);
        $harian('2026-12-22', $this->gudang);
        $this->acara('2026-12-02 22:00', function () { // tutup buku November
            foreach ([$this->gudang, $this->medan, $this->binjai] as $c) {
                $this->f('keuangan/closing/bulanan', ['cabang_id' => $c->id, 'bulan' => '2026-11', 'catatan' => 'Tutup buku November'], $c);
            }
            $this->f('keuangan/closing/bulanan', ['cabang_id' => 'semua', 'bulan' => '2026-11', 'catatan' => 'Tutup buku November seluruh BABA']);
        });
    }

    /** Modal Owner di Neraca = nilai kas, stok, dan aset yang sudah ada sejak awal (diisi lewat pengaturan Neraca seperti Owner melakukannya). */
    private function modalAwal(): void
    {
        $n = app(\App\Services\NeracaService::class)->hitungNeraca(now(), null);
        $modal = (float) \App\Models\NeracaSetting::getSetting()->modal_owner + (float) $n['selisih'];
        $this->f('laporan/neraca/setting', ['modal_owner' => round($modal, 2), 'catatan' => 'Kas, stok, dan aset awal. ' . self::CATATAN], null, null, [], 'PUT');
    }

    /** Nomor TRX dibuat aplikasi dari tanggal komputer (hari pengisian) → samakan dengan tanggal transaksinya. */
    private function rapikanNomor(): void
    {
        // Tambah Kas memakai tanggal hari ini (date()), bukan jam yang dimundurkan → modal awal ikut tanggal kasnya dibuat
        DB::table('transaksi_keuangans')->where('kategori', 'saldo_awal')->where('referensi_type', 'kas')->whereDate('tanggal_transaksi', date('Y-m-d'))->update(['tanggal_transaksi' => DB::raw('DATE(created_at)')]);
        $awal = 'TRX-' . date('Ymd') . '-';
        $urut = [];
        foreach (DB::table('transaksi_keuangans')->where('nomor_transaksi', 'like', $awal . '%')->whereDate('tanggal_transaksi', '!=', date('Y-m-d'))->orderBy('id')->get(['id', 'tanggal_transaksi']) as $t) {
            $h = Carbon::parse($t->tanggal_transaksi)->format('Ymd');
            $urut[$h] ??= (int) DB::table('transaksi_keuangans')->where('nomor_transaksi', 'like', "TRX-{$h}-%")->count();
            DB::table('transaksi_keuangans')->where('id', $t->id)->update(['nomor_transaksi' => "TRX-{$h}-" . str_pad((string) (++$urut[$h]), 4, '0', STR_PAD_LEFT)]);
        }
    }
}
