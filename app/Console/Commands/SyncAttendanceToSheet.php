<?php

namespace App\Console\Commands;

use App\Services\SheetData;
use App\Services\GoogleSheetService;
use Illuminate\Console\Command;

class SyncAttendanceToSheet extends Command
{
    protected $signature = 'sync:attendance-sheet {--start= : Tanggal mulai (Y-m-d)} {--end= : Tanggal akhir (Y-m-d)}';
    protected $description = 'Sync data Presensi (joined) ke Google Spreadsheet berdasarkan rentang tanggal';

    public function handle(GoogleSheetService $sheetService): int
    {
        $spreadsheetId = config('services.google.spreadsheet_id');

        if (empty($spreadsheetId)) {
            $this->error('GOOGLE_SPREADSHEET_ID belum diset di .env');
            return self::FAILURE;
        }

        $startDate = $this->option('start');
        $endDate = $this->option('end');

        $sheetName = 'Presensi';
        if ($startDate && $endDate) {
            $this->info("Mengambil data presensi dari $startDate sampai $endDate...");
        } else {
            $this->info('Mengambil seluruh data presensi...');
        }

        $data = SheetData::attendance($startDate, $endDate);
        $count = count($data['rows']);

        $this->info("Total: {$count} data presensi");
        $this->info('Membuat sheet jika belum ada...');

        try {
            $sheetService->ensureSheetExists($spreadsheetId, $sheetName);

            $this->info('Mengirim data ke Google Spreadsheet...');

            $sheetService->syncSheet($spreadsheetId, $sheetName, $data['headers'], $data['rows']);
        } catch (\Exception $e) {
            $this->error('Sync ke Google Spreadsheet gagal: koneksi ke server Google tidak dapat dijangkau (timeout atau diblokir oleh jaringan hosting). Silakan coba lagi nanti.');
            $this->line('Detail teknis: ' . $e->getMessage());
            \Illuminate\Support\Facades\Log::error('Sync Attendance ke Google Sheet gagal', [
                'exception' => $e,
            ]);
            return self::FAILURE;
        }

        $this->info("Selesai! {$count} baris data presensi berhasil disync.");

        return self::SUCCESS;
    }
}
