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
     * Resolusi gambar tanda tangan untuk PDF SPB/SBBK (DomPDF).
     * 1. Cek file lokal di storage PERCEPAT (kompatibel TTD lama).
     * 2. Fallback otomatis ke signature_path di SSO Auth-BPOM (bbpo_auth.users -> HTTP -> Base64 Data URI).
     * 3. Kembalikan null jika memang belum punya TTD (hindari ikon broken image).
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

        // 2. Cari signature_path terbaru dari database SSO Auth-BPOM (bbpo_auth.users)
        $authSigPath = null;
        try {
            $extId = trim((string) ($model->external_user_id ?? ''));
            $email = trim((string) ($model->email ?? ''));
            $name  = trim((string) ($model->name ?? ''));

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

        if (!$authSigPath || trim((string) $authSigPath) === '') {
            return null;
        }

        $authSigPath = trim((string) $authSigPath);

        if (str_starts_with($authSigPath, 'data:image/')) {
            return $authSigPath;
        }

        // Bangun URL lengkap ke server Auth-BPOM
        $authUrl = env('BACKEND_URL_AUTH');
        if (!$authUrl) {
            $isProd = (isset($_SERVER['HTTP_HOST']) && str_contains($_SERVER['HTTP_HOST'], 'bbpommataram.id')) ||
                      (env('APP_URL') && str_contains(env('APP_URL'), 'bbpommataram.id'));
            $authUrl = $isProd ? 'https://auth.bbpommataram.id' : 'http://localhost:8000';
        }
        $authUrl = rtrim($authUrl, '/');

        if (str_starts_with($authSigPath, 'http://') || str_starts_with($authSigPath, 'https://')) {
            $fullUrl = $authSigPath;
        } else {
            $rel = ltrim($authSigPath, '/');
            if (!str_starts_with($rel, 'storage/')) {
                $rel = 'storage/' . $rel;
            }
            $fullUrl = $authUrl . '/' . $rel;
        }

        // Ambil byte gambar via HTTP dan ubah menjadi Base64 Data URI agar 100% aman di DomPDF
        try {
            $resp = Http::timeout(5)->get($fullUrl);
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
        } catch (\Throwable $e) {
            Log::warning('Gagal mengambil TTD Auth-BPOM untuk PDF PERCEPAT: ' . $e->getMessage());
        }

        return null;
    }
}
