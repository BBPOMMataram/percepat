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
}
