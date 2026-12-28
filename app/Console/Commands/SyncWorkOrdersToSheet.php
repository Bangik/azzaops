<?php

namespace App\Console\Commands;

use App\Services\SheetData;
use App\Services\GoogleSheetService;
use Illuminate\Console\Command;

class SyncWorkOrdersToSheet extends Command
{
    protected $signature = 'sync:work-orders-sheet {--start= : Tanggal mulai (Y-m-d)} {--end= : Tanggal akhir (Y-m-d)}';
    protected $description = 'Sync data Work Order (joined) ke Google Spreadsheet berdasarkan rentang tanggal';

    public function handle(GoogleSheetService $sheetService): int
    {
        $spreadsheetId = config('services.google.spreadsheet_id');

        if (empty($spreadsheetId)) {
            $this->error('GOOGLE_SPREADSHEET_ID belum diset di .env');
            return self::FAILURE;
        }

        $startDate = $this->option('start');
        $endDate = $this->option('end');

        $sheetName = 'Work Orders';
        if ($startDate && $endDate) {
            $this->info("Mengambil data work orders dari $startDate sampai $endDate...");
        } else {
            $this->info('Mengambil seluruh data work orders...');
        }

        $data = SheetData::workOrders($startDate, $endDate);
        $count = count($data['rows']);

        $this->info("Total: {$count} work orders");
        $this->info('Membuat sheet jika belum ada...');

        try {
            $sheetService->ensureSheetExists($spreadsheetId, $sheetName);

            $this->info('Mengirim data ke Google Spreadsheet...');

            $sheetService->syncSheet($spreadsheetId, $sheetName, $data['headers'], $data['rows']);
        } catch (\Exception $e) {
            $this->error('Sync ke Google Spreadsheet gagal: koneksi ke server Google tidak dapat dijangkau (timeout atau diblokir oleh jaringan hosting). Silakan coba lagi nanti.');
            $this->line('Detail teknis: ' . $e->getMessage());
            \Illuminate\Support\Facades\Log::error('Sync Work Orders ke Google Sheet gagal', [
                'exception' => $e,
            ]);
            return self::FAILURE;
        }

        $this->info("Selesai! {$count} baris data berhasil disync.");

        return self::SUCCESS;
    }
}
