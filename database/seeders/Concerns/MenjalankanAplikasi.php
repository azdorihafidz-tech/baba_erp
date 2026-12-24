<?php

namespace Database\Seeders\Concerns;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Menjalankan formulir aplikasi yang asli dari dalam seeder (rute → controller → layanan), sebagai pengguna tertentu dan pada
 * tanggal tertentu. Dipakai data demo supaya stok, kas, jurnal, dan laporan bergerak persis seperti dipakai orang.
 */
trait MenjalankanAplikasi
{
    /** Siapkan sesi di memori & lewati token formulir (hanya di dalam proses seeder ini). */
    protected function siapkanAplikasi(): void
    {
        config(['session.driver' => 'array', 'queue.default' => 'sync', 'broadcasting.default' => 'log', 'mail.default' => 'log']);
        $lewat = new class {
            public function handle($request, $next)
            {
                return $next($request);
            }
        };
        foreach ([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            \App\Http\Middleware\VerifyCsrfToken::class, \Illuminate\Routing\Middleware\ThrottleRequests::class] as $kelas) {
            app()->instance($kelas, $lewat);
        }
    }

    protected function pada(string $tanggal, string $jam = '09:00'): void
    {
        Carbon::setTestNow(Carbon::parse("{$tanggal} {$jam}"));
        \Carbon\CarbonImmutable::setTestNow(Carbon::parse("{$tanggal} {$jam}"));
    }

    /**
     * Kirim satu formulir. Gagal (validasi, ditolak aplikasi, galat) → berhenti dengan pesannya.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $file
     */
    protected function kirimForm(User $oleh, string $uri, array $data = [], ?int $cabangId = null, string $method = 'POST', array $file = [], bool $json = false): \Symfony\Component\HttpFoundation\Response
    {
        Auth::guard('web')->setUser($oleh->fresh());
        app('session')->flush();
        app('session')->put('active_cabang_id', $cabangId ?? $oleh->defaultCabangId());
        $req = Request::create(rtrim((string) config('app.url'), '/') . '/' . ltrim($uri, '/'), $method, $data, [], $file, $json ? ['HTTP_ACCEPT' => 'application/json'] : []);
        $res = app(Kernel::class)->handle($req);

        $galat = session('error') ?? session('warning');
        if ($e = session('errors')) {
            $galat = implode(' ', $e->all());
        }
        if ($res->getStatusCode() >= 400) {
            $galat = 'HTTP ' . $res->getStatusCode() . ' ' . ($json ? mb_substr((string) $res->getContent(), 0, 400) : ($res->exception?->getMessage() ?? ''));
        }
        if ($galat) {
            throw new \RuntimeException("Data demo berhenti di {$method} {$uri} (" . now()->format('d/m/Y') . ", {$oleh->name}): {$galat}");
        }

        return $res;
    }

    /** Gambar kecil bertulisan (bukti transfer / foto contoh) — setiap gambar berbeda isinya. */
    protected function gambarContoh(string $teks): string
    {
        $g = imagecreatetruecolor(480, 320);
        imagefill($g, 0, 0, imagecolorallocate($g, 246, 244, 239));
        imagefilledrectangle($g, 0, 0, 480, 56, imagecolorallocate($g, 20, 20, 20));
        imagestring($g, 5, 16, 20, 'DATA CONTOH - BABA PARFUME', imagecolorallocate($g, 230, 180, 34));
        foreach (str_split($teks, 48) as $i => $baris) {
            imagestring($g, 5, 16, 90 + $i * 24, $baris, imagecolorallocate($g, 20, 20, 20));
        }
        imagestring($g, 3, 16, 290, 'Bukan bukti sungguhan', imagecolorallocate($g, 120, 120, 120));
        ob_start();
        imagepng($g);
        imagedestroy($g);

        return (string) ob_get_clean();
    }

    protected function berkasContoh(string $teks): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'demo') . '.png';
        file_put_contents($path, $this->gambarContoh($teks));

        return new UploadedFile($path, 'contoh.png', 'image/png', null, true);
    }

    protected function idTerakhir(string $tabel): int
    {
        return (int) DB::table($tabel)->max('id');
    }
}
