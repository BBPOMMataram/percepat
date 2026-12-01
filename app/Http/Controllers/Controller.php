<?php

namespace App\Http\Controllers;

use App\Models\Permintaan;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;

    /**
     * Helper pengiriman notifikasi ke portal pusat (Auth-BPOM -> In-App, Web Push, & Telegram)
     */
    protected function sendCentralNotification(array $payload): void
    {
        $authUrl = env('BACKEND_URL_AUTH');
        if (!$authUrl) {
            $isProd = (isset($_SERVER['HTTP_HOST']) && str_contains($_SERVER['HTTP_HOST'], 'bbpommataram.id')) ||
                      (env('APP_URL') && str_contains(env('APP_URL'), 'bbpommataram.id'));
            $authUrl = $isProd ? 'https://auth.bbpommataram.id' : 'http://localhost:8000';
        }

        try {
            $response = Http::timeout(5)
                ->post(rtrim($authUrl, '/') . '/api/notifications', $payload);
            if ($response->successful()) {
                return;
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal kirim notifikasi pusat PERCEPAT via HTTP: ' . $e->getMessage());
        }

        // Fallback: Simpan langsung ke tabel bbpo_auth.central_notifications jika 1 server MySQL
        try {
            DB::table('bbpo_auth.central_notifications')->insert([
                'target_user_id' => $payload['target_user_id'] ?? null,
                'module' => $payload['module'] ?? 'percepat',
                'title' => $payload['title'] ?? 'Pemberitahuan',
                'message' => $payload['message'] ?? '',
                'action_url' => $payload['action_url'] ?? null,
                'icon' => $payload['icon'] ?? 'solar:bell-bing-bold',
                'type' => $payload['type'] ?? 'info',
                'target_group_jabatan' => $payload['target_group_jabatan'] ?? null,
                'target_role' => $payload['target_role'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $dbErr) {
            Log::warning('Gagal simpan notifikasi fallback DB PERCEPAT: ' . $dbErr->getMessage());
        }
    }

    /**
     * Pemetaan jenis permintaan ke label tampilan & slug URL frontend.
     */
    protected function resolvePermintaanMeta(?string $jenis): array
    {
        $norm = strtolower(trim((string) $jenis));
        return match (true) {
            str_contains($norm, 'reagen') => ['label' => 'Reagen', 'slug' => 'reagen'],
            str_contains($norm, 'baku') => ['label' => 'Baku Pembanding', 'slug' => 'baku-pembanding'],
            str_contains($norm, 'suku') => ['label' => 'Suku Cadang', 'slug' => 'suku-cadang'],
            str_contains($norm, 'perlengkapan') => ['label' => 'Perlengkapan Kebersihan', 'slug' => 'perlengkapan-kebersihan'],
            default => ['label' => 'ATK', 'slug' => 'atk'],
        };
    }

    /**
     * Tahap 1: Notifikasi ke Ketua Tim saat pemohon membuat / memperbarui permintaan.
     */
    protected function notifyPermintaanSubmitted(Permintaan $permintaan, ?string $katimExternalId = null, ?string $pemohonName = null, bool $isUpdate = false): void
    {
        $permintaan->loadMissing(['peminta', 'katim']);
        $targetKatimId = $katimExternalId ?: $permintaan->katim?->external_user_id;
        if (empty($targetKatimId)) {
            return;
        }

        $meta = $this->resolvePermintaanMeta($permintaan->jenis);
        $namaPemohon = $pemohonName ?: ($permintaan->peminta?->name ?: 'Pegawai');
        $bidang = $permintaan->bidang_name_auth_external ? " ({$permintaan->bidang_name_auth_external})" : '';
        $actionWord = $isUpdate ? 'memperbarui' : 'mengajukan';

        $this->sendCentralNotification([
            'module' => 'percepat',
            'title' => ($isUpdate ? 'Pembaruan Permintaan ' : 'Permintaan ') . $meta['label'] . ' Baru',
            'message' => "{$namaPemohon}{$bidang} {$actionWord} permintaan {$meta['label']}. Silakan lakukan verifikasi sebagai Ketua Tim.",
            'action_url' => '/percepat-new/verif/' . $meta['slug'],
            'icon' => 'solar:clipboard-list-bold',
            'type' => 'info',
            'target_user_id' => (string) $targetKatimId,
        ]);
    }

    /**
     * Tahap 2: Notifikasi ke Kabag TU saat Ketua Tim selesai memverifikasi.
     */
    protected function notifyVerifKatim(Permintaan $permintaan): void
    {
        $permintaan->loadMissing(['peminta', 'katim']);
        $meta = $this->resolvePermintaanMeta($permintaan->jenis);
        $namaPemohon = $permintaan->peminta?->name ?: 'Pegawai';
        $namaKatim = $permintaan->katim?->name ?: 'Ketua Tim';

        $this->sendCentralNotification([
            'module' => 'percepat',
            'title' => "Menunggu Persetujuan KaTU - {$meta['label']}",
            'message' => "Permintaan {$meta['label']} dari {$namaPemohon} telah diverifikasi oleh {$namaKatim} dan menunggu persetujuan Kepala Bagian Tata Usaha.",
            'action_url' => '/percepat-new/verif/' . $meta['slug'],
            'icon' => 'solar:shield-check-bold',
            'type' => 'info',
            'target_group_jabatan' => 'katu',
        ]);
    }

    /**
     * Tahap 3: Notifikasi ke PIC / Petugas Gudang PERCEPAT saat Kabag TU menyetujui.
     */
    protected function notifyVerifKabagtu(Permintaan $permintaan): void
    {
        $permintaan->loadMissing(['peminta']);
        $meta = $this->resolvePermintaanMeta($permintaan->jenis);
        $namaPemohon = $permintaan->peminta?->name ?: 'Pegawai';

        $this->sendCentralNotification([
            'module' => 'percepat',
            'title' => "Permintaan {$meta['label']} Siap Diserahkan",
            'message' => "Permintaan {$meta['label']} dari {$namaPemohon} telah disetujui Kabag TU. Silakan proses realisasi & penyerahan barang.",
            'action_url' => '/percepat-new/verif/' . $meta['slug'],
            'icon' => 'solar:box-bold',
            'type' => 'info',
            'target_role' => 'pic',
        ]);
    }

    /**
     * Tahap 4: Notifikasi ke Pemohon saat Petugas Gudang merealisasikan & menyerahkan barang.
     */
    protected function notifyVerifPetugas(Permintaan $permintaan): void
    {
        $permintaan->loadMissing(['peminta']);
        $pemohonExtId = $permintaan->peminta?->external_user_id;
        if (empty($pemohonExtId)) {
            return;
        }

        $meta = $this->resolvePermintaanMeta($permintaan->jenis);

        $this->sendCentralNotification([
            'module' => 'percepat',
            'title' => "Permintaan {$meta['label']} Telah Diserahkan",
            'message' => "Permintaan {$meta['label']} Anda telah direalisasikan dan diserahkan oleh Petugas Gudang.",
            'action_url' => '/percepat-new/permintaan/' . $meta['slug'],
            'icon' => 'solar:verified-check-bold',
            'type' => 'success',
            'target_user_id' => (string) $pemohonExtId,
        ]);
    }

    /**
     * Cache daftar user Auth-BPOM per request agar tidak memanggil API berulang saat cetak PDF.
     */
    private static ?array $authUsersCache = null;

    /**
     * Tentukan base URL server Auth-BPOM secara aman (kompatibel dengan config:cache).
     */
    protected function resolveAuthBaseUrl(): string
    {
        $authUrl = env('BACKEND_URL_AUTH');
        if (!$authUrl) {
            $host = (string) (request()?->getHost() ?: ($_SERVER['HTTP_HOST'] ?? ''));
            $appUrl = (string) (config('app.url') ?: env('APP_URL', ''));
            $isProd = str_contains($host, 'bbpommataram.id') || str_contains($appUrl, 'bbpommataram.id');
            $authUrl = $isProd ? 'https://auth.bbpommataram.id' : 'http://localhost:8000';
        }
        return rtrim($authUrl, '/');
    }

    /**
     * Resolusi gambar tanda tangan untuk PDF SPB/SBBK (DomPDF).
     * 1. Cek file lokal di storage PERCEPAT (kompatibel TTD lama).
     * 2. Ambil signature_path dari Auth-BPOM via HTTP API (JWT bearer token -> /api/get-user-by-id & /api/get-all-users).
     * 3. Fallback ke query lintas DB (bbpo_auth.users) jika tersedia.
     * 4. Unduh gambar TTD dan ubah menjadi Base64 Data URI agar 100% stabil di DomPDF.
     * 5. Kembalikan null jika memang belum punya TTD (hindari ikon broken image).
     */
    protected function resolvePdfSignature($model): ?string
    {
        if (!$model) {
            return null;
        }

        // 1. Cek TTD lokal di PERCEPAT
        $localSig = method_exists($model, 'getRawOriginal')
            ? $model->getRawOriginal('signature')
            : ($model->signature ?? null);

        if (is_string($localSig) && trim($localSig) !== '') {
            $cleanLocal = ltrim(trim($localSig), '/');
            $cleanLocal = preg_replace('#^storage/#', '', $cleanLocal);
            $localPath = public_path('storage/' . $cleanLocal);
            if (file_exists($localPath) && is_file($localPath)) {
                return $localPath;
            }
        }

        $authUrl = $this->resolveAuthBaseUrl();
        $extId = trim((string) ($model->external_user_id ?? ''));
        $email = trim((string) ($model->email ?? ''));
        $name  = trim((string) ($model->name ?? ''));
        $authSigPath = null;

        // 2. Ambil signature_path terbaru dari Auth-BPOM via HTTP API (memakai JWT cookie access_token / bearer token)
        $jwtToken = request()?->cookie('access_token') ?: request()?->bearerToken();
        if ($jwtToken) {
            $authHeaders = ['Cookie' => 'access_token=' . $jwtToken];

            // 2a. Lookup langsung via external_user_id
            if ($extId !== '') {
                try {
                    $userResp = Http::withoutVerifying()
                        ->withToken($jwtToken)
                        ->withHeaders($authHeaders)
                        ->timeout(5)
                        ->get($authUrl . '/api/get-user-by-id/' . urlencode($extId));

                    if ($userResp->successful()) {
                        $userData = $userResp->json();
                        if (is_array($userData) && !empty($userData['signature_path'])) {
                            $authSigPath = (string) $userData['signature_path'];
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('Gagal lookup user Auth-BPOM via get-user-by-id: ' . $e->getMessage());
                }
            }

            // 2b. Fallback lookup via daftar user Auth-BPOM (cocokkan id, email, atau nama)
            if (!$authSigPath && ($extId !== '' || $email !== '' || $name !== '')) {
                if (self::$authUsersCache === null) {
                    self::$authUsersCache = [];
                    try {
                        $allResp = Http::withoutVerifying()
                            ->withToken($jwtToken)
                            ->withHeaders($authHeaders)
                            ->timeout(8)
                            ->get($authUrl . '/api/get-all-users');
                        if ($allResp->successful() && is_array($allResp->json())) {
                            self::$authUsersCache = $allResp->json();
                        }
                    } catch (\Throwable $e) {
                        Log::warning('Gagal mengambil get-all-users Auth-BPOM untuk TTD PDF: ' . $e->getMessage());
                    }
                }

                $lowerEmail = strtolower($email);
                $lowerName  = strtolower($name);
                foreach (self::$authUsersCache as $u) {
                    if (!is_array($u) || empty($u['signature_path'])) {
                        continue;
                    }
                    $uId    = trim((string) ($u['id'] ?? ''));
                    $uEmail = strtolower(trim((string) ($u['email'] ?? '')));
                    $uName  = strtolower(trim((string) ($u['name'] ?? '')));

                    if (
                        ($extId !== '' && $uId === $extId) ||
                        ($lowerEmail !== '' && $uEmail === $lowerEmail) ||
                        ($lowerName !== '' && ($uName === $lowerName || str_contains($uName, $lowerName) || str_contains($lowerName, $uName)))
                    ) {
                        $authSigPath = (string) $u['signature_path'];
                        break;
                    }
                }
            }
        }

        // 3. Fallback lintas DB (bbpo_auth.users) jika 1 server MySQL dan punya akses
        if (!$authSigPath) {
            try {
                if ($extId !== '') {
                    $row = DB::table('bbpo_auth.users')->where('id', $extId)->first(['signature_path']);
                    $authSigPath = $row->signature_path ?? null;
                }
                if (!$authSigPath && $email !== '') {
                    $row = DB::table('bbpo_auth.users')->where('email', $email)->first(['signature_path']);
                    $authSigPath = $row->signature_path ?? null;
                }
                if (!$authSigPath && $name !== '') {
                    $row = DB::table('bbpo_auth.users')
                        ->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$name])
                        ->first(['signature_path']);
                    $authSigPath = $row->signature_path ?? null;
                }
            } catch (\Throwable $e) {
                // Abaikan jika lintas DB tidak tersedia
            }
        }

        if (!$authSigPath || trim((string) $authSigPath) === '') {
            return null;
        }

        $authSigPath = trim((string) $authSigPath);

        if (str_starts_with($authSigPath, 'data:image/')) {
            return $authSigPath;
        }

        // Bangun URL lengkap ke server Auth-BPOM
        if (str_starts_with($authSigPath, 'http://') || str_starts_with($authSigPath, 'https://')) {
            $fullUrl = $authSigPath;
            // Jika Auth-BPOM mengembalikan URL localhost sementara environment production, arahkan ke $authUrl
            if (str_contains($authUrl, 'bbpommataram.id') && (str_contains($fullUrl, 'localhost') || str_contains($fullUrl, '127.0.0.1'))) {
                $pathPart = ltrim((string) parse_url($fullUrl, PHP_URL_PATH), '/');
                $fullUrl = $authUrl . '/' . $pathPart;
            }
        } else {
            $rel = ltrim($authSigPath, '/');
            if (!str_starts_with($rel, 'storage/')) {
                $rel = 'storage/' . $rel;
            }
            $fullUrl = $authUrl . '/' . $rel;
        }

        // 4. Ambil byte gambar via HTTP dan ubah menjadi Base64 Data URI agar 100% aman di DomPDF
        try {
            $resp = Http::withoutVerifying()->timeout(8)->get($fullUrl);
            if ($resp->successful() && strlen($resp->body()) > 0) {
                $bytes = $resp->body();
                $contentType = strtolower(trim(explode(';', (string) $resp->header('Content-Type'))[0]));
                if (!str_starts_with($contentType, 'image/')) {
                    $ext = strtolower(pathinfo(parse_url($fullUrl, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
                    $contentType = match ($ext) {
                        'jpg', 'jpeg' => 'image/jpeg',
                        'gif' => 'image/gif',
                        'webp' => 'image/webp',
                        default => 'image/png',
                    };
                }

                // Konversi WebP -> PNG on-the-fly agar DomPDF selalu merender dengan benar
                if ($contentType === 'image/webp' && function_exists('imagecreatefromstring') && function_exists('imagepng')) {
                    $img = @imagecreatefromstring($bytes);
                    if ($img !== false) {
                        ob_start();
                        imagealphablending($img, false);
                        imagesavealpha($img, true);
                        imagepng($img);
                        $pngBytes = ob_get_clean();
                        imagedestroy($img);
                        if ($pngBytes) {
                            $bytes = $pngBytes;
                            $contentType = 'image/png';
                        }
                    }
                }

                return 'data:' . $contentType . ';base64,' . base64_encode($bytes);
            }
            Log::warning("Gagal mengunduh gambar TTD Auth-BPOM ({$fullUrl}): HTTP " . $resp->status());
        } catch (\Throwable $e) {
            Log::warning("Gagal mengambil TTD Auth-BPOM ({$fullUrl}) untuk PDF PERCEPAT: " . $e->getMessage());
        }

        return null;
    }
}
